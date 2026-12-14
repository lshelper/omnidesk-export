"""Run both real CLIs against a loopback-only synthetic TLS API."""
import base64
import csv
import fcntl
import hashlib
import io
import json
import os
from pathlib import Path
import ssl
import subprocess
import tarfile
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit, parse_qs
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
DATE = "Wed, 01 Jan 2025 00:00:00 +0000"
SENT = DATE.replace("00:00:00", "00:32:00")
AUTH = "Basic " + base64.b64encode(b"agent@example.invalid:test-only").decode()
NESTED = {"empty": {}, "map": {"0": "A", "1": "B"}, "items": [[], {}, {"ids": [2, 1]}]}
NESTED["limits"] = [-(2**63), 2**63 - 1, 0, 1.25, {"ids": [2**64 - 1, -(2**63) - 1]}]
EXPECTED = {**NESTED, "limits": [-(2**63), 2**63 - 1, 0, 1.25,
                                  {"ids": ["18446744073709551615", "-9223372036854775809"]}]}
CASE = dict(case_id=10, case_number="010", created_at=DATE, group_id=4, status="closed",
            labels=[3], channel="email", priority="normal", subject="=Subject", staff_id=7,
            user_id=6, language_id=1, rating="high", rated_staff_id=7, rating_comment="Спасибо",
            first_response_speed=2, custom_fields={"cf_1": NESTED, "cf_2": "omit-me"},
            channel_source="test", deleted=False, spam=0)
INLINE = "/attachment/download/" + "a" * 32 + "/5/image.png"
PNG = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=")
MAIL = "<div>Вижу ошибку «Файл недоступен». Как открыть?</div>".encode()
PERCENT_IMAGE = INLINE.replace("/5/image.png", "/11/100%25.png")
MAIL_CASES = {
    4: (MAIL, 8, True),
    6: (MAIL, 8, False),
    12: (b"<strong>Message</strong>", 8, True),
    13: (b"<html><body>File not available</body></html>", 8, True),
    14: ("<html>Файл недоступен</html>".encode(), None, True),
    15: (MAIL, None, False),
    16: (MAIL, None, True),
    17: (b"<html><title>File unavailable</title></html>", None, False),
}
DATA = {1: b"hello world", 2: b"MZtest", 3: b"wrong-size"}
REQUESTS = []
ERRORS = []


def page(kind, *rows):
    return {"total_count": len(rows), **{str(i): {kind: v} for i, v in enumerate(rows)}}


