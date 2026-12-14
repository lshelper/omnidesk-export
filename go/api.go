package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"math"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"
)

func (j *job) setRate() {
	fixed := strings.TrimSuffix(j.rpm, "%")
	require(match("^[1-9][0-9]{0,3}$", fixed), "invalid rpm: use decimal digits without leading zeros")
	n := num(fixed)
	require(n > 0 && n <= 1500, "invalid rpm")
	if fixed != j.rpm {
		require(n <= 100, "invalid percentage")
		j.percent = n
		n = 1
	}
	j.pace = time.Minute / time.Duration(n)
}

func (j *job) reserveUntil(t time.Time) {
	j.next = t
	atomic(j.rateFile, []byte(strconv.FormatFloat(float64(t.UnixNano())/1e9, 'f', 6, 64)))
}

func retryAfter(r *http.Response) int {
	s := r.Header.Get("Retry-After")
	if s == "" {
		s = r.Header.Get("retry_after")
	}
	wait, _ := strconv.Atoi(s)
	if t, e := http.ParseTime(s); e == nil {
		wait = int(math.Ceil(time.Until(t).Seconds()))
	}
	return wait
}

func (j *job) limits(r *http.Response, start time.Time) {
	n, _ := strconv.Atoi(r.Header.Get("rate_limit_per_minute"))
	if n > 0 {
		j.limit = n
	}
	if j.percent > 0 && j.limit > 0 {
		rate := float64(j.limit) * float64(j.percent) / 100
		if rate >= 1 {
			rate = math.Floor(rate)
		}
		j.pace = time.Duration(float64(time.Minute) / rate)
	}
	next := start.Add(j.pace)
	if j.percent == 0 && j.limit > 0 {
		next = later(next, time.Now().Add(time.Minute/time.Duration(j.limit)))
	}
	wait := retryAfter(r)
	left, e := strconv.Atoi(r.Header.Get("api_calls_left"))
	if r.StatusCode == 429 || (e == nil && left <= max(1, (j.limit+4)/5)) {
		if wait <= 0 {
			wait = 60
		}
		wait++
		j.event("WARN", "RATE_LIMIT_WAIT", " delay_s=", wait)
	} else if r.StatusCode < 400 {
		wait = 0
	}
	if wait > 0 {
		next = later(next, time.Now().Add(time.Duration(wait)*time.Second))
	}
	j.reserveUntil(next)
	if j.percent > 0 && j.limit == 0 && r.StatusCode == 200 {
		fail("missing rate_limit_per_minute, use fixed rpm")
	}
}

func later(a, b time.Time) time.Time {
	if a.After(b) {
		return a
	}
	return b
}

func (s *requestStats) record(path string, attachment, retry bool) {
	if retry {
		s.retries++
	}
	switch {
	case attachment:
		s.attachments++
	case path == "/api/cases.json":
		s.cases++
	case strings.HasSuffix(path, "/messages.json"):
		s.messages++
	case strings.HasSuffix(path, "/changelog.json"):
		s.history++
	case strings.HasPrefix(path, "/api/users/"):
		s.profiles++
	default:
		s.dictionaries++
	}
}

// External attachment hosts never receive the account credentials.
func (j *job) get(target string, attachment bool, consume func(io.Reader, http.Header) error) {
	if !attachment {
		target = "https://" + j.Host + "/api/" + target
	}
	for attempt := 1; attempt <= 4; attempt++ {
		time.Sleep(time.Until(j.next))
		req, e := http.NewRequest("GET", target, nil)
		require(e == nil, "invalid request")
		accountRequest := !attachment || sameAccountOrigin(req.URL.Host, j.Host)
		if accountRequest {
			req.SetBasicAuth(j.email, j.key)
		}
		start := time.Now()
		pace := j.pace
		if j.limit > 0 {
			pace = max(pace, time.Minute/time.Duration(j.limit))
		}
		j.reserveUntil(start.Add(pace))
		if j.requests == 0 {
			j.firstRequest = start
		}
		j.requests++
		j.stats.record(req.URL.Path, attachment, attempt > 1)
		r, e := j.client.Do(req)
		status := 0
		if e == nil {
			status = r.StatusCode
			func() {
				defer r.Body.Close()
				if accountRequest {
					j.limits(r, start)
				}
				if status == 200 {
					e = consume(r.Body, r.Header)
				}
			}()
			if status == 200 && e == nil {
				if attempt > 1 {
					j.event("INFO", "HTTP_RECOVERED", " attempts=", attempt)
				}
				return
			}
		}
		if attempt == 4 || (e == nil && !slices.Contains([]int{408, 429, 500, 502, 503, 504}, status)) {
			if e != nil {
				fail("transfer failed after %d attempts", attempt)
			}
			panic(failure{fmt.Sprintf("HTTP %d", status), status})
		}
		j.event("WARN", "HTTP_RETRY", " status=", status, " attempt=", attempt)
		backoff := time.Second << (attempt - 1)
		if !accountRequest {
			// A file server's retry delay applies only to this download.
			if r != nil {
				wait := retryAfter(r)
				if status == 429 && wait <= 0 {
					wait = 60
				}
				backoff = max(backoff, time.Duration(wait)*time.Second)
			}
			time.Sleep(backoff)
		} else {
			j.reserveUntil(later(j.next, time.Now().Add(backoff)))
		}
	}
}

