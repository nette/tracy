# BlueScreen

`render()` builds the HTML error page from `page.phtml`; `renderToAjax` defers the
body-only `content.phtml` (`addSetup('Tracy.BlueScreen.loadAjax', …)`, relying on
the Bar's asset bundle for CSS/JS), `renderToFile` writes the page with
`fopen(…, 'x')` (so an existing file is never overwritten) plus a `.md` companion,
and `renderAgent` produces the markdown variant from `agent.phtml`. Each of them is
**one rendering**: `prepareParams` collects the template variables once (headers,
generators and fibers, the dumpers, the panel results) and every template of that
rendering is fed from them. The markdown is rendered first and handed to the HTML
templates as `$markdown` (the Copy button in `content.phtml`, `console.error` for
agents in `page.phtml`); no template calls back into the BlueScreen to render. Only
`render` and `renderToFile` add the CSS/JS assets, for `page.phtml`.

The **shared snapshot** window opens in `prepareParams` (reset before the panels
are called, because a panel may dump through `getDumper()` into it) and closes when
`renderTemplate` has rendered the HTML template. The markdown never touches it.

`renderToFile` writes the `.md` only with finished content, after the HTML: a failed
HTML render removes the file and rethrows; a failed markdown render keeps the HTML
report, creates no `.md` and rethrows.

**Nothing may trigger autoloading while rendering**: `formatMessage()` and
`renderActions()` use `class_exists(…, autoload: false)` and friends; keep it that
way in templates and panels — an autoloader firing inside an error page is how a
BlueScreen turns into a white page.

## Panels are callbacks, called once per rendering

`addPanel(callable)` stores a `Closure(?Throwable): ?array{tab, panel, agent?}`.
`prepareParams` invokes it **with different arguments**, before any template runs:

- once **per distinct exception in the chain** (`Helpers::getExceptionChain`),
  stored in `$exceptionPanels` (an `SplObjectStorage` keyed by the exception),
- plus once **with `null`**, stored in `$panels`.

So a chain of N exceptions means N+1 invocations per rendering, shared by the HTML
and the markdown. A panel callback must tolerate both a `Throwable` and `null`, and
is responsible for returning the right thing in each pass. In the HTML,
`section-exception.phtml` (recursing through `section-exception-causedBy.phtml`)
renders the panels of each exception expanded right after its header, and
`content.phtml` the `null` ones below the chain; the `bottom` and `collapsed` keys
are honoured **only in the `null` pass** (`bottom: true` defers to `$bottomPanels`;
null-pass panels are collapsed by default). The optional `agent` key is markdown:
`agent.phtml` puts it after the source snippet of the exception it belongs to, and
the `null` ones after the whole chain. Empty tab/panel results are skipped; a
throwing panel becomes an "Error in panel" block in the HTML and a section with the
exception class, message and location in the markdown. `addPanel` deduplicates only
the same Closure instance. (Separate from panels: `addAction`, `addFileGenerator`,
`addFiber`.)

The `<script>` and `<style>` of a panel take two different ways. On the standalone
error page they are part of the page rendered by PHP: the browser runs the script
itself, before the bundle, and a strict CSP blocks both unless the panel gives them
the nonce (`Helpers::getNonce()`). BlueScreen must not add it: it gets finished HTML,
so a script injected through unescaped data would get the nonce too. After AJAX the
content goes through `Tracy.createFragment` and `Tracy.activate` (js-contract.md),
which add the nonce and run the scripts.

## Stack, highlighting, and the two dumpers

`prepareStack` strips Tracy's own *leading* handler frames from the trace and
returns `[$stack, $expanded]` — the index of the single frame to auto-expand,
computed from `Debugger::$transparentPaths` (the deprecated `$collapsePaths` is still
merged in, so it remains functionally live) and `@tracySkipLocation`; for an
`ErrorException` other than `E_USER_NOTICE/WARNING/DEPRECATED` it is always `null` (source file expanded,
all frames collapsed). The `tracy-collapsed` class itself is applied in the
template by comparing against that index. `CodeHighlighter` tokenizes PHP, shows
`DisplayLines` (15) lines around the error — the public `$lines` parameters of the
`highlight*` methods are ignored — highlights the line and column, and replaces
`/*sensitive{*/…/*}*/` regions with `*****` (`Redactor::HiddenValue`) before
highlighting (not for the `php: false` path). The markdown variant does
not highlight, but its source snippets go through the same
`CodeHighlighter::hideSensitive()`; any new place printing PHP source must too.
The masking keeps the newlines of a multi-line region, so line numbers stay true.

Two dumpers exist: `getDumper()` renders **HTML** (`BlueScreen::$maxDepth` etc.,
`LOCATION_CLASS`, the shared `SNAPSHOT`, scrubber, `keysToHide`) and feeds the page
templates; `getAgentDumper()` renders **text/markdown** (depth 3, no snapshot, no
location, but the same `maxLength`, `maxItems`, scrubber and `keysToHide`) and
feeds only the `agent.phtml` markdown variant. `keysToHide` is `Redactor::DefaultKeys`
(the default of `Debugger::$keysToHide` too) plus entries of its own: `BlueScreen::$snapshot`
itself, so the internal snapshot never leaks into a dump, and `Exception::$trace`/`Error::$trace`.
**BlueScreen limits are independent of
`Debugger::$maxDepth/$maxLength/$maxItems/$keysToHide`** (`Debugger::dumpOptions()`
feeds `dump()` only); `TracyExtension` pushes `keysToHide` into both, but depth and
length only into `Debugger`.

The request URL is never printed raw: the templates get it from `BlueScreen::getSource()`
and the `REQUEST_URI`/`QUERY_STRING` rows of `$_SERVER` go through `hideSensitiveQuery()`,
which masks values of query parameters by the same `keysToHide`/scrubber rule
(`Redactor::hideQuery()`). `Helpers::getSource()` itself stays raw, because the "skip error"
action has to reload the real URL.

**In production mode the report hides more**, because it is stored in the log directory and
holds data of real users. `Debugger::getBlueScreen()` binds the `@internal`
`BlueScreen::$productionMode` by reference to `Debugger::$productionMode`, so a BlueScreen
created by the user is never strict. The dumpers then get `keysToHide` extended by the session
cookie (`session_name()`), the `Cookie` and `Set-Cookie` headers and `HTTP_COOKIE`.

**Ordering invariant:** the shared snapshot is populated by reference *while* the
template renders each dump; its serialized form is written only at the very end of
`content.phtml` into `<meta itemprop=tracy-snapshot …>`. Moving that meta tag
before the dumps (or dumping after it) silently breaks collapsed-dump expansion.
dumper.js applies the snapshot to `meta.parentElement`'s subtree, so the meta must
also stay a direct child of `div.tracy-bs#tracy-bs`, the element bluescreen.js
moves into the `<tracy-bs>` shadow root (see js-contract.md).