class API(BaseHTTPRequestHandler):
    auth = AUTH
    fail_once = False
    case_total = None
    profile_override = {}
    case_override = {}
    message_override = {}
    mail_test = False
    attachment_override = {}
    invalid_text = None
    message_case = 11
    block_zip = None
    expanded = False
    interrupted_paths = set()
    quota_test = False
    missing_limit = False
    body_gate = None
    retry_at = None
    resume_at = None
    timeout_once = False
    estimate = False
    history_attempt = 0

    def log_message(self, *_):
        pass

    def do_GET(self):
        path = urlsplit(self.path).path
        q = parse_qs(urlsplit(self.path).query)
        REQUESTS.append(path)
        if API.resume_at is not None:
            if time.monotonic() < API.resume_at:
                ERRORS.append("ignored attachment quota")
            API.resume_at = None
        if path == "/api/staff.json" and API.block_zip is not None:
            job, = API.block_zip.glob("????????????????")
            (job / "export.zip.tmp").mkdir()
            API.block_zip = None
        if self.headers.get("Authorization") != (API.auth if self.server is server else None):
            ERRORS.append(path)
            self.send_error(401)
            return
        if path == "/api/cases/11/messages.json" and API.fail_once:
            API.fail_once = False
            self.send_error(401)
            return
        if path == "/api/cases/10/messages.json" and API.retry_at is not None:
            if API.retry_at == 0:
                API.retry_at = time.monotonic() + 3
                self.send_response(503)
                self.send_header("retry_after", "3")
                self.end_headers()
                return
            if time.monotonic() < API.retry_at - 0.05:
                ERRORS.append("early retry after 503")
            API.retry_at = None
        if path == "/api/cases/11/messages.json" and API.timeout_once:
            API.timeout_once = False
            self.send_error(408)
            return
        mail = next((v for k, v in MAIL_CASES.items() if path == f"/attachment/{k}/mail"), None)
        if path == INLINE.replace("/5/", "/8/"):
            self.send_error(404)
            return
        if path == INLINE.replace("/5/", "/9/"):
            self.send_error(410)
            return
        if path == "/attachment/21/a%09b.png":
            assert self.path.endswith("a%09b.png?sig=a%2Bb")
            data = PNG
        elif path == INLINE.replace("/5/", "/10/"):
            data = MAIL
        elif path in (INLINE, PERCENT_IMAGE):
            data = PNG
        elif mail:
            data = mail[0]
        elif path.startswith(("/files/", "/attachment/")):
            assert self.path.endswith("a%20b%231?sig=private")
            data = DATA[int(path.split("/")[2])]
        else:
            assert path.startswith("/api/")
            if path == "/api/cases.json":
                for key in ("show_active_chats", "show_merged_cases"):
                    assert q.get(key) == (["true"] if API.expanded else None)
                assert q["show_first_response_time"] == ["true"]
                assert q["status"] == ["closed"] and q["labels[]"] == ["3"]
            items = [
                dict(file_id=i, file_name=name, file_size=len(DATA[i]) if i != 3 else 2,
                     mime_type="text/plain", url=f"https://{'faq.invalid' if i == 1 else FILE_HOST}/{'attachment' if i == 1 else 'files'}/{i}/a b#1?sig=private")
                for i, name in enumerate(["note.txt", "run.exe", "wrong.txt"], 1)]
            items[0].update(API.attachment_override)
            if API.mail_test:
                for file_id, (payload, size, _) in MAIL_CASES.items():
                    items.append(dict(file_id=file_id, file_name="email_html_version.html", mime_type="text/html",
                                      file_size=len(payload) if size is None else size,
                                      url=f"https://faq.invalid/attachment/{file_id}/mail"))
                items[-1].update(file_name="scan.pdf", mime_type="application/pdf")
                for file_id, url in [
                    (18, "https://untrusted.invalid/attachment/1?sig=private-value"),
                    (19, "https://faq.invalid/attachment/a\tb/file.png"),
                    (20, "https://faq.invalid/attachment/a.png?sig=private-value\t"),
                    (21, "https://faq.invalid/attachment/21/a\tb.png?sig=a%2Bb"),
                    (22, None),
                ]:
                    items.append(dict(file_id=file_id, file_name="a\tb.png", file_size=len(PNG),
                                      mime_type="image/png", url=url))
            user = dict(case_id="10", message_id=1, note=False, user_id=6, created_at=DATE, attachments=items,
                        content_html="<p>Hi &amp; welcome</p><script>hidden</script><div>Line 2</div>"
                                     "<blockquote>First</blockquote><blockquote>Second</blockquote>"
                                     "<pre>3</pre><pre>4</pre><pre>\n  a\n\n    <code>b &amp; c</code><br>  d</pre>"
                                     '<p><img alt="Payment &amp; status" src="cid:test"><img alt=" "></p>'
                                     "<section>End</section>")
            if API.mail_test:
                user["content_html"] += (
                    f'<img src="https://faq.invalid{INLINE}"><img src="{INLINE}">'
                    f'<img src="{INLINE.replace("/5/", "/1/")}">'
                    f'<img src="https://{FILE_HOST}{INLINE.replace("/5/", "/7/")}">'
                    f'<img src="{INLINE.replace("/5/", "/8/")}">'
                    f'<img src="{INLINE.replace("/5/", "/9/")}">'
                    f'<img src="{INLINE.replace("/5/", "/10/")}">'
                    f'<img src="{PERCENT_IMAGE}">'
                    f'<img src="{PERCENT_IMAGE.replace("/11/100%25", "/18/100%252F")}">'
                    '<img src="/api/users/6.json">'
                )
            staff = dict(message_id=2, note=False, staff_id=8, content="Reply", sent_at=SENT,
                         rating="middle", rating_comment="Message feedback", rated_staff_id=9,
                         created_at=DATE.replace("00:00:00", "00:02:00"))
            staff.update(API.message_override)
            note = dict(message_id=3, note=True, staff_id=8, content="internal")
            if API.estimate:
                note["attachments"] = [dict(items[0], file_size="1073741824")]
            event = dict(event="status", value="closed", old_value="open", done_by="staff_7", created_at=DATE)
            routes = {
                "cases.json": page("case", dict(CASE, **API.case_override), dict(CASE, case_id=11, case_number="011")),
                "groups.json": page("group", dict(group_id=4, group_title="Support")),
                "staff.json": page("staff", dict(staff_id=7, staff_full_name="Agent"),
                                   dict(staff_id=9, staff_full_name="Reviewer"),
                                   dict(staff_id=8, staff_full_name="omit-me@example.invalid")),
                "labels.json": page("label", dict(label_id=3, label_title="Label")),
                "languages.json": page("language", dict(language_id=1, title="English")),
                "cases/10/messages.json": page("message", user, staff, note),
                "cases/11/messages.json": page("message", dict(message_id=4, case_id=API.message_case, note=0, sent_via_rule=True)),
                "cases/10/changelog.json": {"total_count": 1, "changelog": [event]},
                "cases/11/changelog.json": {"total_count": 0, "changelog": []},
                "users/6.json": {"user": dict(user_id=6, user_email="omit-me", user_full_name="User")},
            }
            if path == "/api/cases/10/changelog.json":
                event["value"] = {"x": NESTED, "list": [3, 4]}
                if q["page"] == ["2"]:
                    API.history_attempt += 1
                    if API.history_attempt == 1:
                        # Same event, reordered keys and decimal strings for large IDs.
                        event["value"] = {"list": [3, 4], "x": EXPECTED}
                    else:
                        event["value"] = "closed"
                routes["cases/10/changelog.json"] = {"total_count": 2, "changelog": [event]}
            routes["users/6.json"]["user"].update(type="email", language_id="1")
            routes["users/6.json"]["user"].update(API.profile_override)
            if API.case_total is not None:
                routes["cases.json"]["total_count"] = API.case_total
            data = json.dumps(routes[path[5:]]).encode()
            if path == "/api/cases/11/messages.json" and API.invalid_text:
                data = data.replace(b'"message_id": 4', b'"message_id": 4, "content": "Re' + API.invalid_text + b'ply"')
        self.send_response(200)
        if path in (INLINE, PERCENT_IMAGE):
            self.send_header("Content-Type", "image/png")
        if mail:
            self.send_header("Content-Type", "text/html;charset=UTF-8")
            if mail[2]:
                self.send_header("Content-Disposition", "attachment; filename=email_html_version.html")
        gate = API.body_gate if path.startswith("/attachment/1/") else None
        if gate or API.missing_limit:
            self.send_header("Content-Length", str(len(data)))
            self.send_header("api_calls_left", "0")
            self.send_header("retry_after", "120")
            self.end_headers()
            if gate:
                self.wfile.write(data[:2])
                gate.wait(10)
                self.close_connection = True
            else:
                self.wfile.write(data)
            return
        if path in API.interrupted_paths:
            API.interrupted_paths.remove(path)
            API.resume_at = time.monotonic() + 2.95
            self.send_header("Content-Length", str(len(data)))
            self.send_header("api_calls_left", "0")
            if self.server is files:
                self.send_header("Retry-After", "3")
                self.send_header("rate_limit_per_minute", "1")
            else:
                self.send_header("retry_after", "2")
            self.end_headers()
            self.wfile.write(data[:2])
            self.close_connection = True
            return
        self.send_header("Content-Length", str(len(data)))
        if self.server is files:
            # These headers must not slow down or pause the Omni account.
            self.send_header("rate_limit_per_minute", "1")
            self.send_header("api_calls_left", "0")
        else:
            self.send_header("rate_limit_per_minute", "1500")
            if API.quota_test and path.startswith("/attachment/1/"):
                API.resume_at = time.monotonic() + 0.95
                self.send_header("api_calls_left", "0")
                self.send_header("retry_after", "1")
        self.end_headers()
        self.wfile.write(data)


