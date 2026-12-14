package main

import (
	"archive/tar"
	"archive/zip"
	"crypto/sha256"
	"encoding/csv"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"
	"time"
)

func (j *job) filters() object {
	return object{
		"from":                 j.From,
		"to":                   j.To,
		"timezone":             "UTC",
		"channel":              opt(j.Channel),
		"group":                opt(j.Group),
		"status":               opt(j.Status),
		"labels":               split(j.Labels),
		"include_active_chats": j.on("includeActiveChats"),
		"include_merged_cases": j.on("includeMergedCases"),
		"include_notes":        j.on("notes"),
		"metadata_only":        j.on("metadataOnly"),
		"include_attachments":  j.on("attachments"),
		"include_history":      j.on("history"),
		"include_html":         j.on("includeHtml"),
		"include_clients":      j.on("includeClients"),
		"include_source":       j.on("includeSource"),
		"custom_fields":        split(j.Custom),
	}
}

func (j *job) headers() (tickets, messages []string) {
	tickets = strings.Fields(ticketKeys)
	messages = strings.Fields(messageKeys)
	if j.on("includeSource") {
		tickets = append(tickets, "channel_source")
	}
	if j.Custom != "" {
		tickets = append(tickets, "custom_fields")
	}
	tickets = append(tickets, "first_staff_reply_seconds")
	if j.on("resolveNames") {
		tickets = append(tickets, strings.Fields(nameKeys)...)
	}
	if j.on("history") {
		tickets = append(tickets, "history")
	}
	if j.on("includeClients") {
		tickets = append(tickets, "client")
	}
	if j.on("includeHtml") {
		messages = append(messages, "content_html")
	}
	if j.on("attachments") {
		messages = append(messages, "attachments")
	}
	return
}

var formula = regexp.MustCompile(`^([\t\r\n]|[\s\p{Z}\x00-\x1f]*[=+@-])`)

func writeCSV(w *csv.Writer, fields []string, r object) {
	line := make([]string, len(fields))
	for i, k := range fields {
		switch v := r[k].(type) {
		case []any, object:
			line[i] = string(encode(v))
		case string:
			line[i] = v
			if formula.MatchString(v) {
				line[i] = "'" + v
			}
		default:
			line[i] = str(v)
		}
	}
	check(w.Write(line))
}

func storedSize(a object) int64 {
	if a["size_mismatch"] == true {
		return int64(integer(a["actual_size"]))
	}
	return int64(integer(a["file_size"]))
}

func (j *job) validateBlobs(ticket object) {
	previousStage := j.stage
	for _, raw := range list(ticket["messages"]) {
		message := obj(raw)
		for _, item := range list(message["attachments"]) {
			a := obj(item)
			if a["path"] == nil {
				continue
			}
			j.stage = fmt.Sprintf("verify_attachment case=%d message=%d file=%d",
				id(ticket["case_id"]), id(message["message_id"]), id(a["file_id"]))
			blob := j.path("blob-" + hash([]byte(str(a["path"]))))
			info, err := os.Lstat(blob)
			require(err == nil && info.Mode().IsRegular(), "missing saved attachment")
			require(info.Size() == storedSize(a) && digest(blob) == a["_sha256"],
				"corrupt saved attachment")
		}
	}
	j.stage = previousStage
}

func (j *job) tarEntry(w *tar.Writer, a object) {
	path := str(a["path"])
	size := storedSize(a)
	require(match("^[0-9]+/[0-9]+/[0-9]+([.][A-Za-z0-9]+){1,2}$", path), "invalid attachment path")
	j.space(size + 2048)
	f, e := os.Open(j.path("blob-" + hash([]byte(path))))
	check(e)
	defer f.Close()
	check(w.WriteHeader(&tar.Header{Name: path, Size: size, Mode: 0600, Format: tar.FormatUSTAR}))
	h := sha256.New()
	n, e := io.Copy(io.MultiWriter(w, h), f)
	check(e)
	require(n == size && fmt.Sprintf("%x", h.Sum(nil)) == a["_sha256"], "attachment integrity check failed")
	delete(a, "_sha256")
}

