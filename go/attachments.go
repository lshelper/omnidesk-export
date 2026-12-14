package main

import (
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"unicode/utf8"

	"github.com/gabriel-vasile/mimetype"
)

var extensions = map[string]string{
	"image/jpeg":      "jpg jpeg jpe jfif",
	"image/png":       "png",
	"image/gif":       "gif",
	"image/webp":      "webp",
	"image/bmp":       "bmp",
	"image/tiff":      "tif tiff",
	"image/heic":      "heic",
	"image/heif":      "heif",
	"image/avif":      "avif",
	"application/pdf": "pdf",
	"application/vnd.openxmlformats-officedocument.wordprocessingml.document":   "docx",
	"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet":         "xlsx",
	"application/vnd.openxmlformats-officedocument.presentationml.presentation": "pptx",
	"text/plain":                  "txt",
	"text/csv":                    "csv",
	"audio/mpeg":                  "mp3",
	"audio/ogg":                   "ogg oga opus",
	"audio/wav":                   "wav",
	"audio/mp4":                   "m4a",
	"video/mp4":                   "mp4 m4v",
	"video/quicktime":             "mov",
	"video/webm":                  "webm",
	"application/zip":             "zip",
	"application/x-7z-compressed": "7z",
	"application/vnd.rar":         "rar",
	"application/gzip":            "gz",
}

const prefixLimit = 65536

// Include the rest of a UTF-8 character crossing the sample boundary.
// Invalid bytes and incomplete characters at EOF still reach utf8.Valid.
func attachmentPrefix(data []byte) []byte {
	end := min(len(data), prefixLimit)
	for end < len(data) && end < prefixLimit+utf8.UTFMax-1 && !utf8.RuneStart(data[end]) {
		end++
	}
	return data[:end]
}

func suffix(name, mime string, prefix []byte) string {
	ext := filepath.Ext(name)
	if ext != "" && !match("^[.][A-Za-z0-9]{1,16}$", ext) {
		return ".blocked"
	}
	blocked := ext + ".blocked"
	if len(prefix) == 0 {
		return blocked
	}
	detected := strings.Split(mimetype.Detect(prefix).String(), ";")[0]
	declared := strings.ToLower(strings.TrimSpace(strings.Split(mime, ";")[0]))
	if detected == "text/plain" {
		if !utf8.Valid(prefix) || strings.ContainsAny(string(prefix), "\x00") {
			return blocked
		}
		if declared == "text/csv" {
			detected = declared
		}
	}
	formats := extensions[detected]
	if formats == "" || (declared != "" && declared != "application/octet-stream" && declared != detected) {
		return blocked
	}
	if ext == "" {
		return "." + strings.Fields(formats)[0]
	}
	if strings.EqualFold(ext, ".tmp") && strings.HasPrefix(detected, "image/") {
		return ext
	}
	for _, candidate := range strings.Fields(formats) {
		if strings.EqualFold(ext, "."+candidate) {
			return ext
		}
	}
	return blocked
}

func sameAccountOrigin(host, account string) bool {
	return strings.EqualFold(strings.TrimSuffix(host, ":443"), strings.TrimSuffix(account, ":443"))
}

func attachmentAliases(raw, account string) map[string]bool {
	aliases := map[string]bool{}
	if raw == "" {
		return aliases
	}
	for _, entry := range strings.Split(strings.ToLower(raw), ",") {
		source, target, ok := strings.Cut(entry, "=")
		require(ok && match("^[a-z0-9][a-z0-9.-]*(:[0-9]{1,5})?$", source) &&
			sameAccountOrigin(target, account) && !sameAccountOrigin(source, account), "invalid OMNIDESK_ATTACHMENT_HOST_MAP")
		aliases[strings.TrimSuffix(source, ":443")] = true
	}
	return aliases
}

// Escape raw filename bytes without decoding existing escapes in a signed path.
func escapeAttachmentPath(path string) string {
	const hex = "0123456789ABCDEF"
	var b strings.Builder
	for i := 0; i < len(path); i++ {
		c := path[i]
		if c == '%' && i+2 < len(path) && isHex(path[i+1]) && isHex(path[i+2]) {
			b.WriteString(path[i : i+3])
			i += 2
			continue
		}
		if c >= 'A' && c <= 'Z' || c >= 'a' && c <= 'z' || c >= '0' && c <= '9' ||
			strings.IndexByte("-._~!$&'()*+,;=:@/", c) >= 0 {
			b.WriteByte(c)
			continue
		}
		b.WriteByte('%')
		b.WriteByte(hex[c>>4])
		b.WriteByte(hex[c&15])
	}
	return b.String()
}

