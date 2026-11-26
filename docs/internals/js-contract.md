# The PHP ↔ JS contract

Tracy's client side (`helpers.js`, `bar.js`, `bluescreen.js`, `dumper.js`,
`toggle.js`, …) and its PHP side are coupled **entirely by strings** — function
names, element ids, attribute names, registry and storage keys. Nothing checks the
two sides against each other; renaming either side breaks the other silently at
runtime. This file lists the load-bearing names and the Shadow DOM / CSS model
they live in.

## Entry points: PHP emits JS calls as text

`DeferredContent::addSetup($method, $argument)` appends the literal source
`"$method($argument);\n"` to the session; the browser executes it later. The
`$method` strings must match symbols the JS bundle defines on `window.Tracy`:

| PHP emission | JS definition |
|---|---|
| `addSetup('Tracy.Debug.init', …)` (Bar) + inline in `loader.phtml` | `Debug.init` (bar.js) |
| `addSetup('Tracy.Debug.loadAjax', {bar, panels})` (Bar) | `Debug.loadAjax` (bar.js) |
| `addSetup('Tracy.BlueScreen.loadAjax', <html>)` (BlueScreen) | `BlueScreen.loadAjax` (bluescreen.js) |
| `Tracy.BlueScreen.init()` inline in `page.phtml` | `BlueScreen.init` (bluescreen.js) |
| `addSetup('console.log' / 'console.error', <markdown>)` — deferred agent paths; the inline paths use `Helpers::consoleLog()` and `page.phtml`'s own `console.error` | browser built-ins |

`Tracy.Debug.loadAjax` expects an **object** `{bar, panels}` of HTML strings; the
others take a single HTML string. Inline `<script>`s inside injected HTML
fragments are executed by `Tracy.activate` (helpers.js) — at most once each
(`tracyEvaluated` flag, since it re-runs on every init/loadAjax), and only scripts
with no `type` attribute or a JavaScript MIME type (a present but empty `type=""`
is skipped). It runs a copy appended to the owner document's body, so
`document.currentScript` is that copy, not the original inside the shadow root;
`Tracy.currentPanel` holds the script's enclosing `.tracy-panel` or, on an AJAX
BlueScreen, `.tracy-section-panel` (or null) for the duration of the run, in the
window the script runs in, so also in the panel popup, whose own bundle loads
later. On the standalone error page the browser runs the scripts itself, before
the bundle. A Bar panel's scripts run when the panel is first opened
(`Panel.init`), not when the Bar loads.

## Shadow DOM: three hosts, one per module

Tracy's UI lives in open shadow roots, so neither side's CSS reaches the other:

- **`<tracy-bar>`** (`Debug.init`): `Debug.host` / `Debug.shadow`. Inside the root
  sits `<tracy-div id="tracy-debug">` (`Debug.layer`) holding `#tracy-debug-bar`
  and the panels; the wrapper exists only so third-party panel CSS prefixed with
  `#tracy-debug` matches. The host is shown as a `popover="manual"` in the
  top layer where the Popover API exists (above any page z-index; a modal
  `<dialog>` opened later still covers it and makes it inert); `bar.css` gives `:host` `display: none` until `Debug.init` sets it.
- **`<tracy-bs>`** (`BlueScreen.init`): `BlueScreen.host` / `BlueScreen.shadow`.
  The template renders `div.tracy-bs#tracy-bs` into the light DOM and `init` moves
  it into the root — so `init` must run after the markup is in the document.
  `loadAjax` removes a previous `<tracy-bs>` first.
- **`<tracy-dump>`** (custom element in dumper.js): wraps only `Debugger::dump()`
  output in HTML mode. Its `connectedCallback` attaches the root, moves every child
  except `<style>`/`<script>` into it and calls `Dumper.init(shadow)`; while
  `document.readyState === 'loading'` it waits for `DOMContentLoaded`, because a
  parser-created element may not have its children yet. `Dumper::dump()` /
  `toHtml()` output itself is plain light DOM with no isolation.

Consequences every script must respect:

- **`document.querySelector`/`getElementById` cannot see Tracy's elements.** Query
  through the root (`Debug.shadow`, `BlueScreen.shadow`, `el.getRootNode()`); bar.js
  reaches panels as `Debug.panels[<element id>].elem`.
