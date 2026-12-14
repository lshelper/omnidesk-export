package main

import (
	"bytes"
	"math"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"golang.org/x/net/html"
)

const ticketKeys = "case_id created_at channel group_id status subject case_number closed_at labels priority rating staff_id first_response_speed user_id rated_staff_id rating_comment updated_at language_id deleted spam"
const messageKeys = "case_id message_id created_at sent_at author note content staff_id user_id rating rating_comment rated_staff_id"
const nameKeys = "language_name rated_staff_name group_name channel_name label_names staff_name status_name priority_name rating_name"

var decimalMinutes = regexp.MustCompile(`^[0-9]+([.][0-9]+)?$`)

func parseTime(v any) (time.Time, bool) {
	t, e := time.Parse(time.RFC1123Z, str(v))
	return t, e == nil && t.Format(time.RFC1123Z) == str(v)
}

func pick(o object, fields string) object {
	r := object{}
	for _, k := range strings.Fields(fields) {
		r[k] = o[k]
	}
	return r
}

func (j *job) normalizeRating(t object) {
	t["rating"] = opt(t["rating"])
	require(t["rating"] == nil || slices.Contains(strings.Fields("low middle high"), str(t["rating"])), "invalid rating")
	t["rating_comment"] = opt(t["rating_comment"])
	if j.on("metadataOnly") {
		t["rating_comment"] = nil
	}
	if v := t["rating_comment"]; v != nil {
		_, ok := v.(string)
		require(ok, "invalid rating_comment")
	}
}

func (j *job) ticket(row object, from, to int64) object {
	t := pick(row, ticketKeys)
	t["case_id"] = id(row["case_id"])
	created, ok := parseTime(t["created_at"])
	require(ok && created.Unix() >= from && created.Unix() <= to, "date filter mismatch")
	for _, k := range []string{"status", "channel", "subject"} {
		t[k] = textField(row, k)
	}
	require(j.Status == "" || j.Status == t["status"], "status filter mismatch")
	t["group_id"] = optionalFieldID(row, "group_id")
	require(j.Group == "" || j.Group == str(t["group_id"]), "group filter mismatch")
	require(j.Channel == "" || j.Channel == t["channel"] || ((j.Channel == "sync" || j.Channel == "async") && t["channel"] != ""), "channel filter mismatch")
	labels := []int{}
	matches := j.Labels == ""
	if row["labels"] != nil {
		for _, v := range list(row["labels"]) {
			n := id(v)
			labels = append(labels, n)
			matches = matches || slices.Contains(split(j.Labels), str(n))
		}
	}
	require(matches, "label filter mismatch")
	t["labels"] = labels
	for _, k := range strings.Fields("case_number closed_at priority first_response_speed updated_at") {
		t[k] = opt(t[k])
	}
	if v := t["case_number"]; v != nil {
		text, ok := v.(string)
		require(ok && strings.TrimSpace(text) != "" && !match("[[:cntrl:]]", text), "invalid case number")
	}
	for _, k := range []string{"closed_at", "updated_at"} {
		if t[k] != nil {
			_, ok := parseTime(t[k])
			require(ok, "invalid "+k)
		}
	}
	require(t["priority"] == nil || slices.Contains(strings.Fields("low normal high critical"), str(t["priority"])), "invalid priority")
	j.normalizeRating(t)
	for _, k := range strings.Fields("staff_id user_id rated_staff_id language_id") {
		t[k] = optionalID(t[k])
	}
	for _, k := range []string{"deleted", "spam"} {
		if t[k] != nil {
			t[k] = bit(t[k], k)
		}
	}
	if v := t["first_response_speed"]; v != nil {
		if text, ok := v.(string); ok {
			require(decimalMinutes.MatchString(text), "invalid first_response_speed")
		}
		n, e := strconv.ParseFloat(str(v), 64)
		require(e == nil && n >= 0 && !math.IsInf(n, 0), "invalid first_response_speed")
		t["first_response_speed"] = n
	}
	if j.on("metadataOnly") {
		t["subject"] = ""
	}
	if j.on("includeSource") {
		t["channel_source"] = opt(textField(row, "channel_source"))
	}
	if j.Custom != "" {
		fields := object{}
		if m, ok := row["custom_fields"].(object); ok {
			for _, k := range split(j.Custom) {
				if v, exists := m[k]; exists {
					fields[k] = v
				}
			}
		} else if row["custom_fields"] != nil {
			empty, ok := row["custom_fields"].([]any)
			require(ok && len(empty) == 0, "invalid custom_fields")
		}
		t["custom_fields"] = fields
	}
	return t
}

func optionalFieldID(row object, field string) any {
	value := opt(row[field])
	if value == nil {
		return nil
	}
	raw := str(value)
	n, err := strconv.Atoi(raw)
	require(err == nil && n >= 0 && strconv.Itoa(n) == raw, "invalid "+field)
	return n
}

func bit(v any, field string) int {
	switch str(v) {
	case "true", "1":
		return 1
	case "false", "0":
		return 0
	}
	fail("invalid %s flag", field)
	return 0
}