func isHex(c byte) bool {
	return c >= '0' && c <= '9' || c >= 'a' && c <= 'f' || c >= 'A' && c <= 'F'
}

// Empty means the URL was rejected. Never pass it to the HTTP client.
func (j *job) attachmentURL(raw string) string {
	path, query, has := strings.Cut(raw, "?")
	scheme, rest, ok := strings.Cut(path, "://")
	authority, filename, slash := strings.Cut(rest, "/")
	if !ok || !slash || !strings.EqualFold(scheme, "https") || strings.Contains(authority, "#") ||
		strings.Contains(raw, "\\") || strings.ContainsAny(query, " #") {
		return ""
	}
	// Omni returns literal tabs in the last path segment. Keep signed queries intact.
	start := strings.LastIndexByte(path, '/') + 1
	if match("[[:cntrl:]]", path[:start]) || match("[[:cntrl:]]", query) ||
		match("[[:cntrl:]]", strings.ReplaceAll(path[start:], "\t", "")) {
		return ""
	}
	u, e := url.Parse("https://" + authority + "/" + escapeAttachmentPath(filename))
	if e != nil || u.Host == "" || u.User != nil || u.Path == "" {
		return ""
	}
	if j.attachmentAliases[strings.TrimSuffix(strings.ToLower(u.Host), ":443")] {
		if !strings.HasPrefix(u.EscapedPath(), "/attachment/") || len(u.Path) <= len("/attachment/") ||
			match("(^|/)[.]{1,2}(/|$)", u.Path) || strings.ContainsAny(u.Path, "\\\x00\r\n") {
			return ""
		}
		u.Host = j.Host
	} else if !sameAccountOrigin(u.Host, j.Host) && !j.hosts[strings.ToLower(u.Host)] {
		return ""
	}
	if has {
		u.RawQuery = query
	}
	return u.String()
}

type attachment struct {
	id     int
	size   int64
	name   string
	mime   any
	target string
	inline bool
	mail   bool
}

func (j *job) prepareAttachments(caseID, messageID string, raw any) []attachment {
	previousStage := j.stage
	var out []attachment
	seen := map[int]bool{}
	if raw == nil {
		return out
	}
	for _, value := range list(raw) {
		item := obj(value)
		n, valid := optionalFieldID(item, "file_id").(int)
		require(valid && n > 0, "invalid attachment file_id")
		require(!seen[n], "duplicate attachment")
		seen[n] = true
		j.stage = "attachment case=" + caseID + " message=" + messageID + " file=" + str(n)
		bytes, valid := optionalFieldID(item, "file_size").(int)
		require(valid, "invalid attachment file_size")
		size := int64(bytes)
		require(size <= 077777777777, "attachment exceeds ustar size")
		name, ok := item["file_name"].(string)
		require(ok, "missing attachment name")
		_, validMIME := item["mime_type"].(string)
		require(item["mime_type"] == nil || validMIME, "invalid attachment mime_type")
		rawURL, _ := item["url"].(string)
		out = append(out, attachment{
			id: n, size: size, name: name, mime: item["mime_type"],
			target: j.attachmentURL(rawURL),
		})
		j.stage = previousStage
	}
	return out
}

func (j *job) download(caseID, messageID string, items []attachment) []object {
	previousStage := j.stage
	out := make([]object, 0, len(items))
	for _, item := range items {
		j.stage = "attachment case=" + caseID + " message=" + messageID + " file=" + str(item.id)
		meta := object{
			"file_id": item.id, "file_name": item.name, "mime_type": item.mime,
			"file_size": item.size, "path": nil,
		}
		if item.target == "" {
			meta["error"] = "invalid_attachment_url"
			j.event("WARN", "ATTACHMENT_SKIPPED", " ", j.stage, " reason=invalid_attachment_url")
			out = append(out, meta)
			j.stage = previousStage
			continue
		}
		limit := item.size
		target, err := url.Parse(item.target)
		check(err)
		item.mail = item.name == "email_html_version.html" && item.mime == "text/html" &&
			sameAccountOrigin(target.Host, j.Host) && strings.HasPrefix(target.EscapedPath(), "/attachment/")
		if item.mail {
			limit += mailAllowance
		}
		if item.inline {
			limit = inlineLimit
		}
		j.space(limit + 2048)
		base := caseID + "/" + messageID + "/" + str(item.id)
		if item.inline {
			meta["inline"] = true
			meta["file_size"] = nil
		}
		j.storeBlob(item, base, limit, meta)
		// Preserve the file context on failure, but never carry it to the next item.
		j.stage = previousStage
		out = append(out, meta)
	}
	return out
}

