// Command omnidesk-export exports a private archive from the Omnidesk API.
package main

import (
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"math"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"
)

type object = map[string]any

// Abort the current CLI operation, unwinding open files and the account lock.
// Only controlled diagnostics reach the console and log.
type failure struct {
	message string
	status  int
}

func fail(format string, args ...any) { panic(failure{message: fmt.Sprintf(format, args...)}) }

func check(err error) {
	if err != nil {
		var pe *os.PathError
		if errors.As(err, &pe) {
			fail("local I/O failed (%s): %v", pe.Op, pe.Err)
		}
		fail("I/O or data error (%T)", err)
	}
}

func require(ok bool, msg string) {
	if !ok {
		fail("%s", msg)
	}
}

func encode(v any) []byte {
	b, e := json.Marshal(v)
	check(e)
	return b
}

func hash(b []byte) string { return fmt.Sprintf("%x", sha256.Sum256(b)) }

func digest(path string) string {
	f, e := os.Open(path)
	check(e)
	defer f.Close()
	h := sha256.New()
	_, e = io.Copy(h, f)
	check(e)
	return fmt.Sprintf("%x", h.Sum(nil))
}

func atomic(path string, b []byte) {
	f, e := os.CreateTemp(filepath.Dir(path), ".tmp-*")
	check(e)
	defer os.Remove(f.Name())
	defer f.Close()
	_, e = f.Write(b)
	check(e)
	check(f.Sync())
	check(f.Close())
	check(os.Rename(f.Name(), path))
}

func num(s string) int {
	require(s != "" && s[0] >= '0' && s[0] <= '9', "invalid integer")
	n, e := strconv.Atoi(s)
	require(e == nil && n >= 0, "invalid nonnegative number")
	return n
}

func str(v any) string {
	if v == nil {
		return ""
	}
	return fmt.Sprint(v)
}

func split(s string) []string {
	if s == "" {
		return []string{}
	}
	return strings.Split(s, ",")
}

func opt(v any) any {
	if v == "" || v == "-" {
		return nil
	}
	return v
}

func match(p, s string) bool { return regexp.MustCompile(p).MatchString(s) }

func date(s string) time.Time {
	t, e := time.Parse(time.DateOnly, s)
	require(e == nil, "expected YYYY-MM-DD")
	return t
}

func duration(seconds float64) string {
	n := int(math.Ceil(seconds))
	return fmt.Sprintf("%02d:%02d:%02d", n/3600, n/60%60, n%60)
}

type config struct {
	Host, From, To, Channel, Group, Labels, Status, Format, Custom string
	Flags                                                          map[string]bool
	root, resume, rpm, email, key                                  string
	reserve, interval                                              int
	hosts, attachmentAliases                                       map[string]bool
}

func (c config) on(k string) bool { return c.Flags[k] }