var breaks = regexp.MustCompile(" *[\\r\\n]( *[\\r\\n])* *")

func textField(row object, field string) string {
	if row[field] == nil {
		return ""
	}
	text, ok := row[field].(string)
	require(ok, "invalid "+field)
	return text
}

func messageText(content, source string) string {
	if strings.TrimSpace(content) != "" {
		return content
	}
	if source == "" {
		return ""
	}
	doc, e := html.Parse(strings.NewReader(strings.ReplaceAll(source, "\x00", "")))
	check(e)
	var b strings.Builder
	var parts []string
	flush := func() {
		text := strings.Trim(breaks.ReplaceAllString(b.String(), "\n"), " \t\r\n")
		if text != "" {
			parts = append(parts, text)
		}
		b.Reset()
	}
	var visit func(*html.Node, bool)
	visit = func(n *html.Node, pre bool) {
		if n.Type == html.TextNode {
			if n.Parent.Data != "tr" || strings.TrimSpace(n.Data) != "" {
				b.WriteString(n.Data)
			}
			return
		}
		if n.Type != html.DocumentNode && n.Type != html.ElementNode {
			return
		}
		block := false
		switch n.Data {
		case "img":
			for _, attr := range n.Attr {
				if attr.Key == "alt" && strings.TrimSpace(attr.Val) != "" {
					b.WriteString(attr.Val)
					break
				}
			}
			return
		case "head", "script", "style", "template":
			return
		case "pre":
			if !pre {
				flush()
				for c := n.FirstChild; c != nil; c = c.NextSibling {
					visit(c, true)
				}
				if b.Len() > 0 {
					parts = append(parts, b.String())
				}
				b.Reset()
				return
			}
		case "p", "div", "ul", "ol", "tr", "h1", "h2", "h3", "h4", "h5", "h6",
			"blockquote", "section", "article", "header", "footer", "aside", "main", "nav",
			"address", "figure", "figcaption", "hr", "dl", "dt", "dd", "table", "caption":
			block = true
			b.WriteByte('\n')
		case "li":
			b.WriteString("\n- ")
		case "br":
			b.WriteByte('\n')
		}
		cell := false
		for c := n.FirstChild; c != nil; c = c.NextSibling {
			if c.Type == html.ElementNode && (c.Data == "td" || c.Data == "th") {
				if cell {
					b.WriteByte('\t')
				}
				cell = true
			}
			visit(c, pre)
		}
		if block {
			b.WriteByte('\n')
		}
	}
	visit(doc, false)
	flush()
	return strings.Join(parts, "\n")
}

type attachmentEstimate struct {
	count int
	bytes int64
}

func (a *attachmentEstimate) add(items []attachment, weight int) {
	for _, item := range items {
		if item.target == "" {
			continue
		}
		size := item.size
		require(size <= (math.MaxInt64-a.bytes)/int64(weight), "attachment estimate too large")
		a.count += weight
		a.bytes += size * int64(weight)
	}
}

func (j *job) messages(caseID string, estimate *attachmentEstimate, weight int) []object {
	rows := j.all("cases/"+caseID+"/messages.json", "message", url.Values{"order": {"asc"}})
	out := []object{}
	for _, row := range rows {
		if parent, present := row["case_id"]; present {
			require(str(id(parent)) == caseID, "message case_id mismatch")
		}
		note := bit(row["note"], "note")
		if note == 1 && !j.on("notes") {
			continue
		}
		staff, user := optionalID(row["staff_id"]), optionalID(row["user_id"])
		viaRule := false
		if flag, present := row["sent_via_rule"]; present {
			viaRule = bit(flag, "sent_via_rule") == 1
		}
		author := "unknown"
		switch {
		case row["message_type"] == "reply_rule" || viaRule:
			author = "automation"
		case staff != nil && staff != 0:
			author = "staff"
		case user != nil && user != 0:
			author = "user"
		}
		messageID := id(row["message_id"])
		created := opt(row["created_at"])
		if created != nil {
			if _, ok := parseTime(created); !ok {
				fail("invalid created_at case=%s message=%d", caseID, messageID)
			}
		}
		sent := opt(row["sent_at"])
		if sent != nil {
			_, ok := parseTime(sent)
			if !ok {
				fail("invalid sent_at case=%s message=%d", caseID, messageID)
			}
		}
		m := object{
			"message_id": messageID,
			"created_at": str(created),
			"sent_at":    sent,
			"note":       note,
			"staff_id":   staff,
			"user_id":    user,
			"author":     author,
			"content":    "",
		}
		m["rating"] = row["rating"]
		m["rating_comment"] = row["rating_comment"]
		m["rated_staff_id"] = optionalID(row["rated_staff_id"])
		j.normalizeRating(m)
		if !j.on("metadataOnly") {
			source := textField(row, "content_html")
			content := textField(row, "content")
			if estimate == nil {
				m["content"] = messageText(content, source)
				if j.on("includeHtml") {
					m["content_html"] = source
				}
			}
		}
		if j.on("attachments") {
			messageID := str(m["message_id"])
			items := j.prepareAttachments(caseID, messageID, row["attachments"])
			items = j.withInline(items, textField(row, "content_html"))
			if estimate != nil {
				estimate.add(items, weight)
			} else {
				m["attachments"] = j.download(caseID, messageID, items)
			}
		}
		out = append(out, m)
	}
	return out
}

