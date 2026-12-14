package main

import (
	"bytes"
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"maps"
	"math/rand/v2"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

func (j *job) samplePage(from, to int64, number int) page {
	data := j.page("cases.json", "case", number, j.caseQuery(from, to))
	remaining := data.total - (number-1)*100
	require(len(data.rows) <= min(100, remaining), "inconsistent sample size")
	return data
}

// Split busy intervals before reaching the API's 500-page cap.
func (j *job) sampleRange(from, to int64, first page, positions []int) []object {
	if len(positions) == 0 {
		return nil
	}
	if first.total > 50000 {
		require(from < to, "sample range exceeds API limits")
		mid := from + (to-from)/2
		left := j.samplePage(from, mid, 1)
		right := j.samplePage(mid+1, to, 1)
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
	var tickets []object
	for _, pos := range positions {
		n := pos/100 + 1
		if n != pageNumber {
			data = j.samplePage(from, to, n)
			pageNumber = n
		}
		require(data.total == first.total && pos%100 < len(data.rows), "sample page changed")
		tickets = append(tickets, j.ticket(data.rows[pos%100], from, to))
	}
	return tickets
}

func (j *job) projectedSeconds(requests int, now time.Time) float64 {
	interval := j.pace.Seconds()
	if j.limit > 0 {
		interval = max(interval, 60/float64(j.limit))
	}
	// Include a pending reset once, without scaling the wait inherited from a prior run.
	pending := max(0, j.next.Sub(now).Seconds()-interval)
	if j.requests > 1 {
		interval = max(interval, now.Sub(j.firstRequest).Seconds()/float64(j.requests-1))
	}
	return float64(requests)*interval + pending
}

func (j *job) estimate() {
	from, to := date(j.From).Unix(), date(j.To).Unix()+86399
	first := j.samplePage(from, to, 1)
	total := first.total
	sample := min(total, 100)
	fmt.Printf("Cases %d, sample %d\n", total, sample)
	var positions, weights []int
	for i := 0; i < sample; i++ {
		a, b := i*total/sample, (i+1)*total/sample
		positions = append(positions, a+rand.IntN(b-a))
		weights = append(weights, b-a)
	}
	tickets := j.sampleRange(from, to, first, positions)
	requests := int((to-from)/86400) + 1 + max(total-1, 0)/100
	if j.on("history") {
		requests += total
	}
	if j.on("includeClients") {
		profileWeights := map[string]int{}
		for i, ticket := range tickets {
			uid := str(ticket["user_id"])
			if uid == "" || uid == "0" {
				continue
			}
			// Only extrapolate clients seen once. Repeated IDs share one profile.
			if _, seen := profileWeights[uid]; seen {
				profileWeights[uid] = 1
			} else {
				profileWeights[uid] = weights[i]
			}
		}
		for _, weight := range profileWeights {
			requests += weight
		}
	}
	var files attachmentEstimate
	messages := 0
	seen := map[string]bool{}
	for i, ticket := range tickets {
		k := str(ticket["case_id"])
		require(!seen[k], "duplicate sample case")
		seen[k] = true
		before := j.requests
		messages += len(j.messages(k, &files, weights[i])) * weights[i]
		requests += (j.requests - before) * weights[i]
		if (i+1)%10 == 0 {
			fmt.Printf("Sample %d/%d\n", i+1, sample)
		}
	}
	mark := ""
	if sample < total {
		mark = "~"
	}
	if j.on("attachments") {
		requests += files.count
		fmt.Printf("Attachments %s%d, download requests %s%d, size %s%d bytes (%.3f GiB)\n",
			mark, files.count, mark, files.count, mark, files.bytes, float64(files.bytes)/(1<<30))
	}
	seconds := j.projectedSeconds(requests, time.Now())
	fmt.Printf("Cases %d, messages %s%d (sample %d), full export ~%d requests, ETA ~%s\n", total, mark, messages, sample, requests, duration(seconds))
}

// Each finished day and ticket is an atomic checkpoint. A torn temporary file
// never becomes a source of records for a resumed job.
func savePart(path string, v any) string {
	body := encode(v)
	checksum := hash(body)
	atomic(path, append([]byte(checksum+"\n"), body...))
	return checksum
}

func (j *job) exportSignature() string {
	fields := []any{filepath.Base(j.dir), j.config, j.email}
	if j.on("attachments") {
		fields = append(fields, "attachments-v3")
	}
	return hash(encode(fields))
}

type ticketCheckpoint struct {
	Export string `json:"export"`
	Ticket object `json:"ticket"`
}

func (j *job) saveTicket(path string, ticket object) {
	savePart(path, ticketCheckpoint{Export: j.exportSignature(), Ticket: ticket})
}

// Verify the job and ticket again when reading for final packaging.
func (j *job) loadTicket(path string, dest *object) bool {
	var part ticketCheckpoint
	if !readPart(path, &part, "") {
		return false
	}
	require(part.Export == j.exportSignature(), "ticket belongs to another export")
	ticket := part.Ticket
	require(filepath.Base(path) == "case-"+str(id(ticket["case_id"])), "case checkpoint mismatch")
	if j.on("metadataOnly") {
		require(ticket["subject"] == "" && ticket["rating_comment"] == nil &&
			ticket["client"] == nil && ticket["channel_source"] == nil && ticket["custom_fields"] == nil,
			"unexpected ticket content in metadata checkpoint")
		for _, raw := range list(ticket["messages"]) {
			m := obj(raw)
			require(m["content"] == "" && m["content_html"] == nil && m["rating_comment"] == nil &&
				m["attachments"] == nil, "unexpected message content in metadata checkpoint")
		}
	}
	*dest = ticket
	return true
}

func readPart(path string, v any, expected string) bool {
	b, e := os.ReadFile(path)
	if os.IsNotExist(e) {
		return false
	}
	check(e)
	checksum, body, ok := bytes.Cut(b, []byte("\n"))
	require(ok && string(checksum) == hash(body), "checkpoint checksum mismatch")
	if expected != "" {
		require(string(checksum) == expected, "day index does not match checkpoint")
	}
	check(decoder(bytes.NewReader(body)).Decode(v))
	return true
}

type dayCheckpoint struct {
	Date   string `json:"date"`
	Count  int    `json:"tickets"`
	Digest string `json:"sha256"`
}

type exportState struct {
	DictionaryHash string          `json:"dictionaries_sha256,omitempty"`
	Complete       bool            `json:"complete"`
	Signature      string          `json:"go_v5"`
	Days           []dayCheckpoint `json:"days"`
}

func (j *job) readDay(day dayCheckpoint) []object {
	path := j.path("day-" + day.Date)
	var tickets []object
	require(len(day.Digest) == 64, "missing day index checksum")
	require(readPart(path, &tickets, day.Digest), "missing saved day index")
	require(len(tickets) == day.Count, "day index does not match checkpoint")
	return tickets
}

type indexedTicket struct {
	path   string
	digest [sha256.Size]byte
}

// The checkpoint contains the indexed fields plus the fields added by enrich.
// Compare only the indexed data so existing checkpoints remain usable.
func (j *job) loadIndexedTicket(ref indexedTicket, dest *object) bool {
	if !j.loadTicket(ref.path, dest) {
		return false
	}
	indexed := maps.Clone(*dest)
	for _, key := range []string{"messages", "first_staff_reply_seconds", "history", "client"} {
		delete(indexed, key)
	}
	require(sha256.Sum256(encode(indexed)) == ref.digest, "ticket does not match day index; start a new export")
	return true
}

func (j *job) index(state *exportState) []indexedTicket {
	j.stage = "index"
	j.event("INFO", "INDEX_START")
	var parts []indexedTicket
	seen := map[string]bool{}
	end := date(j.To)
	n := 0
	for day := date(j.From); !day.After(end); day = day.AddDate(0, 0, 1) {
		name := day.Format(time.DateOnly)
		var tickets []object
		committed := n < len(state.Days)
		if committed {
			checkpoint := state.Days[n]
			require(checkpoint.Date == name, "unexpected day in saved index")
			tickets = j.readDay(checkpoint)
		} else {
			require(state.DictionaryHash == "", "missing day after dictionary checkpoint")
			tickets = j.cases(day.Unix(), day.Unix()+86399)
		}
		for _, t := range tickets {
			key := str(id(t["case_id"]))
			require(!seen[key], "duplicate case in index")
			seen[key] = true
			parts = append(parts, indexedTicket{
				path:   j.path("case-" + key),
				digest: sha256.Sum256(encode(t)),
			})
		}
		if !committed {
			// Publish the day before advancing state. A crash in between leaves an
			// uncommitted day that may safely be fetched again before collection starts.
			path := j.path("day-" + name)
			j.space(int64(len(encode(tickets))) + 128)
			checksum := savePart(path, tickets)
			state.Days = append(state.Days, dayCheckpoint{Date: name, Count: len(tickets), Digest: checksum})
			atomic(j.path("state.json"), encode(state))
		}
		n++
	}
	require(n == len(state.Days), "unexpected days in saved index")
	j.event("INFO", "INDEX_DONE", " tickets=", len(parts))
	return parts
}

func (j *job) collect(parts []indexedTicket, state exportState, d dictionaries) {
	start := time.Now()
	done, added := 0, 0
	marker := j.path("active-case")
	previous, err := os.ReadFile(marker)
	if err != nil && !os.IsNotExist(err) {
		check(err)
	}
	j.event("INFO", "EXPORT_START", " total=", len(parts))
	for _, day := range state.Days {
		tickets := j.readDay(day)
		for _, t := range tickets {
			ref := parts[done]
			var full object
			if !j.loadIndexedTicket(ref, &full) {
				require(state.DictionaryHash == "", "missing ticket after dictionary checkpoint")
				j.space(0)
				id := str(t["case_id"])
				if string(previous) == id {
					j.stats.replayedCases++
				}
				atomic(marker, []byte(id))
				j.enrich(t)
				j.space(int64(len(encode(t))) + 256)
				j.saveTicket(ref.path, t)
				added++
				require(j.loadIndexedTicket(ref, &full), "missing saved case")
			} else if j.on("attachments") {
				j.validateBlobs(full)
			}
			require(str(full["case_id"]) == str(t["case_id"]), "case checkpoint mismatch")
			if j.on("dictionaries") && state.DictionaryHash == "" {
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
	if err := os.Remove(marker); err != nil && !os.IsNotExist(err) {
		check(err)
	}
}

var temporaryName = regexp.MustCompile(`^(case-[0-9]+|day-[0-9]{4}-[0-9]{2}-[0-9]{2}|blob-[0-9a-f]{64}|[.](download|tmp)-[0-9]+)$`)

func (j *job) initialState() exportState {
	j.stage = "initialize"
	statePath := j.path("state.json")
	// Email identifies the API principal. Rotating its secret is safe.
	signature := j.exportSignature()
	state := exportState{Signature: signature, Days: []dayCheckpoint{}}
	require(!exists(j.path("manifest.json")), "export already complete")
	// A verified ZIP can outlive its external manifest, including for older jobs
	// with no completion marker. Never remove it when resuming.
	require(!exists(j.path("export.zip")), "export.zip already exists; preserve the archive and start a new export")
	if j.resume != "" {
		info, err := os.Lstat(statePath)
		require(!os.IsNotExist(err), "unknown export ID")
		check(err)
		require(info.Mode().IsRegular(), "invalid export state file")
		var previous exportState
		stateJSON, err := os.ReadFile(statePath)
		check(err)
		check(json.Unmarshal(stateJSON, &previous))
		require(previous.Signature != "", "incompatible checkpoint, start a new export without --resume")
		require(previous.Signature == signature && previous.Days != nil, "use original client, account and options to resume or start a new export")
		require(!previous.Complete, "export already complete")
		return previous
	}
	return state
}

func (j *job) export(state exportState) {
	statePath := j.path("state.json")
	if j.resume != "" {
		j.event("INFO", "RESTORE")
		// Temporary archives are never published. Keep data files until all
		// saved days and tickets have passed validation.
		for _, name := range []string{"export.zip.tmp", "attachments.tar.tmp"} {
			if err := os.Remove(j.path(name)); err != nil && !os.IsNotExist(err) {
				check(err)
			}
		}
	} else {
		atomic(statePath, encode(state))
	}
	j.space(0)
	parts := j.index(&state)
	d := newDict()
	j.collect(parts, state, d)
	missing := map[string][]any{}
	if j.on("dictionaries") {
		j.stage = "dictionaries"
		path := j.path("dictionaries.json")
		if state.DictionaryHash == "" {
			// Old checkpoints have no trusted digest. Fetch once before packaging.
			j.loadDict(d)
			data := encode(d)
			j.space(int64(len(data)))
			atomic(path, data)
			state.DictionaryHash = hash(data)
			atomic(statePath, encode(state))
		} else {
			data, err := os.ReadFile(path)
			check(err)
			require(hash(data) == state.DictionaryHash, "dictionary checkpoint checksum mismatch")
			check(json.Unmarshal(data, &d))
			j.event("INFO", "DICTIONARIES_RESTORED")
		}
		missing = j.unresolved(d)
	}
	if j.resume != "" {
		for _, name := range strings.Fields("tickets.csv messages.csv tickets.jsonl readme.md export.snapshot.log") {
			if err := os.Remove(j.path(name)); err != nil && !os.IsNotExist(err) {
				check(err)
			}
		}
	}
	j.packageFiles(parts, d, missing, state.DictionaryHash)
	state.Complete = true
	atomic(statePath, encode(state))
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