- **Document-level listeners must use `Tracy.retarget(e)`** (`composedPath()[0]`);
  `e.target` is retargeted to the host. Toggle, Dumper, Tabs, TableSort and the
  Opera editor-link fix all listen on the document and depend on it.
- **`mouseover`/`mouseout` between two elements of one shadow tree never leave it**
  (their `relatedTarget` is in the same tree), so the Dumper's hover listeners are
  registered on every root `Dumper.init()` sees, once per root, and read `e.target`.
- **Custom events must be `composed: true`** or they stop at the shadow root
  (`tracy-beforetoggle` / `tracy-toggle` are).
- **`querySelectorAll` does not pierce roots**: `Dumper.init(root)` is called per
  root (`Panel.init`, `BlueScreen.init`, `<tracy-dump>`) besides the
  document-wide `Dumper.init()` on load, which handles light-DOM dumps.
- Every bundle may load into the same window more than once (the dump script and
  the Bar bundle): `Tracy.trusted`, `Tracy.css`, `Tracy.Toggle`, `Tracy.Dumper`,
  `Tracy.BlueScreen` and the `tracy-dump` element are defined only if missing.

## CSS: the registry, constructed sheets and cascade layers

The bundles carry CSS as **strings in the `Tracy.css` registry**, never as a
`<style>` in the page. `Tracy.styleSheet(name)` builds one constructed
`CSSStyleSheet` per name and window (memoized, so a later change of the registry
entry is not picked up) and **throws for a name missing from the registry**;
`Tracy.adoptStyleSheets(root, names)` adds sheets to a `ShadowRoot` or `Document`
without duplicates. Ordering invariant: a bundle that adopts sheets fills the
registry **before** any of its scripts runs, and `helpers.js` (the registry
helpers, `Tracy.trusted`) is the first script of every bundle.

| Key | Content | Filled by | Adopted by |
|---|---|---|---|
| `shared` | `reset`, `toggle`, `table-sort`, `tabs`, `dumper` CSS in layer `tracy-base`, then `Debugger::$customCssFiles` unlayered | `DeferredContent::buildJsCss()`; `Dumper::renderAssets()` (reset + toggle + dumper only, no custom CSS) | every shadow root, the panel popup |
| `dump` | `toggle` + `dumper` CSS, unlayered | `buildJsCss()` | the host document, for light-DOM dumps (bar.js, when the bundle runs) |
| `bar` | `bar.css` in `tracy-components` | `buildJsCss()` | `<tracy-bar>`, the panel popup |
| `bluescreen` | `bluescreen.css` in `tracy-components` | `buildJsCss()` | AJAX `<tracy-bs>` |
| `bluescreen-document` | `document.css`, unlayered | `buildJsCss()` | the host document (AJAX BlueScreen) |

