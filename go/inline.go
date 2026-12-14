package main

import (
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"golang.org/x/net/html"
)

const inlineLimit = 16 << 20
const mailAllowance = 1 << 20

var inlinePath = regexp.MustCompile("(?i)^/attachment/download/[0-9a-f]{32}/([1-9][0-9]{0,18})/([^/]+[.](?:png|jpe?g|gif|webp))$")

// Treat message HTML as untrusted. Only request Omni attachment paths on the account.
func (j *job) withInline(items []attachment, source string) []attachment {
	seen := map[int]bool{}
	for _, a := range items {
		seen[a.id] = true
	}
	tokens := html.NewTokenizer(strings.NewReader(source))
	for {
		tt := tokens.Next()
		if tt == html.ErrorToken {
			return items
		}
		if tt != html.StartTagToken && tt != html.SelfClosingTagToken {
			continue
		}
		tag := tokens.Token()
		if tag.Data != "img" {
			continue
		}
		for _, attr := range tag.Attr {
			if attr.Key != "src" {
				continue
			}
			a, ok := j.inlineImage(attr.Val)
			if ok && !seen[a.id] {
				seen[a.id] = true
				items = append(items, a)
			}
			break
		}
	}
}

func (j *job) inlineImage(src string) (attachment, bool) {
	u, err := url.Parse(src)
	if err != nil || u.User != nil || u.RawQuery != "" || u.ForceQuery || u.Fragment != "" || strings.ContainsAny(src, "#?") {
		return attachment{}, false
	}
	if !strings.HasPrefix(src, "/attachment/download/") {
		alias := j.attachmentAliases[strings.TrimSuffix(strings.ToLower(u.Host), ":443")]
		if u.Scheme != "https" || !(sameAccountOrigin(u.Host, j.Host) || alias) {
			return attachment{}, false
		}
	}
	parts := inlinePath.FindStringSubmatch(u.Path)
	if parts == nil || strings.Contains(u.Path, "\\") ||
		match("[[:cntrl:]]|%[0-9a-fA-F]{2}", u.Path) || !utf8.ValidString(u.Path) {
		return attachment{}, false
	}
	id, err := strconv.Atoi(parts[1])
	if err != nil {
		return attachment{}, false
	}
	target := url.URL{Scheme: "https", Host: j.Host, Path: u.Path}
	return attachment{id: id, name: parts[2], target: target.String(), inline: true}, true
}