func decoder(r io.Reader) *json.Decoder {
	d := json.NewDecoder(r)
	d.UseNumber()
	return d
}

func obj(v any) object {
	o, ok := v.(object)
	require(ok, "invalid object")
	return o
}

func list(v any) []any {
	a, ok := v.([]any)
	require(ok, "invalid list")
	return a
}

func integer(v any) int { return num(str(v)) }

func id(v any) int {
	n := integer(v)
	require(n > 0, "invalid ID")
	return n
}

func optionalID(v any) any {
	if opt(v) == nil {
		return nil
	}
	return integer(v)
}

// json.Valid checks escape syntax but encoding/json replaces unpaired
// UTF-16 surrogates with U+FFFD. Consume escapes in pairs so a literal
// backslash followed by "uD800" remains ordinary text.
func validAPIJSON(data []byte) bool {
	if !utf8.Valid(data) || !json.Valid(data) {
		return false
	}
	for {
		i := bytes.IndexByte(data, '\\')
		if i < 0 {
			return true
		}
		data = data[i+1:]
		if data[0] != 'u' {
			data = data[1:]
			continue
		}
		unit, _ := strconv.ParseUint(string(data[1:5]), 16, 16)
		data = data[5:]
		if unit < 0xD800 || unit > 0xDFFF {
			continue
		}
		if unit >= 0xDC00 || len(data) < 6 || data[0] != '\\' || data[1] != 'u' {
			return false
		}
		low, _ := strconv.ParseUint(string(data[2:6]), 16, 16)
		if low < 0xDC00 || low > 0xDFFF {
			return false
		}
		data = data[6:]
	}
}

func (j *job) json(path string) []byte {
	var b []byte
	j.get(path, false, func(r io.Reader, _ http.Header) error {
		var e error
		b, e = io.ReadAll(io.LimitReader(r, (128<<20)+1))
		return e
	})
	require(len(b) <= 128<<20 && validAPIJSON(b), "invalid API JSON or response too large")
	return b
}

type page struct {
	total int
	rows  []object
}

func (j *job) page(path, key string, p int, q url.Values) page {
	if q == nil {
		q = url.Values{}
	}
	if key != "language" && key != "custom_channel" {
		q.Set("page", str(p))
		q.Set("limit", "100")
		path += "?" + q.Encode()
	}
	// Omni uses numeric object keys for rows. Preserve wire order.
	d := decoder(bytes.NewReader(j.json(path)))
	token, e := d.Token()
	check(e)
	require(token == json.Delim('{'), "invalid API page")
	out := page{total: -1}
	history := false
	for d.More() {
		k, e := d.Token()
		check(e)
		var v any
		check(d.Decode(&v))
		switch k {
		case "total_count":
			out.total = integer(v)
		case "changelog":
			require(key == "changelog", "unexpected changelog")
			history = true
			for _, item := range list(v) {
				out.rows = append(out.rows, obj(item))
			}
		default:
			require(key != "changelog", "unexpected history row")
			out.rows = append(out.rows, obj(obj(v)[key]))
		}
	}
	require(out.total >= 0 && (key != "changelog" || history), "missing total_count or changelog")
	return out
}

func (j *job) all(path, key string, q url.Values) []object {
	var rows []object
	seen := map[int]bool{}
	total := -1
	for p := 1; ; p++ {
		data := j.page(path, key, p, q)
		if total < 0 {
			total = data.total
		}
		require(total == data.total && len(rows)+len(data.rows) <= total, "inconsistent "+key+" page")
		field := key + "_id"
		if key == "custom_channel" {
			field = "channel_id"
		}
		for _, v := range data.rows {
			k := id(v[field])
			require(!seen[k], "duplicate "+key)
			seen[k] = true
			rows = append(rows, v)
		}
		if len(rows) == total || key == "language" || key == "custom_channel" {
			return rows
		}
		require(len(data.rows) > 0, "incomplete "+key+" page")
	}
}

func (j *job) caseQuery(from, to int64) url.Values {
	q := url.Values{"from_time": {str(from)}, "to_time": {str(to)}, "sort": {"created_at_asc"}, "show_first_response_time": {"true"}}
	for k, v := range map[string]string{"group_id": j.Group, "channel": j.Channel, "status": j.Status} {
		if v != "" {
			q.Set(k, v)
		}
	}
	if j.on("includeActiveChats") {
		q.Set("show_active_chats", "true")
	}
	if j.on("includeMergedCases") {
		q.Set("show_merged_cases", "true")
	}
	for _, v := range split(j.Labels) {
		q.Add("labels[]", v)
	}
	return q
}

func (j *job) cases(from, to int64) []object {
	q := j.caseQuery(from, to)
	rows := []object{}
	total := -1
	for p := 1; p <= 500; p++ {
		data := j.page("cases.json", "case", p, q)
		if total < 0 {
			total = data.total
		}
		if total > 50000 {
			require(from < to, "too many cases per second")
			mid := from + (to-from)/2
			rows = append(j.cases(from, mid), j.cases(mid+1, to)...)
			require(len(rows) == total, "case count changed across intervals")
			return rows
		}
		require(total == data.total && len(rows)+len(data.rows) <= total, "case count changed")
		for _, row := range data.rows {
			rows = append(rows, j.ticket(row, from, to))
		}
		if len(rows) == total {
			return rows
		}
		require(len(data.rows) > 0, "empty case page")
	}
	fail("case page limit")
	return nil
}