def inspect(folder, fmt):
    with ZipFile(folder / "export.zip") as z:
        assert not z.testzip()
        m = json.loads(z.read("manifest.json"))
        assert set(z.namelist()) == set(m["files"]) | {"manifest.json"}
        assert m["filters"]["include_active_chats"] is API.expanded
        assert m["filters"]["include_merged_cases"] is API.expanded
        assert m["schema_version"] == "1.7"
        assert b"sent_at" in z.read("readme.md") and b"1.7" in z.read("readme.md")
        for name in m["files"]:
            data = z.read(name)
            assert hashlib.sha256(data).hexdigest() == m["sha256"][name]
            assert all(x not in data for x in (b"sig=private", b"omit-me", b"test-only"))
        assert b"PACKAGE_START" in z.read("export.snapshot.log")
        if fmt == "jsonl":
            assert b"RESUME" in z.read("export.snapshot.log")
        assert f"PACKAGE_READY files={len(z.namelist())} " in (folder / "export.log").read_text()
        assert "2025-01-01" in z.read("readme.md").decode()
        if fmt == "metadata":
            assert "dictionaries.json" not in z.namelist()
            assert b"Message feedback" not in z.read("tickets.jsonl")
            assert b"Subject" not in z.read("tickets.jsonl")
            rows = [json.loads(v) for v in z.read("tickets.jsonl").splitlines()]
            assert rows[0]["messages"][1]["sent_at"] == SENT
            assert rows[0]["first_staff_reply_seconds"] == 1920
            message = rows[0]["messages"][1]
            assert message["rating_comment"] is None and message["rating"] == "middle" and message["rated_staff_id"] == 9
            return rows
        dictionaries = json.loads(z.read("dictionaries.json"))
        assert dictionaries["staff"]["9"]["name"] == "Reviewer" and dictionaries["ratings"]["middle"]
        assert API.history_attempt == 2 and b"HISTORY_RETRY" in z.read("export.snapshot.log")
        assert m["statistics"]["attachments_skipped"] == 1
        with tarfile.open(fileobj=io.BytesIO(z.read("attachments.tar"))) as tar:
            assert tar.getnames() == ["10/1/1.txt", "10/1/2.exe.blocked"]
            assert tar.extractfile("10/1/1.txt").read() == DATA[1]
        if fmt == "jsonl":
            rows = [json.loads(v) for v in z.read("tickets.jsonl").splitlines()]
            assert rows[0]["first_staff_reply_seconds"] == 1920
            assert rows[0]["messages"][0]["sent_at"] is None
            assert rows[0]["messages"][1]["sent_at"] == SENT
            assert rows[0]["messages"][0]["content"] == (
                "Hi & welcome\nLine 2\nFirst\nSecond\n3\n4\n  a\n\n    b & c\n  d\nPayment & status\nEnd"
            )
        else:
            rows = []
            for name in ("tickets.csv", "messages.csv"):
                reader = csv.DictReader(io.StringIO(z.read(name).decode()))
                rows.append(reader.fieldnames)
                for row in reader:
                    for key in ("attachments", "history", "client", "custom_fields", "labels", "label_names"):
                        if row.get(key):
                            row[key] = json.loads(row[key])
                    rows.append(row)
            assert rows[1]["first_staff_reply_seconds"] == "1920"
            assert rows[4]["sent_at"] == "" and rows[5]["sent_at"] == SENT
            assert rows[1]["subject"] == "'=Subject"
        message = rows[0]["messages"][1] if fmt == "jsonl" else rows[5]
        assert message["rating_comment"] == "Message feedback"
        assert message["rating"] == "middle" and str(message["rated_staff_id"]) == "9"
        for ticket in (rows[:2] if fmt == "jsonl" else rows[1:3]):
            assert ticket["client"] == {"user_id": 6, "user_full_name": "User", "type": "email", "language_id": 1}
            assert ticket["custom_fields"] == {"cf_1": EXPECTED}, ticket["custom_fields"]
            if str(ticket["case_id"]) == "10":
                assert ticket["history"][0]["value"]["x"] == EXPECTED
            else:
                assert ticket["history"] == []
        for key in ("sha256", "exported_at"):
            del m[key]
        return m, rows, json.loads(z.read("dictionaries.json"))


