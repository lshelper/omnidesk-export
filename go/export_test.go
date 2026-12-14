package main

import (
	"crypto/sha256"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func expectFailure(t *testing.T, want string, run func()) {
	t.Helper()
	defer func() {
		f, ok := recover().(failure)
		if !ok || !strings.Contains(f.message, want) {
			t.Fatalf("expected failure %q, got %q", want, f.message)
		}
	}()
	run()
}

func TestAPIUnicode(t *testing.T) {
	for _, raw := range []string{
		`"\uD83D\ude00"`, `"\\ud800"`, `"\ufffd"`, `"Привет 🙂"`, `"\ud7ff\ue000"`,
	} {
		if !validAPIJSON([]byte(raw)) {
			t.Errorf("rejected %s", raw)
		}
	}
	for _, raw := range []string{
		`"\uD800"`, `"\uDC00"`, `"\ud800\u0041"`, `"\ud800\\udc00"`,
		`{"\uDFFF":1}`, `["\ud800","\udc00"]`, `"\ud8"`,
	} {
		if validAPIJSON([]byte(raw)) {
			t.Errorf("accepted %s", raw)
		}
	}
}

func TestRate(t *testing.T) {
	for _, test := range []struct {
		limit     int
		rpm       string
		effective float64
	}{
		{260, "30%", 78}, {1, "30%", 0.3}, {2, "10", 2},
	} {
		j := job{config: config{rpm: test.rpm}, rateFile: filepath.Join(t.TempDir(), "state")}
		j.setRate()
		header := http.Header{}
		header.Set("rate_limit_per_minute", fmt.Sprint(test.limit))
		start := time.Now()
		j.limits(&http.Response{StatusCode: 200, Header: header}, start)
		expected := time.Duration(float64(time.Minute) / test.effective)
		if delta := j.next.Sub(start) - expected; delta < 0 || delta > time.Second {
			t.Fatalf("pacing: %v", delta)
		}
		header.Set("Retry-After", "300")
		j.limits(&http.Response{StatusCode: 429, Header: header}, start)
		if j.next.Sub(start) < 300*time.Second {
			t.Fatal("Retry-After ignored")
		}
	}
	j := job{config: config{rpm: "30%"}, rateFile: filepath.Join(t.TempDir(), "state")}
	j.setRate()
	expectFailure(t, "missing rate_limit", func() { j.limits(&http.Response{StatusCode: 200}, time.Now()) })
}
func TestProjectedSeconds(t *testing.T) {
	now := time.Now()
	j := job{config: config{rpm: "1500"}, limit: 10, requests: 1, firstRequest: now}
	j.setRate()
	if got := j.projectedSeconds(30, now); got != 180 {
		t.Fatalf("account cap: got %v seconds", got)
	}
	j.next = now.Add(66 * time.Second)
	if got := j.projectedSeconds(30, now); got != 240 {
		t.Fatalf("pending reset: got %v seconds", got)
	}
	j.requests = 3
	j.firstRequest = now.Add(-16 * time.Second)
	if got := j.projectedSeconds(30, now); got != 300 {
		t.Fatalf("observed pace: got %v seconds", got)
	}
}

func TestAttachmentPrefix(t *testing.T) {
	base := strings.Repeat("a", prefixLimit-1)
	for _, tail := range []string{"Я", "界", "🙂"} {
		sample := attachmentPrefix([]byte(base + tail + "more"))
		if string(sample) != base+tail || suffix("memo.txt", "text/plain", sample) != ".txt" {
			t.Fatalf("split valid UTF-8 character %q", tail)
		}
	}
	for _, tail := range []string{"\xd0", "\xf0\x9f", "\xffmore", "\xd0x", "\x00more"} {
		sample := attachmentPrefix([]byte(base + tail))
		if suffix("memo.txt", "text/plain", sample) != ".txt.blocked" {
			t.Fatalf("accepted invalid text ending in %q", tail)
		}
	}
}

func TestResponseSpeedStrings(t *testing.T) {
	j := job{}
	row := object{"case_id": 1, "created_at": time.Unix(1, 0).UTC().Format(time.RFC1123Z)}
	for _, value := range []string{"1e2", "1_0", "0x1p3", "-1", "2,5", " 1", ".5"} {
		row["first_response_speed"] = value
		expectFailure(t, "first_response_speed", func() { j.ticket(row, 0, 10) })
	}
	for value, expected := range map[string]float64{"0": 0, "2.5": 2.5, "01.25": 1.25} {
		row["first_response_speed"] = value
		if j.ticket(row, 0, 10)["first_response_speed"] != expected {
			t.Fatalf("incorrect response speed for %q", value)
		}
	}
}

func TestCheckpoint(t *testing.T) {
	path := filepath.Join(t.TempDir(), "case-42")
	j := job{dir: filepath.Dir(path)}
	j.saveTicket(path, object{"case_id": 42})
	var record object
	if !j.loadTicket(path, &record) || str(record["case_id"]) != "42" {
		t.Fatal("invalid checkpoint")
	}
	b, e := os.ReadFile(path)
	if e != nil {
		t.Fatal(e)
	}
	b[len(b)-2] = '3'
	if e := os.WriteFile(path, b, 0600); e != nil {
		t.Fatal(e)
	}
	expectFailure(t, "checksum", func() { j.loadTicket(path, &record) })
}

func TestTicketScope(t *testing.T) {
	j := job{dir: t.TempDir(), config: config{Flags: map[string]bool{"metadataOnly": true}}}
	path := j.path("case-42")
	ticket := object{"case_id": 42, "subject": "", "messages": []any{object{"content": "private"}}}
	var record object
	other := j
	other.dir = filepath.Join(j.dir, "another-job")
	other.saveTicket(path, ticket)
	expectFailure(t, "another export", func() { j.loadTicket(path, &record) })
	other.dir = j.dir
	other.Flags = map[string]bool{"metadataOnly": false}
	other.saveTicket(path, ticket)
	expectFailure(t, "another export", func() { j.loadTicket(path, &record) })
	j.saveTicket(path, ticket)
	expectFailure(t, "message content", func() { j.loadTicket(path, &record) })
	ticket["subject"] = "private"
	j.saveTicket(path, ticket)
	expectFailure(t, "ticket content", func() { j.loadTicket(path, &record) })
}

func TestAttachmentAlias(t *testing.T) {
	const host = "team.example.invalid"
	j := job{config: config{Host: host, attachmentAliases: attachmentAliases("faq.invalid="+host, host)}}
	const tail = "/attachment/a%20b?sig=a%2Bb"
	if j.attachmentURL("https://FAQ.invalid:443"+tail) != "https://"+host+tail {
		t.Fatal("mapped URL lost path or query")
	}
	for raw, escaped := range map[string]string{
		"a\tb.png":          "a%09b.png",
		"100% done.txt":     "100%25%20done.txt",
		"100%25%20done.txt": "100%25%20done.txt",
		"Ф%2Fb%2B1.pdf":     "%D0%A4%2Fb%2B1.pdf",
		"Ф%2fb #1":          "%D0%A4%2fb%20%231",
	} {
		got := j.attachmentURL("https://faq.invalid/attachment/" + raw + "?sig=a%2Bb")
		if got != "https://"+host+"/attachment/"+escaped+"?sig=a%2Bb" {
			t.Fatalf("unexpected mapped path %s", got)
		}
	}
	for _, path := range []string{"/api/users", "/attachment/", "/attachment/../api", "/attachment/%2e%2e%2fapi", "/attachment/%5cfile"} {
		if j.attachmentURL("https://faq.invalid"+path) != "" {
			t.Fatal("unsafe attachment URL accepted")
		}
	}
	if j.attachmentURL("https://faq.invalid:8443"+tail) != "" {
		t.Fatal("unsafe attachment URL accepted")
	}
}

func TestAttachmentPolicy(t *testing.T) {
	j := job{config: config{hosts: map[string]bool{"files.example.invalid": true}}}
	for _, u := range []string{"http://files.example.invalid/file", "https://files.example.invalid.other/file", "https://files.example.invalid@other/file", "https://user@files.example.invalid/file", "https://files.example.invalid:9999/x"} {
		if j.attachmentURL(u) != "" {
			t.Fatal("unsafe attachment URL accepted")
		}
	}
	for _, name := range []string{"demo.sh", "app.EXE", "payload.js", "photo.jpg.exe", "demo.html", "x.lnk"} {
		if !strings.HasSuffix(suffix(name, "text/plain", []byte("sample content")), ".blocked") {
			t.Fatal(name)
		}
	}
	if suffix("file.JPG", "image/jpeg", []byte("text")) != ".JPG.blocked" {
		t.Fatal("incorrect MIME handling")
	}
	if suffix("file.PNG", "image/png", []byte("\x89PNG\r\n\x1a\n")) != ".PNG" {
		t.Fatal("PNG blocked")
	}
}

func TestHistoryBoundary(t *testing.T) {
	if !overlaps([]string{"1", "2", "3"}, []string{"2", "3", "4"}) || overlaps([]string{"1", "2"}, []string{"3", "1"}) {
		t.Fatal("incorrect overlap detection")
	}
	a := object{"data": object{"id": 7, "value": []int{1, 2}}}
	b := object{"data": object{"value": []int{1, 2}, "id": 7}}
	if hash(encode(a)) != hash(encode(b)) {
		t.Fatal("unstable object order")
	}
	obj(b["data"])["value"] = []int{2, 1}
	if hash(encode(a)) == hash(encode(b)) {
		t.Fatal("lost array order")
	}
}

// Simulate corruption after the resume checks, while the replacement TAR is built.
func TestFailedTarReplacement(t *testing.T) {
	dir := t.TempDir()
	j := job{config: config{root: dir, Format: "jsonl", Flags: map[string]bool{"attachments": true}}, dir: dir}
	old := j.path("attachments.tar")
	atomic(old, []byte("previous archive"))
	path := "10/1/1.txt"
	blob := j.path("blob-" + hash([]byte(path)))
	atomic(blob, []byte("hello"))
	attachment := object{"path": path, "file_id": 1, "file_size": 5, "_sha256": hash([]byte("hello"))}
	message := object{"message_id": 1, "author": "user", "note": 0, "attachments": []any{attachment}}
	ticket := object{"case_id": 10, "messages": []any{message}}
	part := j.path("case-10")
	j.saveTicket(part, ticket)
	j.validateBlobs(ticket)
	atomic(blob, []byte("other"))
	expectFailure(t, "attachment integrity", func() {
		ref := indexedTicket{path: part, digest: sha256.Sum256(encode(object{"case_id": 10}))}
		j.writeRows([]indexedTicket{ref}, nil, map[string]int{})
	})
	b, err := os.ReadFile(old)
	if err != nil || string(b) != "previous archive" || exists(j.path("attachments.tar.tmp")) {
		t.Fatal("failed build replaced previous TAR or left temporary output")
	}
}

func TestRequestCategories(t *testing.T) {
	var stats requestStats
	stats.record("/api/cases.json", false, false)
	stats.record("/api/cases/10/messages.json", false, false)
	stats.record("/api/cases/10/changelog.json", false, false)
	stats.record("/api/users/1.json", false, false)
	stats.record("/api/staff.json", false, false)
	// An attachment URL can have the same suffix as an API endpoint.
	stats.record("/files/messages.json", true, false)
	stats.record("/files/messages.json", true, true)
	want := requestStats{cases: 1, messages: 1, history: 1, profiles: 1, dictionaries: 1, attachments: 2, retries: 1}
	if stats != want {
		t.Fatalf("unexpected request breakdown: %+v", stats)
	}
}

func TestScheduledReply(t *testing.T) {
	messages := []object{
		{"author": "user", "note": 0, "created_at": time.Unix(1, 0).UTC().Format(time.RFC1123Z)},
		{"author": "staff", "note": 0, "sent_at": time.Now().Add(time.Hour).Format(time.RFC1123Z)},
	}
	if reply(messages) != nil {
		t.Fatal("unsent reply counted")
	}
}
