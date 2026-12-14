package main

import (
	"bytes"
	"fmt"
	"math/rand/v2"
	"os"
	"regexp"
	"strings"
	"time"
)

// Split busy intervals before reaching the API's 500-page cap.
func (j *job) sampleRange(from, to int64, first page, positions []int) []string {
	if len(positions) == 0 {
		return nil
	}
	if first.total > 50000 {
		require(from < to, "sample range exceeds API limits")
		mid := from + (to-from)/2
		left := j.page("cases.json", "case", 1, j.caseQuery(from, mid))
		right := j.page("cases.json", "case", 1, j.caseQuery(mid+1, to))
		require(left.total+right.total == first.total, "sample count changed")
		var a, b []int
		for _, p := range positions {
			if p < left.total {
				a = append(a, p)
			} else {
				b = append(b, p-left.total)
			}
		}
		return append(j.sampleRange(from, mid, left, a), j.sampleRange(mid+1, to, right, b)...)
	}
	data := first
	pageNumber := 1
	var ids []string
	for _, pos := range positions {
		n := pos/100 + 1
		if n != pageNumber {
			data = j.page("cases.json", "case", n, j.caseQuery(from, to))
			pageNumber = n
		}
		require(data.total == first.total && pos%100 < len(data.rows), "sample page changed")
		ids = append(ids, str(j.ticket(data.rows[pos%100], from, to)["case_id"]))
	}
	return ids
}

func (j *job) estimate() {
	from, to := date(j.From).Unix(), date(j.To).Unix()+86399
	first := j.page("cases.json", "case", 1, j.caseQuery(from, to))
	total := first.total
	sample := min(total, 100)
	fmt.Printf("Cases %d, sample %d\n", total, sample)
	var positions, weights []int
	for i := 0; i < sample; i++ {
		a, b := i*total/sample, (i+1)*total/sample
		positions = append(positions, a+rand.IntN(b-a))
		weights = append(weights, b-a)
	}
	ids := j.sampleRange(from, to, first, positions)
	requests := int((to-from)/86400) + 1 + max(total-1, 0)/100
	if j.on("history") {
		requests += total
	}
	if j.on("includeClients") {
		requests += total
	}
	messages := 0
	seen := map[string]bool{}
	for i, k := range ids {
		require(!seen[k], "duplicate sample case")
		seen[k] = true
		before := j.requests
		messages += len(j.messages(k)) * weights[i]
		requests += (j.requests - before) * weights[i]
		if (i+1)%10 == 0 {
			fmt.Printf("Sample %d/%d\n", i+1, sample)
		}
	}
	mark := ""
	if sample < total {
		mark = "~"
	}
	seconds := max(j.pace.Seconds(), time.Since(j.started).Seconds()/float64(j.requests))
	fmt.Printf("Cases %d, messages %s%d (sample %d), full export ~%d requests, ETA ~%s\n", total, mark, messages, sample, requests, duration(float64(requests)*seconds))
}

// Each finished day and ticket is an atomic checkpoint. A torn temporary file
// never becomes a source of records for a resumed job.
func savePart(path string, v any) {
	b := encode(v)
	atomic(path, append([]byte(hash(b)+"\n"), b...))
}

func loadPart(path string, v any) bool {
	b, e := os.ReadFile(path)
	if os.IsNotExist(e) {
		return false
	}
	check(e)
	checksum, body, ok := bytes.Cut(b, []byte("\n"))
	require(ok && string(checksum) == hash(body), "checkpoint checksum mismatch")
	check(decoder(bytes.NewReader(body)).Decode(v))
	return true
}