def check_quota_persistence(args, env, root):
    rate = ".account-" + hashlib.sha256(HOST.encode()).hexdigest() + ".rate"
    output = root / "missing-limit"
    output.mkdir(mode=0o700)
    API.missing_limit = True
    start = time.time()
    try:
        failed = subprocess.run(args, env=dict(env, OMNIDESK_OUTPUT=str(output)), capture_output=True, timeout=10)
        assert failed.returncode and b"rate_limit_per_minute" in failed.stderr, failed
        assert float((output / rate).read_text()) >= start + 121
    finally:
        API.missing_limit = False

    output = root / "paused"
    output.mkdir(mode=0o700)
    API.body_gate = threading.Event()
    start = time.time()
    with subprocess.Popen([*args, "--attachments=1", "--dictionaries=0"],
                          env=dict(env, OMNIDESK_OUTPUT=str(output)), stdout=subprocess.PIPE,
                          stderr=subprocess.PIPE) as proc:
        try:
            deadline = time.monotonic() + 6
            while time.monotonic() < deadline and proc.poll() is None:
                if (output / rate).exists() and float((output / rate).read_text()) >= start + 121:
                    break
                time.sleep(0.02)
            assert proc.poll() is None and REQUESTS[-1].startswith("/attachment/1/"), REQUESTS
            proc.terminate()
            proc.wait(timeout=3)
            assert float((output / rate).read_text()) >= start + 121
        finally:
            API.body_gate.set()
            API.body_gate = None
            if proc.poll() is None:
                proc.kill()
    REQUESTS.clear()


def check_invalid_fields(args, env, root):
    API.expanded = False
    API.estimate = False
    for target, field, value in [
        (API.case_override, "custom_fields", [{"cf_1": "private-value"}]),
        (API.case_override, "channel_source", {"address": "private-value"}),
        (API.case_override, "subject", ["private-value"]),
        (API.case_override, "group_id", {"extra": "private-value"}),
        (API.profile_override, "user_full_name", {"email": "private-value"}),
        (API.profile_override, "type", ["private-value"]),
        (API.profile_override, "language_id", {"extra": "private-value"}),
        (API.message_override, "sent_via_rule", 2),
        (API.message_override, "rating_comment", {"extra": "private-value"}),
        (API.case_override, "first_response_speed", "1e2"),
        (API.message_override, "content", {"body": "private-value"}),
        (API.message_override, "content_html", ["private-value"]),
        (API.message_override, "created_at", "private-value"),
        (API.message_override, "sent_at", "private-value"),
        (API.attachment_override, "file_id", "2"),
        (API.attachment_override, "file_name", ["private-value"]),
        (API.attachment_override, "mime_type", {"extra": "private-value"}),
    ]:
        output = root / field
        output.mkdir(mode=0o700)
        options = [*args, "--customFields=cf_1", "--includeSource=1", "--dictionaries=0"]
        attachment = target is API.attachment_override
        expected = b"attachment" if attachment else field.encode()
        if attachment or field in ("created_at", "sent_at"):
            options.append("--attachments=1")
        if target is API.profile_override:
            options.append("--includeClients=1")
        if field == "group_id":
            options = [*args, "--metadataOnly=1", "--dictionaries=0"]
        target[field] = value
        try:
            if target is not API.profile_override:
                preview = subprocess.run([*options, "--estimate=1"], env=dict(env, OMNIDESK_OUTPUT=str(output)),
                                         capture_output=True, timeout=10)
                assert preview.returncode and expected in preview.stderr, preview
                assert not any(path.startswith(("/files/", "/attachment/")) for path in REQUESTS)
                assert b"private-value" not in preview.stderr and not list(output.glob("????????????????"))
                REQUESTS.clear()
            failed = subprocess.run(options,
                                    env=dict(env, OMNIDESK_OUTPUT=str(output)), capture_output=True, timeout=10)
        finally:
            target.clear()
        assert failed.returncode and expected in failed.stderr, failed
        if attachment:
            assert not any(path.startswith(("/files/", "/attachment/")) for path in REQUESTS)
        job, = output.glob("????????????????")
        assert not (job / "export.zip").exists() and not (job / "manifest.json").exists()
        log = (job / "export.log").read_bytes()
        assert b"private-value" not in failed.stderr + log
        if field in ("created_at", "sent_at"):
            assert any(path.startswith(("/files/", "/attachment/")) for path in REQUESTS)
            error, = [line for line in log.splitlines() if b"EXPORT_FAILED" in line]
            assert b"stage=messages" in error and b"file=" not in error, error
            for data in (failed.stderr, error):
                assert b"case=10" in data and b"message=2" in data and field.encode() in data, data
        REQUESTS.clear()


