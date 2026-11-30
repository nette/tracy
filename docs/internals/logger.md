# Logger

`Logger::log()` appends a text line to `<level>.log` (a level may contain a
subdirectory, which is created; the report below stays in the log directory, with
slashes in the level turned into dashes; an empty level means `info`, and a level
with a `..` segment, a leading slash or a drive letter is rejected before anything
is written) and, for a `Throwable` at
**any** level, writes an HTML BlueScreen report (plus a `.md` companion) — but only
once per distinct exception; then, for `ERROR`/`EXCEPTION`/`CRITICAL`, it sends the
throttled email; last, for a `Throwable`, it deletes expired reports. The order
matters: the log line is written first (carrying the report's basename), so an
exception from the mailer, an invalid `emailSnooze` or an invalid
`reportExpiration` propagates out of `log()` only after the line and the report
exist, and a broken `reportExpiration` cannot stop the email.

## Hash-based deduplication

`getExceptionFile()` hashes the whole exception chain — `[class, message, code,
file, line, trace-without-args]` — with **`xxh128`, truncated to 10 chars**. Because
the **arguments are stripped from the trace**, the same exception thrown with
different argument values produces the **same hash**. It then scans the directory
for an existing `…<hash>.html` (regardless of level prefix — the first-logged level
names the file); if one exists it is **returned and not rewritten**, so a recurring
error only appends a line to `<level>.log` while the HTML/MD report is generated
once. The report filename is `<level>--<Y-m-d--H-i>--<hash>.html`, `renderToFile`
opens it with `fopen(…, 'x')` (never overwrites), and the `.md` companion is
produced only alongside a freshly created `.html`. When the report already exists,
`logException()` touches the `.html` and `.md` instead, so their mtime is the **last
occurrence** of the exception.

## Expiration of reports

`deleteExpiredReports()` deletes reports whose mtime is older than
`reportExpiration` (null keeps them forever), so thanks to the touch above, reports
of exceptions that have not recurred for that long; a report a `log()` call just
referenced is never deleted by it. Only files named exactly like
`getExceptionFile()` names them (`…--YYYY-MM-DD--HH-MM--<10 hex>.html|.md`) are
candidates; anything else in the directory is left alone. The interval is validated
on every call, before the once-a-day `.tracy-purge` marker is consulted: an
unparsable, negative or zero one throws before anything is deleted or the marker is
written.

## Email snooze

`sendEmail()` → `throttle()` rate-limits through a marker file `email-sent` under an
exclusive `flock`: the mail is sent when the marker is empty or its mtime plus the
`emailSnooze` interval (`Helpers::parseInterval` — seconds or a `strtotime` string;
an unparsable or negative value **throws**, zero allows one email per second) is in
the past, and **the marker is refreshed only after the mailer returns** — a throwing
mailer leaves the window open and the exception propagates. An unopenable marker file
silently means "no email".
`Debugger::getLogger()` binds the logger's `directory`/`email` by reference to
`Debugger::$logDirectory`/`$email` and hands it `Debugger::getBlueScreen()`, so
BlueScreen panels and `keysToHide` apply to logged reports as well. The log line and
the e-mail (both the default mailer and `Bridges\Nette\MailSender`) are masked like a
report: a `Redactor` from `BlueScreen::createRedactor()` hides the collected request
values in the message, and `BlueScreen::getSource()` the URL; the static
`formatLogLine()` always takes `Debugger::getBlueScreen()`, the default mailer the
logger's own BlueScreen if it has one.