func reply(messages []object) any {
	// Creation order may differ from send order.
	var user, staff time.Time
	now := time.Now()
	staffFirst := false
	for _, m := range messages {
		if m["note"] != 0 || (m["author"] != "staff" && m["author"] != "user") {
			continue
		}
		value := m["sent_at"]
		if value == nil {
			value = m["created_at"]
		}
		t, ok := parseTime(value)
		if !ok {
			return nil
		}
		if m["sent_at"] != nil && t.After(now) {
			continue
		}
		if m["author"] == "user" {
			if user.IsZero() || t.Before(user) {
				user = t
			}
		} else if staff.IsZero() || t.Before(staff) {
			staff = t
			staffFirst = user.IsZero() || t.Before(user)
		}
	}
	if user.IsZero() || staff.IsZero() || staff.Before(user) || (staff.Equal(user) && staffFirst) {
		return nil
	}
	return staff.Unix() - user.Unix()
}

func overlaps(prev, current []string) bool {
	for n := 1; n <= min(len(prev), len(current)); n++ {
		if slices.Equal(prev[len(prev)-n:], current[:n]) {
			return true
		}
	}
	return false
}

var actor = regexp.MustCompile("^[a-zA-Z_]+[0-9]*$")

func (j *job) history(caseID string) []object {
	result := []object{}
	seen := map[string]bool{}
	var prev []string
	total := -1
	for p := 1; ; p++ {
		for attempt := 0; ; attempt++ {
			data := j.page("cases/"+caseID+"/changelog.json", "changelog", p, nil)
			if total < 0 {
				total = data.total
			}
			require(total == data.total && len(result)+len(data.rows) <= total && (len(data.rows) > 0 || len(result) == total), "history count changed")
			fingerprints := []string{}
			for _, ev := range data.rows {
				// Compare the same representation that is written to the archive.
				normalizeIntegers(ev)
				fingerprints = append(fingerprints, hash(encode(ev)))
			}
			digest := hash(encode(fingerprints))
			if seen[digest] || overlaps(prev, fingerprints) {
				require(attempt == 0, "repeated history page")
				j.event("WARN", "HISTORY_RETRY", " case=", caseID, " page=", p)
				continue
			}
			seen[digest] = true
			prev = fingerprints
			for _, ev := range data.rows {
				kind, ok := ev["event"].(string)
				_, valid := ev["created_at"].(string)
				require(ok && valid, "invalid history event")
				item := pick(ev, "event created_at done_by old_value value")
				if !actor.MatchString(str(item["done_by"])) {
					item["done_by"] = nil
				}
				allowed := slices.Contains(strings.Fields("status staff group labels priority fixed_chat rules"), kind)
				if strings.HasPrefix(kind, "custom_field_") {
					allowed = slices.Contains(split(j.Custom), "cf_"+strings.TrimPrefix(kind, "custom_field_"))
				}
				if !allowed {
					item["old_value"] = nil
					item["value"] = nil
				}
				result = append(result, item)
			}
			break
		}
		if len(result) == total {
			return result
		}
	}
}

func (j *job) enrich(t object) {
	k := str(t["case_id"])
	j.stage = "messages case=" + k
	messages := j.messages(k, nil, 1)
	t["messages"] = messages
	t["first_staff_reply_seconds"] = reply(messages)
	if j.on("history") {
		j.stage = "history case=" + k
		t["history"] = j.history(k)
	}
	if j.on("includeClients") {
		j.stage = "profile case=" + k
		t["client"] = nil
		if uid := str(t["user_id"]); uid != "" && uid != "0" {
			t["client"] = j.profile(uid)
		}
	}
}

func (j *job) profile(uid string) object {
	if cached, ok := j.profiles[uid]; ok {
		j.stats.profileHits++
		return cached
	}
	var profile struct{ User object }
	b := j.json("users/" + uid + ".json")
	check(decoder(bytes.NewReader(b)).Decode(&profile))
	userID := optionalFieldID(profile.User, "user_id")
	require(str(userID) == uid, "unexpected profile")
	safe := object{"user_id": userID}
	for _, key := range []string{"user_full_name", "type"} {
		if v, present := profile.User[key]; present {
			_, isText := v.(string)
			require(v == nil || isText, "invalid "+key+" in user profile")
			safe[key] = v
		}
	}
	if _, present := profile.User["language_id"]; present {
		safe["language_id"] = optionalFieldID(profile.User, "language_id")
	}
	if j.profiles == nil {
		j.profiles = make(map[string]object)
	}
	j.profiles[uid] = safe
	return safe
}