def run(cmd, root, fmt):
    API.auth = AUTH
    API.history_attempt = 0
    API.expanded = False
    REQUESTS.clear()
    root.mkdir(mode=0o700)
    env = dict(os.environ, OMNIDESK_OUTPUT=str(root), OMNIDESK_HOST=HOST, OMNIDESK_API_KEY="test-only",
               OMNIDESK_EMAIL="agent@example.invalid", OMNIDESK_ATTACHMENT_HOSTS=FILE_HOST,
               OMNIDESK_ATTACHMENT_HOST_MAP=f"faq.invalid={HOST}", SSL_CERT_FILE=str(CERT),
               NO_PROXY="127.0.0.1", no_proxy="127.0.0.1")
    args = [*cmd, "--from=2025-01-01", "--to=2025-01-01", "--status=closed", "--labels=3",
            "--rpm=100%", "--minFreeGb=1"]
    if fmt == "estimate":
        base = [a for a in args if not str(a).startswith("--minFreeGb=")]
        for flag in ("--logInterval=010", "--logInterval=0x10", "--minFreeGb=05", "--minFreeGb=0x1"):
            invalid = subprocess.run([*base, flag, "--estimate=1"], env=env, capture_output=True, timeout=10)
            assert invalid.returncode and not REQUESTS, invalid
        for value in ("030%", "010", "0%", "101%", "0", "1501"):
            invalid_rate = ["--rpm=" + value if arg == "--rpm=100%" else arg for arg in args]
            invalid = subprocess.run([*invalid_rate, "--estimate=1"], env=env, capture_output=True, timeout=10)
            assert invalid.returncode and not REQUESTS, invalid
        for total in (0, 1):
            API.case_total = total
            try:
                invalid = subprocess.run([*args, "--estimate=1"], env=env, capture_output=True, timeout=10)
                assert invalid.returncode and b"sample size" in invalid.stderr, invalid
                assert REQUESTS == ["/api/cases.json"]
                REQUESTS.clear()
            finally:
                API.case_total = None
        check_quota_persistence(args, env, root)
        check_invalid_fields(args, env, root)
    API.expanded = fmt in ("estimate", "jsonl")
    if API.expanded:
        args += ["--includeActiveChats=1", "--includeMergedCases=1"]
    API.interrupted_paths = set()
    if fmt == "csv":
        API.interrupted_paths = {"/attachment/1/a%20b%231", "/files/2/a%20b%231"}
    API.quota_test = fmt == "csv"
    API.estimate = fmt == "estimate"
    API.retry_at = 0 if fmt == "metadata" else None
    API.timeout_once = fmt == "metadata"
    if fmt == "metadata":
        args += ["--metadataOnly=1", "--dictionaries=0"]
    elif fmt != "estimate":
        args += ["--format=" + fmt, "--attachments=1", "--notes=1", "--history=1", "--includeSource=1",
                 "--includeHtml=1", "--includeClients=1", "--customFields=cf_1", "--resolveNames=1"]
    else:
        args += ["--estimate=1", "--includeClients=1", "--dictionaries=0"]
    if fmt == "jsonl":
        invalid_map = dict(env, OMNIDESK_ATTACHMENT_HOST_MAP="faq.invalid=other.invalid")
        invalid = subprocess.run(args, env=invalid_map, capture_output=True, timeout=10)
        assert invalid.returncode and b"OMNIDESK_ATTACHMENT_HOST_MAP" in invalid.stderr
        lock = root / (".account-" + hashlib.sha256(HOST.encode()).hexdigest() + ".lock")
        REQUESTS.clear()
        with lock.open("a") as handle:
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            busy = subprocess.run(args, env=env, capture_output=True, timeout=30)
            assert busy.returncode and b"already running" in busy.stderr.lower(), busy
            assert b"Directory:" not in busy.stdout and not list(root.glob("????????????????")), busy
            assert not REQUESTS
        default_lock = root / (".account-" + hashlib.sha256(b"example.invalid").hexdigest() + ".lock")
        with default_lock.open("a") as handle:
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            for alias in ("EXAMPLE.invalid:443", "example.invalid.:0443"):
                busy = subprocess.run(args,
                                      env=dict(env, OMNIDESK_HOST=alias, OMNIDESK_ATTACHMENT_HOST_MAP=""), capture_output=True, timeout=30)
                assert busy.returncode and b"already running" in busy.stderr.lower(), busy
                assert not list(root.glob("????????????????")) and not REQUESTS

        oversized = ["--minFreeGb=1000000" if arg == "--minFreeGb=1" else arg for arg in args]
        low_disk = subprocess.run(oversized, env=env, capture_output=True, timeout=10)
        assert low_disk.returncode and b"disk space" in low_disk.stderr.lower(), low_disk
        assert b"Directory:" not in low_disk.stdout and not list(root.glob("????????????????"))
        assert not REQUESTS

        empty = root / "1234567890abcdef"
        empty.mkdir(mode=0o700)
        unknown = subprocess.run([*args, "--resume=" + empty.name], env=env, capture_output=True, timeout=30)
        assert unknown.returncode and b"unknown export id" in unknown.stderr.lower(), unknown
        assert b"Directory:" not in unknown.stdout and not list(empty.iterdir()) and not REQUESTS
        empty.rmdir()

        API.fail_once = True
        result = subprocess.run(args, env=env, capture_output=True, timeout=30)
        assert result.returncode and not API.fail_once, result
        job, = root.glob("????????????????")
        assert f"Directory: {job}".encode() in result.stdout, result
        assert not (job / "export.zip").exists()
        args += ["--resume=" + job.name]
        REQUESTS.clear()
        state = (job / "state.json").read_bytes()
        assert b"agent@example.invalid" not in state and b"test-only" not in state

        def reject_resume(environment):
            failed = subprocess.run(args, env=environment, capture_output=True, timeout=30)
            assert failed.returncode and not REQUESTS, failed
            assert not (job / "export.zip").exists()
            assert (job / "state.json").read_bytes() == state

        journal = (job / "export.log").read_bytes()
        legacy = json.loads(state)
        if root.name.startswith("go-"):
            legacy["go_v4"] = legacy.pop("go_v5")
        else:
            legacy["indexVersion"] = 11
        (job / "state.json").write_text(json.dumps(legacy))
        old = subprocess.run(args, env=env, capture_output=True, timeout=30)
        assert old.returncode and b"incompatible" in old.stderr.lower() and not REQUESTS, old
        assert (job / "export.log").read_bytes() == journal
        (job / "state.json").write_bytes(state)
        reject_resume(dict(env, OMNIDESK_EMAIL="other@example.invalid"))
        changed_scope = ["--includeActiveChats=0" if arg == "--includeActiveChats=1" else arg for arg in args]
        failed = subprocess.run(changed_scope, env=env, capture_output=True, timeout=30)
        assert failed.returncode and not REQUESTS, failed
        changed = ["--labels=4" if arg == "--labels=3" else arg for arg in args]
        failed = subprocess.run(changed, env=env, capture_output=True, timeout=30)
        assert failed.returncode and not REQUESTS and b"Directory:" not in failed.stdout, failed
        assert (job / "export.log").read_bytes() == journal
        assert (job / "state.json").read_bytes() == state
        if root.name.startswith("go-"):
            assert json.loads(state)["days"][0]["tickets"] == 2
            day = job / "day-2025-01-01"
            original = day.read_bytes()
            previous_output = job / "tickets.jsonl"
            previous_output.write_bytes(b"partial output")
            day.unlink()
            reject_resume(env)
            # Even a replacement with a valid internal checksum must fail.
            day.write_bytes(hashlib.sha256(b"[]").hexdigest().encode() + b"\n[]")
            reject_resume(env)
            rows = json.loads(original.split(b"\n", 1)[1])
            rows[0]["subject"] = "changed"
            changed = json.dumps(rows).encode()
            day.write_bytes(hashlib.sha256(changed).hexdigest().encode() + b"\n" + changed)
            reject_resume(env)
            assert (job / "case-10").is_file()
            assert previous_output.read_bytes() == b"partial output"
            day.write_bytes(original)

            # Restoring only an old state file can leave newer ticket files behind.
            rolled_back = json.loads(state)
            rolled_back["days"] = []
            (job / "state.json").write_text(json.dumps(rolled_back))
            API.case_override["subject"] = "changed"
            try:
                stale = subprocess.run(args, env=env, capture_output=True, timeout=30)
            finally:
                API.case_override.clear()
            assert stale.returncode and b"does not match day index" in stale.stderr, stale
            assert REQUESTS == ["/api/cases.json"] and not (job / "export.zip").exists()
            assert previous_output.read_bytes() == b"partial output"
            REQUESTS.clear()
            (job / "state.json").write_bytes(state)
            day.write_bytes(original)

            # A previous TAR must survive a missing or corrupted checkpoint blob.
            previous_tar = job / "attachments.tar"
            with tarfile.open(previous_tar, "w") as tar:
                info = tarfile.TarInfo("10/1/1.txt")
                info.size = len(DATA[1])
                tar.addfile(info, io.BytesIO(DATA[1]))
            saved_tar = previous_tar.read_bytes()
            blob = job / ("blob-" + hashlib.sha256(b"10/1/1.txt").hexdigest())
            payload = blob.read_bytes()
            blob.unlink()
            reject_resume(env)
            assert previous_tar.read_bytes() == saved_tar
            blob.write_bytes(b"x" * len(payload))
            reject_resume(env)
            assert previous_tar.read_bytes() == saved_tar
            blob.write_bytes(payload)
        API.message_case = 999
        mismatch = subprocess.run(args, env=env, capture_output=True, timeout=30)
        API.message_case = 11
        assert mismatch.returncode and b"case_id mismatch" in mismatch.stderr, mismatch
        assert REQUESTS == ["/api/cases/11/messages.json"], REQUESTS
        assert not (job / "export.zip").exists() and (job / "state.json").read_bytes() == state
        REQUESTS.clear()
        for invalid_text in (b"\xff", br"\ud800", br"\udfff"):
            API.invalid_text = invalid_text
            damaged = subprocess.run(args, env=env, capture_output=True, timeout=30)
            API.invalid_text = None
            assert damaged.returncode and b"JSON" in damaged.stderr, damaged
            assert REQUESTS == ["/api/cases/11/messages.json"], REQUESTS
            assert not (job / "export.zip").exists() and not (job / "manifest.json").exists()
            assert (job / "state.json").read_bytes() == state
            REQUESTS.clear()
        env["OMNIDESK_API_KEY"] = "rotated-test-key"
        API.auth = "Basic " + base64.b64encode(b"agent@example.invalid:rotated-test-key").decode()
    result = subprocess.run(args, env=env, capture_output=True, timeout=30)
    assert result.returncode == 0 and not result.stderr, result
    assert not ERRORS, ERRORS
    if fmt == "estimate":
        # Two tickets share one client. Estimate one profile without fetching it.
        assert b"full export ~4 requests" in result.stdout and len(REQUESTS) == 3, result
        assert "/api/users/6.json" not in REQUESTS
        assert b"messages 3 " in result.stdout and b"Attachments " not in result.stdout, result
        for notes, count, size, gib in [(0, 3, 19, "0.000"), (1, 4, 1073741843, "1.000")]:
            REQUESTS.clear()
            preview = subprocess.run([*args, "--attachments=1", f"--notes={notes}"],
                                     env=env, capture_output=True, timeout=30)
            assert preview.returncode == 0 and not preview.stderr, preview
            expected = f"Attachments {count}, download requests {count}, size {size} bytes ({gib} GiB)"
            assert expected.encode() in preview.stdout, preview
            assert f"full export ~{4 + count} requests".encode() in preview.stdout, preview
            assert len(REQUESTS) == 3 and all(path.startswith("/api/") for path in REQUESTS), REQUESTS
        assert not list(root.glob("????????????????"))
        return
    if fmt == "jsonl":
        assert "/api/cases/10/messages.json" not in REQUESTS
    folder, = root.glob("????????????????")
    summary = [line for line in (folder / "export.snapshot.log").read_text().splitlines()
               if " INFO REQUESTS " in line][-1]
    stats = dict(pair.split("=") for pair in summary.split(" REQUESTS ")[1].split())
    categories = ("cases", "messages", "history", "profiles", "dictionaries", "attachments")
    assert sum(int(stats[k]) for k in categories) == int(stats["total"]) == len(REQUESTS), (stats, REQUESTS)
    assert not (folder / "active-case").exists()
    if fmt == "metadata":
        assert stats["retries"] == "2" and REQUESTS.count("/api/cases/11/messages.json") == 2, stats
        assert API.retry_at is None and REQUESTS.count("/api/cases/10/messages.json") == 2
    if fmt == "jsonl":
        assert stats["replayed_cases"] == "1" and stats["profile_hits"] == "0", stats
    if fmt == "csv":
        assert REQUESTS.count("/api/staff.json") == REQUESTS.count("/api/users/6.json") == 1, REQUESTS
        assert stats["profile_hits"] == "1" and stats["replayed_cases"] == "0", stats
        assert [int(stats[k]) for k in categories] == [1, 2, 4, 1, 4, 5], stats
        assert stats["retries"] == "2" and not API.interrupted_paths, stats
        archive = folder / "export.zip"
        manifest = folder / "manifest.json"
        journal = (folder / "export.log").read_bytes()
        saved = manifest.read_bytes()
        checksum = hashlib.sha256(archive.read_bytes()).digest()
        manifest.unlink()
        REQUESTS.clear()
        retry = subprocess.run([*args, "--resume=" + folder.name], env=env, capture_output=True, timeout=30)
        assert retry.returncode and not REQUESTS, retry
        assert archive.exists() and hashlib.sha256(archive.read_bytes()).digest() == checksum
        if root.name.startswith("go-"):
            assert json.loads((folder / "state.json").read_bytes())["complete"] is True
            moved = folder / "saved.zip"
            archive.rename(moved)
            retry = subprocess.run([*args, "--resume=" + folder.name], env=env, capture_output=True, timeout=30)
            assert retry.returncode and b"already complete" in retry.stderr and not REQUESTS, retry
            assert (folder / "tickets.csv").exists()
            moved.rename(archive)
        assert (folder / "export.log").read_bytes() == journal
        manifest.write_bytes(saved)
    return inspect(folder, fmt)