**Layers apply only to what goes into a shadow root.** There they order Tracy's
own sheets (`@layer tracy-base, tracy-components` — component `:host` rules
override `reset.css`'s `:host { all: initial }`) and let unlayered custom CSS
override both. In the host document, any unlayered page rule beats a layered one,
so everything reaching the document stays unlayered: the light-DOM dump
`<style class="tracy-dump-style">` from `Dumper::renderAssets()` and the `dump`
sheet the Bar adopts for `Dumper::toHtml()` output (class-scoped `toggle` +
`dumper` CSS only — `reset.css` would leak into the page), and `document.css`.

`reset.css` makes each host inherit nothing from the page (`:host { all: initial;
direction: ltr }`); custom properties survive `all`, and `--tracy-space` is defined
on `:root, :host`.

The **standalone BlueScreen page** (`BlueScreen::prepareAssets()`) is the exception
to "no `<style>`": it puts the CSS (layered Tracy sheets, then unlayered custom
CSS) into `<style class="tracy-debug">` in `<head>`, so the page renders without
JavaScript; `BlueScreen.init()` **moves** every `style.tracy-debug` into the shadow
root, so that `reset.css` stops applying to a page the error interrupted. Only
`document.css`, in a `<style>` of its own, stays. The AJAX variant adopts `shared` +
`bluescreen` into the root and `bluescreen-document` into the document.

The **panel popup** (`Panel.toWindow()`) has no shadow root: it loads
`?_tracy_bar=js` into the new window, adopts `shared` + `bar` into its document
and sets `body#tracy-debug`, which `bar.css` styles for this case. The same id
keeps the bundle from adopting the unlayered `dump` sheet there, where it would
override `bar.css`.

## Trusted Types

Every HTML, script-text and script-URL sink goes through
`Tracy.trusted.html/script/scriptURL` — a policy named **`tracy`**, created once per
window in helpers.js. If Trusted Types are unsupported or the page's
`trusted-types` directive does not allow the name, the strings pass through
unchanged. A new `innerHTML`/`insertAdjacentHTML`/`script.src` must use it, or the
Bar dies on pages enforcing `require-trusted-types-for 'script'`.

## Asset endpoints and the requestId round-trip

`DeferredContent::sendAssets()` answers `?_tracy_bar=js` (the bundle; also fetched
by the sync loader and by the panel popup `Panel.toWindow()`), `content.<id>`
(bundle + stored code) and `content-ajax.<id>` (stored code only). One 10-char hex
id (`Helpers::createId()`) threads the deferral loop as a plain string with no
shared schema:

1. PHP puts it in the loader tag:
   `<script src="…?_tracy_bar=content.<id>…" data-id="<id>">`.
2. bar.js reads `document.currentScript.dataset.id`; without it
   `Debug.captureAjax()` is a no-op. AJAX ids are `Tracy.getAjaxHeader()` =
   `<id>_<counter>`.
3. Monkeypatched `XMLHttpRequest.prototype.open` / `window.fetch` attach it as
   the `X-Tracy-Ajax` request header on same-host requests (gated by the
   `TracyAutoRefresh` global; a caller-supplied `X-Tracy-Ajax` is respected).
4. PHP accepts any header value matching `^\w{10,15}$` as the requestId
   (`DeferredContent` constructor — `\w` covers the `_` in the counter format)
   and stores the setup code under it; iff the session is usable it marks the
   response with `X-Tracy-Ajax: 1`.
5. The JS sees the `1` and fetches `?_tracy_bar=content-ajax.<id>`.

The `^\w{10,15}$` regex, the `_<counter>` suffix format, and the
`content(-ajax).` prefixes must stay compatible on both sides.

Agent detection is the second header protocol: `Helpers::isAgent()` is true for the
`tracy-webdriver=1` cookie (set or cleared by bar.js from `navigator.webdriver`)
**or** an `X-Tracy-Agent` request header; a non-HTML response for an agent carries
the markdown in its body and an `X-Tracy-Error-Log: <file>` response header
(`DevelopmentStrategy::renderExceptionCli`). `?_tracy_skip_error` is the GET
parameter behind BlueScreen's "skip error" action (`DevelopmentStrategy::handleError`).

## Dump data: attributes and the snapshot meta tag

dumper.js consumes exactly:

- `[data-tracy-snapshot][data-tracy-dump]` — a fully-lazy dump, both JSON.
- `meta[itemprop=tracy-snapshot]` — the shared snapshot for every
  `[data-tracy-dump]` in the meta's **parent's subtree** (Bar `panels.phtml`,
  BlueScreen `content.phtml`); deliberately left in the DOM after processing,
  because Bar panel content is injected later by `Panel.init` and re-scanned.
  In `panels.phtml` the meta must stay the **last child** of the `itemscope`
  wrapper — `Panel.toWindow()` copies `parentElement.lastElementChild` into the
  popup as the snapshot.
- Nested `[data-tracy-dump]` on collapsed `tracy-toggle` spans — expanded lazily
  on the `tracy-beforetoggle` event.
- `{ref: id}` nodes resolve against the snapshot; an unresolvable ref means that
  dump is skipped at init (`Dumper.init` is fault-tolerant per dump) or breaks lazy
  expansion — the reachable-slice logic in `Renderer::copySnapshot()` exists
  precisely to keep every emitted ref resolvable.
- `data-tracy-href` — Ctrl/Cmd-click navigation (editor links).

Toggling: the `toggle.js` contract is class `tracy-toggle` + class
`tracy-collapsed` + an optional `data-tracy-ref` mini-selector (`^` = parent /
`closest`, `+` = next sibling, `#…` = the Bar panel of the toggle, then
`el.getRootNode()`, i.e. the shadow root; falls back to `href`, and `#`/empty
means `+`). It fires bubbling, composed `tracy-beforetoggle` / `tracy-toggle`
CustomEvents that bar.js, bluescreen.js and dumper.js listen to — the event bus
between the modules. Enter/Space activate a focused toggle, but toggle.js does not
make anything focusable: a toggle is focusable as an `<a href>` or through a
`tabindex` set by whoever creates it (dumper.js sets it on the toggles it builds
and, in `Dumper.init`, on server-rendered dump toggles).

## Other load-bearing names

- Element names: hosts `tracy-bar`, `tracy-bs`, `tracy-dump`; ids
  `tracy-debug-bar`, `tracy-debug`, `tracy-bs` (also the `Toggle.persist` key);
  classes `.tracy-bs`, `.tracy-bs-toggle`, `style.tracy-debug`,
  `style.tracy-dump-style`; the class `tracy-bs-visible` on `<html>`, which
  `document.css` keys on.
- BlueScreen "copy as markdown": `a[data-tracy-copy]` (rendered `hidden`, shown by
  `BlueScreen.initCopyButton` only when `navigator.clipboard` exists) copies the
  JSON string in `script.tracy-markdown-source`, emitted only when `$toScreen`.
- Panel wiring (`panels.phtml` ↔ bar.js): `.tracy-panel` with `data-tracy-content`
  (HTML injected by `Panel.init`, entity-escaped, not JSON) and
  `id="tracy-debug-panel-<id><suffix>"`; the tab's `rel` carries the same id
  (`Debug.panels[link.rel]`); suffixes `-ajax:<requestId>` / `-r<n>` (the JS strips
  `:…` for the localStorage key); `data-tracy-action` = `close|window`;
  `data-tracy-group` = `main|redirect|ajax`; class `tracy-panel-persist` enables
  toggle persistence; `.tracy-row`/`.tracy-label` drive `Bar.autoHideLabels`.
- Storage: localStorage `tracy-debug-bar` + a key per panel id (positions);
  sessionStorage `tracy-toggles-<baseEl.id>` (`Toggle.persist`; BlueScreen and
  persistent Bar panels) and `tracy-toggles-bskey`.
- JS options are plain globals read as `window['Tracy' + key]` (`AutoRefresh`,
  `MaxAjaxRows`, `PanelZIndex`).
- Class contracts queried by JS: `.tracy-row[data-tracy-group=ajax]`,
  `.tracy-tabs` / `.tracy-tab-label` / `.tracy-tab-panel` / `.tracy-active`,
  `table.tracy-sortable`, `.tracy-section--error`.

## CSP nonce

`Helpers::getNonce()` regex-scans the **already-set** headers (`headers_list()`)
for a `Content-Security-Policy(-Report-Only)` header with a
`script-src(-elem) 'nonce-…'` directive and returns the nonce — or `null`, in
which case no `nonce` attribute is emitted at all. **The CSP header must
therefore be sent before Tracy renders anything.** The nonce is re-read
independently at every emission point (loader, `Dumper::renderAssets`, the
BlueScreen page when rendered to screen, `error.500`, `consoleLog`). Only a
script nonce is read; the bundle's CSS needs none, being constructed stylesheets,
while the `<style>` elements Tracy prints (`style.tracy-dump-style` and both
`<style>`s of the BlueScreen page) carry the script nonce and depend on the
page's `style-src` accepting it.

For every `<style>` in the HTML of panels the bundle reads the nonce off
`document.currentScript` at runtime: an AJAX response has a nonce of its own, not
the one of the page. The HTML of the Bar, its panels and an AJAX BlueScreen
therefore goes to the page through `Tracy.createFragment`, never through
`innerHTML`, which would insert the styles without the nonce. The script loading
the bundle to the window of a panel carries the nonce too.

## `jsonEncode()`'s `$inScript` flag

All JSON crossing the boundary goes through `Helpers::jsonEncode()`. It always
hex-escapes `'` and `&` but **never `"`** — which is why every `data-tracy-*`
attribute carrying it must be single-quoted — and escapes `<`/`>` **only with
`inScript: true`**: forgetting the flag inside a `<script>` body enables
`</script>` breakout.