func parse() config {
	c := config{Flags: map[string]bool{}, hosts: map[string]bool{}}
	flag.StringVar(&c.From, "from", "", "first UTC date YYYY-MM-DD")
	flag.StringVar(&c.To, "to", "", "last UTC date YYYY-MM-DD")
	flag.StringVar(&c.Channel, "channel", "", "channel code")
	flag.StringVar(&c.Group, "group", "", "group ID")
	flag.StringVar(&c.Labels, "labels", "", "comma-separated label IDs")
	flag.StringVar(&c.Status, "status", "", "open, waiting or closed")
	flag.StringVar(&c.Format, "format", "jsonl", "jsonl or csv")
	flag.StringVar(&c.Custom, "customFields", "", "cf_123,cf_456")
	flag.StringVar(&c.resume, "resume", "", "export ID")
	flag.StringVar(&c.rpm, "rpm", "10", "requests per minute or account share, e.g. 30%")
	flag.IntVar(&c.reserve, "minFreeGb", 5, "reserve in GiB")
	flag.IntVar(&c.interval, "logInterval", 60, "progress interval in seconds")
	for _, k := range strings.Fields("notes metadataOnly estimate dictionaries resolveNames attachments history includeHtml includeClients includeSource includeActiveChats includeMergedCases") {
		c.Flags[k] = k == "dictionaries"
		flag.Func(k, "0 or 1", func(s string) error {
			if s != "0" && s != "1" {
				return errors.New("expected 0 or 1")
			}
			c.Flags[k] = s == "1"
			return nil
		})
	}
	seen := map[string]bool{}
	for _, a := range os.Args[1:] {
		if a == "--help" || a == "-h" {
			flag.Usage()
			os.Exit(0)
		}
		k, v, ok := strings.Cut(a, "=")
		require(ok && strings.HasPrefix(k, "--") && v != "" && !seen[k], "use unique --name=value options")
		// flag.IntVar accepts base prefixes and octal numbers by default.
		if k == "--minFreeGb" || k == "--logInterval" {
			require(match("^[1-9][0-9]*$", v), "expected a positive decimal integer without leading zeros")
		}
		seen[k] = true
	}
	flag.Parse()
	require(!date(c.From).After(date(c.To)) && (c.Format == "jsonl" || c.Format == "csv"), "invalid dates or format")
	require(c.interval > 0 && c.interval <= 86400 && c.reserve > 0 && c.reserve <= 1000000, "invalid disk reserve or log interval")
	require(match("^(open|waiting|closed)?$", c.Status) && match("^([a-z][a-z0-9_]*)?$", c.Channel), "invalid status or channel")
	require(match("^([1-9][0-9]*)?$", c.Group) && match("^([1-9][0-9]*(,[1-9][0-9]*){0,19})?$", c.Labels), "invalid group or labels")
	require(match("^(cf_[1-9][0-9]*(,cf_[1-9][0-9]*){0,19})?$", c.Custom), "invalid custom fields")
	require(!c.on("resolveNames") || c.on("dictionaries"), "resolveNames requires dictionaries")
	require(!c.on("metadataOnly") || !(c.on("includeHtml") || c.on("includeClients") || c.on("includeSource") || c.on("attachments") || c.Custom != ""), "metadataOnly conflicts with content flags")
	require(c.resume == "" || (!c.on("estimate") && match("^[0-9a-f]{16}$", c.resume)), "invalid resume")
	c.Host = strings.ToLower(os.Getenv("OMNIDESK_HOST"))
	c.email = os.Getenv("OMNIDESK_EMAIL")
	c.key = os.Getenv("OMNIDESK_API_KEY")
	require(c.email != "" && c.key != "" && c.Host != "", "set OMNIDESK_HOST, OMNIDESK_EMAIL and OMNIDESK_API_KEY")
	for _, h := range append(split(strings.ToLower(os.Getenv("OMNIDESK_ATTACHMENT_HOSTS"))), c.Host) {
		require(match("^[a-z0-9][a-z0-9.-]*(:[0-9]{1,5})?$", h), "invalid hostname")
		c.hosts[h] = true
	}
	c.attachmentAliases = attachmentAliases(os.Getenv("OMNIDESK_ATTACHMENT_HOST_MAP"), c.Host)
	c.root = os.Getenv("OMNIDESK_OUTPUT")
	if c.root == "" {
		c.root = "exports"
	}
	return c
}

type requestStats struct {
	cases, messages, history, profiles, dictionaries, attachments int
	retries, profileHits, replayedCases                           int
	reported                                                      bool
}

type job struct {
	stats    requestStats
	profiles map[string]object
	config
	dir, rateFile, stage               string
	client                             *http.Client
	next, started, last, firstRequest  time.Time
	pace                               time.Duration
	percent, limit, requests, warnings int
	log                                *os.File
}

func (j *job) space(extra int64) {
	var st syscall.Statfs_t
	check(syscall.Statfs(j.root, &st))
	require(int64(st.Bavail)*int64(st.Bsize)-extra >= int64(j.reserve)<<30, "insufficient free disk space")
}

func (j *job) event(level, name string, fields ...any) {
	if level == "WARN" {
		j.warnings++
	}
	if j.log != nil {
		_, e := fmt.Fprintf(j.log, "%s %s %s%s\n", time.Now().UTC().Format(time.RFC3339), level, name, fmt.Sprint(fields...))
		check(e)
	}
}

func (j *job) requestSummary() {
	s := &j.stats
	if s.reported {
		return
	}
	s.reported = true
	j.event("INFO", "REQUESTS", " total=", j.requests, " cases=", s.cases,
		" messages=", s.messages, " history=", s.history, " profiles=", s.profiles,
		" dictionaries=", s.dictionaries, " attachments=", s.attachments,
		" retries=", s.retries, " profile_hits=", s.profileHits,
		" staff_page_hits=0 replayed_cases=", s.replayedCases)
}

