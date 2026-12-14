package main

import (
	"regexp"
	"strings"
)

type dictionaries map[string]object

var fields = map[string]string{
	"group_id":       "groups",
	"staff_id":       "staff",
	"rated_staff_id": "staff",
	"language_id":    "languages",
	"status":         "statuses",
	"priority":       "priorities",
	"rating":         "ratings",
	"channel":        "channels",
}
var title = map[string]string{"groups": "group_title", "staff": "staff_full_name", "labels": "label_title", "languages": "title", "channels": "title"}
var local = map[string]map[string]string{
	"statuses":   {"open": "Открыт", "waiting": "В ожидании", "closed": "Закрыт"},
	"priorities": {"low": "Низкий", "normal": "Обычный", "high": "Высокий", "critical": "Критический"},
	"ratings":    {"low": "Плохо", "middle": "Нормально", "high": "Хорошо"},
	"channels": {
		"email":           "Email",
		"web":             "Веб-форма",
		"call":            "Звонок",
		"chat":            "Чат",
		"facebook":        "Facebook",
		"fb_chat":         "Facebook Messenger",
		"vkontakte":       "ВКонтакте",
		"vk_chat":         "ВКонтакте (чат)",
		"max":             "MAX",
		"instagram_posts": "Instagram (публикации)",
		"instagram_chat":  "Instagram (чат)",
		"ok_chat":         "Одноклассники (чат)",
		"telegram":        "Telegram",
		"slack":           "Slack",
		"mattermost":      "Mattermost",
		"viber":           "Viber",
		"line":            "LINE",
		"wa_chat":         "WhatsApp",
		"youscan":         "YouScan",
		"avito":           "Авито",
		"idea":            "Идеи",
	},
}

func newDict() dictionaries {
	d := dictionaries{}
	for _, s := range strings.Fields("groups labels staff languages channels statuses priorities ratings") {
		d[s] = object{}
	}
	return d
}

func (d dictionaries) add(section string, v any) {
	key := str(v)
	if key == "" || key == "0" {
		return
	}
	value := opt(local[section][key])
	if title[section] != "" {
		value = object{"name": value}
	}
	d[section][key] = value
}

func (d dictionaries) collect(t object) {
	for field, section := range fields {
		d.add(section, t[field])
	}
	for _, label := range list(t["labels"]) {
		d.add("labels", label)
	}
	for _, m := range list(t["messages"]) {
		message := obj(m)
		d.add("staff", message["staff_id"])
		d.add("staff", message["rated_staff_id"])
		d.add("ratings", message["rating"])
	}
}

func (d dictionaries) name(section string, k any) any {
	entry := d[section][str(k)]
	if m, ok := entry.(object); ok {
		return m["name"]
	}
	return entry
}

func (d dictionaries) resolve(t object) {
	for k, s := range fields {
		t[strings.TrimSuffix(k, "_id")+"_name"] = d.name(s, t[k])
	}
	labels := []any{}
	for _, v := range list(t["labels"]) {
		labels = append(labels, d.name("labels", v))
	}
	t["label_names"] = labels
}

var contact = regexp.MustCompile(`@|(?:\p{Nd}[\s\p{Z}\p{Pd}\p{Cf}.()+]*){7,}`)

func (j *job) lookup(d dictionaries, section, key, path string) {
	pending := map[string]bool{}
	for k := range d[section] {
		if d.name(section, k) == nil && (section != "channels" || match("^cch[0-9]+$", k)) {
			pending[k] = true
		}
	}
	if len(pending) == 0 {
		return
	}
	defer func() {
		if v := recover(); v != nil {
			if f, ok := v.(failure); ok && (f.status == 403 || f.status == 404) {
				j.event("WARN", "DICTIONARY_UNAVAILABLE", " section=", section, " status=", f.status)
				return
			}
			panic(v)
		}
	}()
	seen := map[int]bool{}
	for p := 1; len(pending) > 0; p++ {
		data := j.page(path+".json", key, p, nil)
		before := len(seen)
		for _, entry := range data.rows {
			field := key + "_id"
			if key == "custom_channel" {
				field = "channel_id"
			}
			n := id(entry[field])
			seen[n] = true
			k := str(n)
			if section == "channels" {
				k = str(entry["channel_api_key"])
			}
			if !pending[k] {
				continue
			}
			name, _ := entry[title[section]].(string)
			name = strings.TrimSpace(name)
			if name != "" && (section != "staff" || !contact.MatchString(name)) {
				d[section][k] = object{"name": name}
			}
			delete(pending, k)
		}
		if len(seen) == before || len(seen) >= data.total || section == "channels" || section == "languages" {
			break
		}
	}
}

func (j *job) loadDict(d dictionaries) {
	for _, source := range [][3]string{
		{"groups", "group", "groups"},
		{"labels", "label", "labels"},
		{"staff", "staff", "staff"},
		{"languages", "language", "languages"},
		{"channels", "custom_channel", "custom_channels"},
	} {
		j.lookup(d, source[0], source[1], source[2])
	}
}

func (j *job) unresolved(d dictionaries) map[string][]any {
	missing := map[string][]any{}
	for s, entries := range d {
		for k := range entries {
			if d.name(s, k) == nil {
				var value any = k
				if match("^[1-9][0-9]*$", k) {
					value = num(k)
				}
				missing[s] = append(missing[s], value)
			}
		}
		if len(missing[s]) > 0 {
			j.event("WARN", "UNRESOLVED", " section=", s, " count=", len(missing[s]))
		}
	}
	return missing
}