def check_offline_packaging(binary, root):
    root.mkdir(mode=0o700)
    env = dict(os.environ, OMNIDESK_OUTPUT=str(root), OMNIDESK_HOST=HOST, OMNIDESK_API_KEY="test-only",
               OMNIDESK_EMAIL="agent@example.invalid", OMNIDESK_ATTACHMENT_HOSTS=FILE_HOST,
               OMNIDESK_ATTACHMENT_HOST_MAP=f"faq.invalid={HOST}",
               SSL_CERT_FILE=str(CERT), NO_PROXY="127.0.0.1", no_proxy="127.0.0.1")
    args = [binary, "--from=2025-01-01", "--to=2025-01-01", "--status=closed", "--labels=3",
            "--resolveNames=1", "--attachments=1", "--rpm=100%", "--minFreeGb=1"]
    API.auth = AUTH
    API.block_zip = root
    failed = subprocess.run(args, env=env, capture_output=True, timeout=30)
    job, = root.glob("????????????????")
    assert failed.returncode and not (job / "export.zip").exists(), failed
    (job / "export.zip.tmp").rmdir()
    dictionary = job / "dictionaries.json"
    original = dictionary.read_bytes()
    state = json.loads((job / "state.json").read_bytes())
    assert state["dictionaries_sha256"] == hashlib.sha256(original).hexdigest()
    tickets = (job / "tickets.jsonl").read_bytes()

    args.append("--resume=" + job.name)
    REQUESTS.clear()
    API.auth = "disabled"
    dictionary.unlink()
    for replacement in (None, b"{}"):
        if replacement is not None:
            dictionary.write_bytes(replacement)
        rejected = subprocess.run(args, env=env, capture_output=True, timeout=30)
        assert rejected.returncode and not REQUESTS, rejected
        assert not (job / "export.zip").exists() and not (job / "manifest.json").exists()
        assert (job / "tickets.jsonl").read_bytes() == tickets

    dictionary.write_bytes(original)
    resumed = subprocess.run(args, env=env, capture_output=True, timeout=30)
    assert resumed.returncode == 0 and not REQUESTS, resumed
    with ZipFile(job / "export.zip") as archive:
        assert archive.read("dictionaries.json") == original
        assert archive.read("tickets.jsonl") == tickets
        manifest = json.loads(archive.read("manifest.json"))
        assert manifest["sha256"]["dictionaries.json"] == state["dictionaries_sha256"]
        assert manifest["unresolved"]["staff"] == [8]
        assert b"DICTIONARIES_RESTORED" in archive.read("export.snapshot.log")