// Match PHP's JSON_BIGINT_AS_STRING when exporting opaque API values.
// UseNumber preserves the original decimal digits across checkpoint reads.
func normalizeIntegers(value any) any {
	switch v := value.(type) {
	case json.Number:
		if !strings.ContainsAny(v.String(), ".eE") {
			if _, err := v.Int64(); err != nil {
				return v.String()
			}
		}
	case object:
		for key, item := range v {
			v[key] = normalizeIntegers(item)
		}
	case []any:
		for i, item := range v {
			v[i] = normalizeIntegers(item)
		}
	}
	return value
}

func (j *job) writeRows(parts []indexedTicket, d dictionaries, stats map[string]int) []string {
	files := []string{}
	var outputs []*os.File
	create := func(name string) *os.File {
		files = append(files, name)
		f, e := os.OpenFile(j.path(name), os.O_CREATE|os.O_WRONLY|os.O_EXCL, 0600)
		check(e)
		outputs = append(outputs, f)
		return f
	}
	tc, mc := j.headers()
	var tickets, messages *csv.Writer
	var lines *os.File
	if j.Format == "csv" {
		tf := create("tickets.csv")
		defer tf.Close()
		mf := create("messages.csv")
		defer mf.Close()
		tickets = csv.NewWriter(tf)
		messages = csv.NewWriter(mf)
		check(tickets.Write(tc))
		check(messages.Write(mc))
	} else {
		lines = create("tickets.jsonl")
		defer lines.Close()
	}
	var tw *tar.Writer
	var tarFile *os.File
	if j.on("attachments") {
		files = append(files, "attachments.tar")
		var err error
		tarFile, err = os.OpenFile(j.path("attachments.tar.tmp"), os.O_CREATE|os.O_WRONLY|os.O_EXCL, 0600)
		check(err)
		defer os.Remove(tarFile.Name())
		defer tarFile.Close()
		tw = tar.NewWriter(tarFile)
	}
	for _, part := range parts {
		var t object
		require(j.loadIndexedTicket(part, &t), "missing ticket")
		normalizeIntegers(t)
		if j.on("resolveNames") {
			d.resolve(t)
		}
		j.space(2*int64(len(encode(t))) + 4096)
		for _, v := range list(t["messages"]) {
			m := obj(v)
			stats["messages"]++
			stats[str(m["author"])+"_messages"]++
			stats["notes"] += integer(m["note"])
			if tw != nil {
				for _, item := range list(m["attachments"]) {
					a := obj(item)
					if a["path"] == nil {
						stats["attachments_skipped"]++
						continue
					}
					j.tarEntry(tw, a)
					stats["attachments"]++
					if a["inline"] == true {
						stats["inline_images"]++
					}
					if a["size_mismatch"] == true {
						stats["attachments_size_mismatch_saved"]++
					}
				}
			}
			if messages != nil {
				m["case_id"] = t["case_id"]
				writeCSV(messages, mc, m)
			}
		}
		if tickets != nil {
			writeCSV(tickets, tc, t)
		} else {
			_, e := lines.Write(append(encode(t), '\n'))
			check(e)
		}
	}
	if tw != nil {
		check(tw.Close())
	}
	for _, w := range []*csv.Writer{tickets, messages} {
		if w != nil {
			w.Flush()
			check(w.Error())
		}
	}
	for _, file := range outputs {
		check(file.Sync())
	}
	if tarFile != nil {
		check(tarFile.Sync())
		check(tarFile.Close())
		check(os.Rename(tarFile.Name(), j.path("attachments.tar")))
	}
	return files
}

