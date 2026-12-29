# Tracy Latte Convert

Build-time tool that compiles Tracy's `.latte` panel templates into standalone
`.phtml` files with no Latte runtime dependency. The generated `.phtml` files
are committed to the repo and shipped to end users.

For Tracy maintainers and authors of extensions, who ship compiled templates too.
Users of `tracy/tracy` never need this.

## Limits

The result works without Latte, so a template cannot use everything:

- only the tags registered in `src/Extension.php`; any other one is a compile error
- only the filters `|noescape` and `|json`; **any other filter compiles without
  a warning** and fails when the template is rendered
- values in `onclick` and other attributes with JavaScript are escaped only as HTML

## Requirements

- PHP 8.2+
- `latte/latte` ^3.1.6

## Usage

```bash
# one-time setup
cd tools/latte-convert && composer install

# compile all Tracy templates
composer compile-templates

# compile a single .latte file (output auto-derived to sibling dist/)
php tools/latte-convert/compile.php src/Tracy/Bar/assets/bar.latte

# compile a single file with explicit output
php tools/latte-convert/compile.php in.latte out.phtml

# compile every .latte in a directory tree (recursive)
php tools/latte-convert/compile.php src/Tracy

# tests
cd tools/latte-convert && vendor/bin/tester tests
```

**Output convention:** each `<dir>/<name>.latte` compiles to `<dir>/../dist/<name>.phtml`
(sibling `dist/` of the input directory). Templates whose basename contains `agent`
are compiled in text (markdown) mode.