// Normalize only the shared lock and rate key, preserving existing resume signatures.
func accountIdentity(host string) string {
	domain, port, explicit := strings.Cut(strings.ToLower(host), ":")
	domain = strings.TrimRight(domain, ".")
	if explicit {
		n := num(port)
		if n != 443 {
			return domain + ":" + strconv.Itoa(n)
		}
	}
	return domain
}

func (j *job) run() {
	j.started = time.Now()
	transport := http.DefaultTransport.(*http.Transport).Clone()
	if pem := os.Getenv("SSL_CERT_FILE"); pem != "" {
		data, e := os.ReadFile(pem)
		check(e)
		pool := x509.NewCertPool()
		require(pool.AppendCertsFromPEM(data), "invalid SSL_CERT_FILE")
		transport.TLSClientConfig = &tls.Config{RootCAs: pool, MinVersion: tls.VersionTLS12}
	}
	j.client = &http.Client{Transport: transport, Timeout: 120 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	j.setRate()
	check(os.MkdirAll(j.root, 0700))
	privateDir(j.root)
	prefix := filepath.Join(j.root, ".account-"+hash([]byte(accountIdentity(j.Host))))
	lock, e := os.OpenFile(prefix+".lock", os.O_CREATE|os.O_RDWR, 0600)
	check(e)
	defer lock.Close()
	require(syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB) == nil, "export already running")
	j.rateFile = prefix + ".rate"
	if b, e := os.ReadFile(j.rateFile); e == nil {
		t, e := strconv.ParseFloat(string(b), 64)
		require(e == nil && t >= 0 && t < 9e9, "invalid rate state")
		j.next = time.Unix(0, int64(t*1e9))
	} else if !os.IsNotExist(e) {
		check(e)
	}
	if j.on("estimate") {
		j.estimate()
		return
	}
	id := j.resume
	event := "RESUME"
	if id == "" {
		j.space(0)
		var b [8]byte
		_, e := rand.Read(b[:])
		check(e)
		id = fmt.Sprintf("%x", b)
		event = "START"
		check(os.Mkdir(filepath.Join(j.root, id), 0700))
	}
	j.dir = filepath.Join(j.root, id)
	privateDir(j.dir)
	if j.resume != "" {
		entries, err := os.ReadDir(j.dir)
		check(err)
		for _, entry := range entries {
			require(entry.Type()&os.ModeSymlink == 0, "unexpected symlink in export directory")
		}
	}
	state := j.initialState()
	fmt.Println("Directory:", j.dir)
	j.log, e = os.OpenFile(j.path("export.log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0600)
	check(e)
	defer j.log.Close()
	defer func() {
		if v := recover(); v != nil {
			if f, ok := v.(failure); ok {
				j.requestSummary()
				j.event("ERROR", "EXPORT_FAILED", " stage=", j.stage, " reason=", strings.ReplaceAll(f.message, " ", "_"), " requests=", j.requests)
				j.event("INFO", "RESULT", " errors=1 warnings=", j.warnings, " requests=", j.requests)
			}
			panic(v)
		}
	}()
	j.event("INFO", event, " from=", j.From, " to=", j.To, " format=", j.Format, " rpm=", j.rpm)
	j.export(state)
	j.event("INFO", "RESULT", " errors=0", " requests=", j.requests, " warnings=", j.warnings, " duration_s=", int(time.Since(j.started).Seconds()))
	fmt.Println("Archive:", j.path("export.zip"))
}

func privateDir(path string) {
	i, e := os.Lstat(path)
	check(e)
	require(i.IsDir() && i.Mode().Perm()&0077 == 0, "output directory must be private (0700)")
}

func (j *job) path(name string) string { return filepath.Join(j.dir, name) }

func main() {
	syscall.Umask(0077)
	defer func() {
		if v := recover(); v != nil {
			if f, ok := v.(failure); ok {
				fmt.Fprintln(os.Stderr, "Export failed:", f.message)
			} else {
				fmt.Fprintln(os.Stderr, "Export failed: internal error")
			}
			os.Exit(1)
		}
	}()
	j := job{config: parse()}
	j.run()
}