func (j *job) packageFiles(parts []indexedTicket, d dictionaries, missing map[string][]any, dictionaryHash string) {
	j.stage = "package"
	stats := map[string]int{
		"tickets":                         len(parts),
		"messages":                        0,
		"notes":                           0,
		"user_messages":                   0,
		"staff_messages":                  0,
		"automation_messages":             0,
		"unknown_messages":                0,
		"attachments":                     0,
		"attachments_skipped":             0,
		"inline_images":                   0,
		"attachments_size_mismatch_saved": 0,
	}
	files := j.writeRows(parts, d, stats)
	if j.on("dictionaries") {
		files = append(files, "dictionaries.json")
	}
	if stats["attachments_skipped"] > 0 {
		fmt.Println("Skipped attachments:", stats["attachments_skipped"])
	}
	j.requestSummary()
	j.event("INFO", "PACKAGE_START", " tickets=", len(parts), " messages=", stats["messages"], " files=", stats["attachments"], " files_skipped=", stats["attachments_skipped"], " requests=", j.requests)
	check(j.log.Sync())
	b, e := os.ReadFile(j.path("export.log"))
	check(e)
	atomic(j.path("export.snapshot.log"), b)
	atomic(j.path("readme.md"), []byte(j.readme(stats)))
	files = append(files, "export.snapshot.log", "readme.md")
	sums := map[string]string{}
	var required int64
	for _, name := range files {
		path := j.path(name)
		i, e := os.Stat(path)
		check(e)
		required += i.Size()
		sums[name] = digest(path)
	}
	if j.on("dictionaries") {
		require(sums["dictionaries.json"] == dictionaryHash, "dictionary changed during packaging")
	}
	manifest := object{
		"schema_version": "1.7",
		"exported_at":    time.Now().UTC().Format(time.RFC3339),
		"source":         "omnidesk",
		"format":         j.Format,
		"dictionaries":   j.on("dictionaries"),
		"resolve_names":  j.on("resolveNames"),
		"filters":        j.filters(),
		"statistics":     stats,
		"unresolved":     missing,
		"files":          files,
		"sha256":         sums,
	}
	data := encode(manifest)
	j.space(required + required/100 + int64(len(data))*2 + 65536)
	sums["manifest.json"] = hash(data)
	temp := j.path("export.zip.tmp")
	j.zip(temp, files, data)
	verify(temp, sums)
	archive := j.path("export.zip")
	check(os.Rename(temp, archive))
	published := false
	defer func() {
		if !published {
			os.Remove(archive)
		}
	}()
	atomic(j.path("manifest.json"), data)
	published = true
	j.event("INFO", "PACKAGE_READY", " files=", len(sums), " sha256=ok")
	j.event("INFO", "EXPORT_COMPLETE", " tickets=", len(parts), " messages=", stats["messages"])
}

func (j *job) zip(path string, names []string, data []byte) {
	f, e := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|os.O_EXCL, 0600)
	check(e)
	defer f.Close()
	z := zip.NewWriter(f)
	for _, name := range append(names, "manifest.json") {
		h := &zip.FileHeader{Name: name, Method: zip.Deflate, Modified: time.Now().UTC()}
		h.SetMode(0600)
		if name == "attachments.tar" {
			h.Method = zip.Store
		}
		w, e := z.CreateHeader(h)
		check(e)
		if name == "manifest.json" {
			_, e = w.Write(data)
			check(e)
			continue
		}
		input, e := os.Open(j.path(name))
		check(e)
		_, e = io.Copy(w, input)
		input.Close()
		check(e)
	}
	check(z.Close())
	check(f.Sync())
	check(f.Close())
}

func verify(path string, sums map[string]string) {
	z, e := zip.OpenReader(path)
	check(e)
	defer z.Close()
	require(len(z.File) == len(sums), "ZIP entry count")
	for _, f := range z.File {
		r, e := f.Open()
		check(e)
		h := sha256.New()
		_, e = io.Copy(h, r)
		r.Close()
		check(e)
		require(fmt.Sprintf("%x", h.Sum(nil)) == sums[f.Name], "ZIP checksum mismatch")
	}
}