func (j *job) index() []string {
	j.stage = "index"
	j.event("INFO", "INDEX_START")
	var parts []string
	seen := map[string]bool{}
	for day := date(j.From); !day.After(date(j.To)); day = day.AddDate(0, 0, 1) {
		filename := j.path("day-" + day.Format(time.DateOnly))
		var tickets []object
		if !loadPart(filename, &tickets) {
			tickets = j.cases(day.Unix(), day.Unix()+86399)
			j.space(int64(len(encode(tickets))) + 128)
			savePart(filename, tickets)
		}
		for _, t := range tickets {
			key := str(id(t["case_id"]))
			require(!seen[key], "duplicate case in index")
			seen[key] = true
			parts = append(parts, j.path("case-"+key))
		}
	}
	j.event("INFO", "INDEX_DONE", " tickets=", len(parts))
	return parts
}

func (j *job) collect(parts []string, d dictionaries) {
	start := time.Now()
	done, added := 0, 0
	j.event("INFO", "EXPORT_START", " total=", len(parts))
	for day := date(j.From); !day.After(date(j.To)); day = day.AddDate(0, 0, 1) {
		var tickets []object
		require(loadPart(j.path("day-"+day.Format(time.DateOnly)), &tickets), "missing index")
		for _, t := range tickets {
			path := parts[done]
			var full object
			if !loadPart(path, &full) {
				j.space(0)
				j.enrich(t)
				j.space(int64(len(encode(t))) + 128)
				savePart(path, t)
				added++
				require(loadPart(path, &full), "missing saved case")
			}
			require(str(full["case_id"]) == str(t["case_id"]), "case checkpoint mismatch")
			if j.on("dictionaries") {
				d.collect(full)
			}
			done++
			if time.Since(j.last) >= time.Duration(j.interval)*time.Second || done == len(parts) {
				eta := duration(time.Since(start).Seconds() * float64(len(parts)-done) / float64(max(added, 1)))
				fmt.Printf("Cases %d/%d | requests %d | ETA ~%s\n", done, len(parts), j.requests, eta)
				j.event("INFO", "PROGRESS", " done=", done, " total=", len(parts), " requests=", j.requests, " eta=", eta)
				j.last = time.Now()
			}
		}
	}
	require(done == len(parts), "incomplete index")
}

var temporaryName = regexp.MustCompile(`^(case-[0-9]+|day-[0-9]{4}-[0-9]{2}-[0-9]{2}|blob-[0-9a-f]{64}|[.](download|tmp)-[0-9]+)$`)

func (j *job) export() {
	j.stage = "initialize"
	state := j.path("state.json")
	signature := hash(encode(j.config))
	require(!exists(j.path("manifest.json")), "export already complete")
	if j.resume != "" {
		var previous object
		stateJSON, err := os.ReadFile(state)
		check(err)
		check(decoder(bytes.NewReader(stateJSON)).Decode(&previous))
		require(previous["go_v1"] == signature, "use original client and options to resume")
		j.event("INFO", "RESTORE")
		// Free space held by incomplete packaging, retaining only checkpoints.
		for _, name := range strings.Fields("export.zip export.zip.tmp attachments.tar tickets.csv messages.csv tickets.jsonl dictionaries.json readme.md export.snapshot.log") {
			if e := os.Remove(j.path(name)); e != nil && !os.IsNotExist(e) {
				check(e)
			}
		}
	} else {
		atomic(state, encode(object{"go_v1": signature}))
	}
	j.space(0)
	parts := j.index()
	d := newDict()
	j.collect(parts, d)
	missing := map[string][]any{}
	if j.on("dictionaries") {
		missing = j.loadDict(d)
	}
	j.packageFiles(parts, d, missing)
	entries, e := os.ReadDir(j.dir)
	check(e)
	for _, entry := range entries {
		name := entry.Name()
		if temporaryName.MatchString(name) {
			if os.Remove(j.path(name)) != nil {
				j.event("WARN", "CLEANUP_FAILED")
			}
		}
	}
}

func exists(path string) bool {
	_, e := os.Lstat(path)
	if os.IsNotExist(e) {
		return false
	}
	check(e)
	return true
}
