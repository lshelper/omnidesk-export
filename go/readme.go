package main

import (
	_ "embed"
	"fmt"
	"strings"
)

//go:embed fields.md
var fieldsDoc string

func (j *job) readme(stats map[string]int) string {
	var b strings.Builder
	b.WriteString("# Обращения Omnidesk\n\n")
	b.WriteString("Источник данных — [Омнидеск (omnidesk.ru)](https://omnidesk.ru/), сервис поддержки и общения с клиентами. [Документация API](https://omnidesk.ru/api/introduction/intro).\n\n")
	fmt.Fprintf(&b, "Схема 1.7. Период создания с %s по %s включительно (UTC). Переписка может выходить за границы периода. Ограничьте доступ к файлам.\n\n", j.From, j.To)
	fmt.Fprintf(&b, "Обращений — %d. Сообщений — %d. Заметок — %d. Файлов — %d. Пропущено вложений — %d.\n\n", stats["tickets"], stats["messages"], stats["notes"], stats["attachments"], stats["attachments_skipped"])
	fmt.Fprintf(&b, "Фильтры и настройки. include_active_chats включает активные чаты, include_merged_cases — объединённые обращения.\n\n    %s\n\n## Файлы и связи\n\n", encode(j.filters()))
	if j.Format == "csv" {
		b.WriteString("- tickets.csv и messages.csv связаны по case_id. UTF-8, разделитель — запятая, массивы и объекты в JSON. Потенциальные формулы защищены апострофом.\n")
	} else {
		b.WriteString("- tickets.jsonl содержит по одному обращению на строку. Сообщения находятся в массиве messages.\n")
	}
	if j.on("dictionaries") {
		b.WriteString("- dictionaries.json сопоставляет ID и коды с именами. Неизвестные значения перечислены в unresolved манифеста.\n")
	}
	if j.on("resolveNames") {
		b.WriteString("- Поля *_name содержат расшифровки. label_names соответствует порядку labels.\n")
	}
	if j.on("attachments") {
		fmt.Fprintf(&b, "- Встроенные картинки (inline=true) — %d. Они входят в общее число файлов. В HTML ссылки не переписаны.\n", stats["inline_images"])
		fmt.Fprintf(&b, "- HTML писем с изменённым размером — %d. При size_mismatch=true файл сохранён как .html.blocked, file_size содержит размер API, actual_size — размер в TAR. При error=size_mismatch файл пропущен.\n", stats["attachments_size_mismatch_saved"])
		b.WriteString("- attachments.tar содержит файлы по путям attachments[].path. file_id, file_name, mime_type и file_size описывают оригинал. При пропуске path пуст, причина указана в error и событии ATTACHMENT_SKIPPED. Не запускайте файлы и не снимайте .blocked.\n")
	}
	b.WriteString("- export.snapshot.log содержит события UTC до начала упаковки, включая WARN и ERROR предыдущих запусков.\n- manifest.json содержит фильтры, статистику и SHA-256 каждого файла кроме самого манифеста. Сверьте хеши после извлечения.\n\n")
	if j.Custom != "" || j.on("history") {
		b.WriteString("В пользовательских полях и истории целые числа за пределами знакового 64-битного диапазона записаны десятичными строками без округления.\n\n")
	}
	b.WriteString(fieldsDoc)
	if j.on("history") {
		b.WriteString("| history | История действий, время, инициатор и разрешённые значения. |\n")
	}
	if j.on("includeClients") {
		b.WriteString("| client | ID клиента, имя, тип и язык. |\n")
	}
	if j.on("includeSource") {
		b.WriteString("| channel_source | Источник канала, возможны контактные данные. |\n")
	}
	if j.Custom != "" {
		fmt.Fprintf(&b, "| custom_fields | Выбранные поля %s. |\n", j.Custom)
	}
	b.WriteString("\n## Сообщения\n\nПара case_id и message_id определяет сообщение. created_at — время создания, sent_at — время отправки по данным Омнидеска (пусто, если не указано), content — текст, note — внутренняя заметка (1). author — user, staff, automation или unknown. user_id и staff_id относятся к автору. Оценка сообщения хранится отдельно от оценки обращения. Поля rating (low, middle, high), rating_comment и rated_staff_id относятся к конкретному сообщению. В режиме metadataOnly комментарии скрыты на обоих уровнях.\n")
	if j.on("includeHtml") {
		b.WriteString("content_html — исходная разметка, не открывайте её как страницу.\n")
	}
	if j.on("metadataOnly") {
		b.WriteString("Тема, текст и комментарий к оценке скрыты.\n")
	}
	return b.String()
}