def check_mail(cmd, root):
    root.mkdir(mode=0o700)
    env = dict(os.environ, OMNIDESK_OUTPUT=str(root), OMNIDESK_HOST=HOST, OMNIDESK_API_KEY="test-only",
               OMNIDESK_EMAIL="agent@example.invalid", OMNIDESK_ATTACHMENT_HOSTS=FILE_HOST,
               OMNIDESK_ATTACHMENT_HOST_MAP=f"faq.invalid={HOST}", SSL_CERT_FILE=str(CERT),
               NO_PROXY="127.0.0.1", no_proxy="127.0.0.1")
    args = [*cmd, "--from=2025-01-01", "--to=2025-01-01", "--status=closed", "--labels=3",
            "--attachments=1", "--rpm=100%", "--minFreeGb=1"]
    REQUESTS.clear()
    API.mail_test = True
    API.auth = AUTH
    result = subprocess.run(args, env=env, capture_output=True, timeout=30)
    API.mail_test = False
    assert result.returncode == 0, result
    assert REQUESTS.count(INLINE) == REQUESTS.count(PERCENT_IMAGE) == 1
    with ZipFile(next(root.glob("*/export.zip"))) as z:
        stats = json.loads(z.read("manifest.json"))["statistics"]
        assert stats["inline_images"] == stats["attachments_size_mismatch_saved"] == 2, stats
        assert stats["attachments_skipped"] == 13 and stats["attachments"] == 8, stats
        rows = json.loads(z.read("tickets.jsonl").splitlines()[0])["messages"][0]["attachments"]
        by_id = {row["file_id"]: row for row in rows}
        assert len(rows) == len(by_id) == 21
        log = z.read("export.snapshot.log")
        assert log.count(b"reason=invalid_attachment_url") == 4
        assert b"private-value" not in log + z.read("tickets.jsonl")
        for file_id in (18, 19, 20, 22):
            assert by_id[file_id]["error"] == "invalid_attachment_url" and by_id[file_id]["path"] is None
        assert by_id[21]["file_name"] == "a\tb.png"
        assert by_id[17]["error"] == "attachment_unavailable" and by_id[17]["path"] is None
        for file_id, status in [(8, 404), (9, 410)]:
            assert by_id[file_id]["error"] == "inline_not_found" and by_id[file_id]["http_status"] == status
        assert by_id[10]["error"] == "invalid_inline_image" and by_id[10]["path"] is None
        for file_id in (4, 12):
            assert by_id[file_id]["size_mismatch"] and by_id[file_id]["actual_size"] == len(MAIL_CASES[file_id][0])
            assert by_id[file_id]["file_size"] == 8
        for file_id in (6, 13):
            assert by_id[file_id]["error"] == "size_mismatch"
        for file_id in (14, 15):
            assert by_id[file_id]["error"] == "invalid_mail_response" and by_id[file_id]["path"] is None
        assert by_id[5]["inline"] and by_id[5]["file_size"] == len(PNG)
        assert by_id[11]["inline"] and by_id[11]["file_name"] == "100%.png"
        assert b"ATTACHMENT_SIZE_MISMATCH_SAVED" in z.read("export.snapshot.log")
        with tarfile.open(fileobj=io.BytesIO(z.read("attachments.tar"))) as tar:
            for file_id in (4, 12, 16):
                assert tar.extractfile(f"10/1/{file_id}.html.blocked").read() == MAIL_CASES[file_id][0]
            assert tar.extractfile("10/1/11.png").read() == PNG
            assert tar.extractfile("10/1/21.png").read() == PNG
            assert tar.extractfile("10/1/5.png").read() == PNG
        return rows