var htmlElement = regexp.MustCompile("(?i)<[a-z][a-z0-9:-]*(?:\\s[^<>]*)?/?>")

// Match an error heading or page, not an error quoted in a support email.
var unavailablePage = regexp.MustCompile("(?i)<(?:html|title|body|h1)\\b[^>]*>\\s*(?:Файл недоступен|File not available|File unavailable)\\s*</(?:html|title|body|h1)>")

func validMailResponse(prefix []byte, mime string, disposition bool) bool {
	return disposition && mime == "text/html" && htmlElement.Match(prefix) && !unavailablePage.Match(prefix)
}

func (j *job) storeBlob(item attachment, base string, limit int64, meta object) {
	if item.inline {
		// Deleted inline resources are optional. Fail normally on quota, auth and I/O errors.
		defer func() {
			if err := recover(); err != nil {
				httpFailure, ok := err.(failure)
				if !ok || (httpFailure.status != 404 && httpFailure.status != 410) {
					panic(err)
				}
				meta["error"] = "inline_not_found"
				meta["http_status"] = httpFailure.status
				j.event("WARN", "ATTACHMENT_SKIPPED", " ", j.stage, " reason=inline_not_found status=", httpFailure.status)
			}
		}()
	}
	f, e := os.CreateTemp(j.dir, ".download-*")
	check(e)
	defer f.Close()
	defer os.Remove(f.Name())
	var actual int64
	var mime string
	var disposition bool
	j.get(item.target, true, func(r io.Reader, h http.Header) error {
		mime = strings.ToLower(strings.TrimSpace(strings.SplitN(h.Get("Content-Type"), ";", 2)[0]))
		disposition = strings.EqualFold(strings.TrimSpace(strings.SplitN(h.Get("Content-Disposition"), ";", 2)[0]), "attachment")
		check(f.Truncate(0))
		_, e := f.Seek(0, 0)
		check(e)
		n, e := io.Copy(f, io.LimitReader(r, limit))
		if e != nil {
			return e
		}
		extra, e := io.Copy(io.Discard, r)
		actual = n + extra
		return e
	})
	prefix := make([]byte, min(actual, limit, prefixLimit+utf8.UTFMax-1))
	_, e = f.ReadAt(prefix, 0)
	check(e)
	check(f.Close())
	declared := str(item.mime)
	if item.inline {
		declared = mime
	}
	ext := suffix(item.name, declared, attachmentPrefix(prefix))
	reason := ""
	if item.inline {
		meta["actual_size"] = actual
		if actual > limit || !strings.HasPrefix(mime, "image/") || strings.HasSuffix(ext, ".blocked") {
			reason = "invalid_inline_image"
		} else {
			meta["mime_type"] = mime
			meta["file_size"] = actual
		}
	} else if !item.mail && actual == item.size && mime == "text/html" && unavailablePage.Match(prefix) {
		meta["actual_size"] = actual
		reason = "attachment_unavailable"
	} else if item.mail && !validMailResponse(prefix, mime, disposition) {
		meta["actual_size"] = actual
		reason = "invalid_mail_response"
		if actual != item.size {
			reason = "size_mismatch"
		}
	} else if actual != item.size {
		meta["actual_size"] = actual
		if item.mail && actual > item.size && actual <= limit {
			meta["size_mismatch"] = true
			ext = ".html.blocked"
			j.event("INFO", "ATTACHMENT_SIZE_MISMATCH_SAVED", " ", j.stage, " expected=", item.size, " actual=", actual)
		} else {
			reason = "size_mismatch"
		}
	}
	if reason != "" {
		meta["error"] = reason
		j.event("WARN", "ATTACHMENT_SKIPPED", " ", j.stage, " reason=", reason, " expected=", item.size, " actual=", actual)
		return
	}
	path := base + ext
	meta["path"] = path
	meta["_sha256"] = digest(f.Name())
	check(os.Rename(f.Name(), j.path("blob-"+hash([]byte(path)))))
}