with tempfile.TemporaryDirectory() as tmp:
    work = Path(tmp)
    CERT = work / "cert.pem"
    key = work / "key.pem"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                    "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1",
                    "-keyout", key, "-out", CERT], check=True, stderr=subprocess.DEVNULL)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(CERT, key)
    server = ThreadingHTTPServer(("127.0.0.1", 0), API)
    HOST = "127.0.0.1:" + str(server.server_port)
    server.socket = tls.wrap_socket(server.socket, server_side=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    files = ThreadingHTTPServer(("127.0.0.1", 0), API)
    FILE_HOST = "127.0.0.1:" + str(files.server_port)
    files.socket = tls.wrap_socket(files.socket, server_side=True)
    threading.Thread(target=files.serve_forever, daemon=True).start()
    go_binary = os.getenv("OMNIDESK_TEST_GO_BIN")
    if not go_binary:
        go_binary = work / "export"
        subprocess.run(["go", "build", "-o", go_binary, "."], cwd=ROOT / "go", check=True)
    php_mail = check_mail(["php", ROOT / "php/export.php"], work / "php-mail")
    go_mail = check_mail([go_binary], work / "go-mail")
    assert go_mail == php_mail
    print("email HTML and inline images OK")
    for mode in ("estimate", "metadata", "jsonl", "csv"):
        php = run(["php", ROOT / "php/export.php"], work / ("php-" + mode), mode)
        go = run([go_binary], work / ("go-" + mode), mode)
        assert php == go, (php, go)
        print(mode, "OK")
    check_offline_packaging(go_binary, work / "go-offline")
    print("offline packaging OK")
    files.shutdown()
    server.shutdown()
