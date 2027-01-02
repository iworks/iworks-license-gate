# Build — Bun bundler

> Toolchain, modes, pipeline, placeholders, release ZIPs, translations, tests.
> Read only when working on the build.

## Toolchain

- Bun (>= 1.3) — package manager, script runner and the bundler runtime
  (`bundler/index.js` modes). `bun.lock` is committed; `package-lock.json` is
  gitignored. Node is not required (no wp-scripts — this plugin has no blocks).
- PHP ≥ 8.1; `wp-cli.phar` (downloaded by the `postinstall` script, gitignored)
  for translations; PHPUnit for tests.
- Prettier, sass, terser and clean-css run **in-process** (`bundler/tools.mjs`) —
  no CLI spawns per file. Only wp-cli and PHPUnit are child processes.
- All dist writes are atomic (temp + rename); tool failures print as friendly
  one-liners (`tool — file` + message, no stack trace) and fail the build.

## Files (`bundler/`)

| File                                    | Role                                                                                     |
| --------------------------------------- | ---------------------------------------------------------------------------------------- |
| `index.js`                              | Modes: `dev` (default) / `compile` / `build` / `make-pot` / `test` / `sync-client`       |
| `config.mjs`                            | Paths, names (from `package.json`), placeholder patterns, release copy rules per flavor  |
| `pipelines.mjs`                         | CSS (sass → concat → clean-css) and JS (concat → terser) pipelines, prettier pass, clean |
| `tools.mjs`                             | In-process APIs (prettier, sass, terser, clean-css), atomic writes, glob helpers         |
| `makeZip.mjs`                           | Staging copy → placeholder replacement → ZIP (archiver, level 9)                         |
| `makePot.mjs`                           | wp-cli i18n: `make-pot` → `update-po` (→ `make-mo` for github)                           |
| `spawnAsync.mjs`                        | `child_process.spawn` wrapper with captured output                                       |
| `consoleHelpers.mjs`, `progressBar.mjs` | Logging, timing, build progress bar                                                      |

Bundle names are derived from `package.json` `name` at runtime — the scaffolding
script renames the plugin and the bundler follows automatically.

## Modes (`bun run ...`)

| Command                   | Description                                                                                                                                                                                                                                                                                                        |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `bun run dev`             | Watcher: `.scss` → CSS pipeline, `assets/scripts/src/**` → prettier + JS pipeline (200 ms debounce); no ZIP, no i18n, no auto browser reload                                                                                                                                                                       |
| `bun run compile`         | One-shot asset compile with source maps (old `grunt` default task)                                                                                                                                                                                                                                                 |
| `bun run build`           | Production → `release/{name}.{version}.zip` (wp.org downloads naming, immutable per version). Fails on git/VCS artifacts in the staging tree; every ZIP directory (root included) gets an `index.php` guard                                                                                                        |
| `bun run make-pot`        | Translations only (`.pot` + `.po` update)                                                                                                                                                                                                                                                                          |
| `bun run update-libs`     | `git pull` on the vendored iWorks libraries (`includes/iworks/options`, `includes/iworks/rate`)                                                                                                                                                                                                                    |
| `bun run install-libs`    | Add iWorks libraries as git submodules: `bun run install-libs <https\|git> <option\|rate\|all>` — both args required                                                                                                                                                                                               |
| `bun run check`           | Coding standards: phpcs with `phpcs.xml.dist` (WPCS). Uses `phpcs` from PATH or `~/.config/composer/vendor/bin/phpcs`; full report → `plugin-check.log` (gitignored, never shipped)                                                                                                                                |
| `bun run test`            | PHPUnit (`tests/php/phpunit.xml`) with `--testdox` (test titles, not dots)                                                                                                                                                                                                                                         |
| `bun run coverage`        | PHPUnit with coverage: text report + HTML in `coverage/html/`; requires Xdebug or PCOV                                                                                                                                                                                                                             |
| `bun run sync-client`     | Copy the client library to local host plugins (`config.clientSyncTargets`); missing targets are skipped silently. Also runs automatically on `build` and when the client file changes during `dev`. The client class carries its own embedded usage-ping guide (see the "USAGE PING — HOST PLUGIN GUIDE" docblock) |
| (env) `DEV_EXIT_AFTER_MS` | Dev mode exits itself after N ms — headless testing (put it in `.env`, see `.env.example`)                                                                                                                                                                                                                         |

## Build pipeline (`bun run build`, 8 steps)

0. **tests** — PHPUnit suite runs first and blocks the build on failure
   (compact dot output; titles only in `bun run test`); skipped with a
   warning when no WordPress test environment is found
   (`WP_TESTS_DIR` or `<tmp>/wordpress-tests-lib`);
1. **clean** — remove built JS (`assets/scripts/*.js`), built CSS
   (`assets/styles/*.css`, `assets/styles/**/*.css`, `*.map`), `languages/*.mo`
   (grunt `clean:compiled` semantics; `assets/styles/` and built JS are gitignored);
2. **prettier** — format sources in place (`assets/scripts/src/**/*.js`,
   `bundler/**/*.{js,mjs}`, root `*.js`) — the build rewrites sources by design;
3. **css** — sass compiles every non-`_` entry under `assets/sass/` (parallel,
   no maps in build) → `assets/styles/{path}.css`; per-variant concat:
   `admin/*.css` → `{name}-admin.css`, `frontend/settings.css` first + rest →
   `{name}-frontend.css` (missing dir → empty bundle + warning); `# sourceMappingURL`
   comments stripped; clean-css (level 1, no shorthand merge) → `.min.css`;
4. **js** — concat `assets/scripts/src/{admin,frontend}/*.js` with the concat
   banner → `{name}-{variant}.js`; terser (mangle, `jQuery` reserved) +
   min banner → `.min.js`; missing frontend sources → banner-only bundle + warning;
5. **i18n** — wp-cli `i18n make-pot` → `languages/{name}.pot`, then
   `i18n update-po` per existing `.po`; `make-mo` when `.po` files exist;
6. **zip** — staging copy → placeholder replacement → git-artifact verify
   (fails the build on `.git`/`.github`/`*.orig`/`*.rej` leaks, including
   submodule `.git` pointer files) → index.php guards →
   `release/{version}/{name}/` → `release/{name}.{version}.zip`;
7. done — progress bar + total time; any failure prints `BUILD FAILED` and exits 1.

Banners (grunt parity): concat = `/*! {title} - {version}\n * {website}\n *
Copyright (c) {year}\n * Licensed {license} */`; minified JS uses the same with
`Copyright (c) {year};` (note the `;`). Minified CSS has no banner. The website
line uses `repository.website` (grunt printed an empty line because `pkg.homepage`
never existed).

## Placeholders (release copies only)

Applied to every staged text file (binary extensions and `.mo` skipped):
`AUTHOR_NAME/URI/URL`, `BUILDTIMESTAMP`, `BUILDTIME`,
`IWORKS_RATE_TEXTDOMAIN`, `IWORKS_OPTIONS_TEXTDOMAIN`, `PLUGIN_DESCRIPTION`,
`PLUGIN_GITHUB_WEBSITE`, `PLUGIN_NAME`, `PLUGIN_REQUIRES_PHP`,
`PLUGIN_REQUIRES_WORDPRESS`, `PLUGIN_TESTED_WORDPRESS`, `PLUGIN_TAGLINE`,
`PLUGIN_TAGS`, `PLUGIN_TILL_YEAR`, `PLUGIN_TITLE`, `PLUGIN_URI`, `PLUGIN_URL`,
`PLUGIN_VERSION`, and the `^Version: .*$` header line — all sourced from
`package.json` + build time (`bundler/config.mjs`).

The version lives **only** in `package.json`. `2026` is **not**
replaced at build (grunt parity) — the scaffolding script bakes it in once.

## Release ZIPs

- **Release ZIP** (`bun run build`) → `release/{version}/{name}/`, zipped as
  `release/{name}.{version}.zip` (wp.org downloads naming; one immutable
  artifact per version — old zips are never overwritten).
  Excludes repo meta (`.git` files/dirs incl. submodule pointers,
  `.gitignore`, `.gitattributes`, `.gitmodules`, `.github/`, `.gitlab-ci.yml`,
  `.gitea/`, `.bitbucket/`, `*.orig`, `*.rej`, `.DS_Store`, `.editorconfig`,
  `phpcs.xml.dist`, `.opencode/`, `.playwright-mcp/`, `AGENTS.md`, `bundler/`,
  lock files, `wp-cli.phar`, `package.json`, `composer.json`,
  `composer.lock`, `vendor/`, `README.md`, `LICENSE`,
  `contributing.md`, tests, `release/`, `.sass-cache`, `coverage/`,
  `**/*.map`), legacy
  asset sources (`**/img/src`, `**/js/src`, `**/css/{less,sass,src}`),
  and `includes/pro`. `readme.txt` **ships** (PCP: no_plugin_readme).
  Asset sources (currently `assets/sass`,
  `assets/scripts/src`) and `.po`/`.mo` **are** included — the ZIP pairs with
  the GitHub self-updater class.
- Copy rules are ordered and evaluated **first match wins** (grunt semantics) —
  the catch-all `**/*` include must stay last (`bundler/config.mjs`).
- The fail-on-leak scan in `bundler/makeZip.mjs` aborts the build if git/VCS
  artifacts or `coverage/` survive into the staged tree.
- Local PHPUnit coverage runs write `coverage/` into the plugin root — it is
  gitignored, build-excluded, and can be deleted at any time.
- `tests/php/phpunit.xml` deliberately has NO `<coverage>` block: CI passes
  the coverage flags on the CLI (PHP 8.3 job has Xdebug). PHPUnit 12.5.5x
  executes ZERO tests when the config declares a coverage report but no
  driver is available — the matrix jobs on PHP 8.4+ have no driver.
- `composer.lock` is gitignored, so CI resolves fresh PHPUnit each run;
  keep the test config compatible with new PHPUnit releases.
- The WP test suite rewrites `CREATE TABLE` / `DROP TABLE` queries into
  temporary-table queries (`WP_UnitTestCase::start_transaction`, `query`
  filter). Consequences for tests: `drop_tables()` is a no-op on real
  tables unless the filters are removed first (`remove_all_filters('query')`),
  and tables recreated in tests are per-connection temporary tables.
- The test bootstrap loads the plugin inside a function scope, so the
  plugin instance is NOT a global — inspect `$GLOBALS['wp_filter']` to
  assert hook registration (see `tests/php/TestWiring.php`).
- A missing main plugin file logs a warning; staging proceeds.

## Tests

- `bun run test` runs the suite; it auto-falls-back to `--no-coverage`
  when no driver (Xdebug/PCOV) is loaded.
- `bun run coverage` forces a coverage run: text report + `coverage/html/`.
  It fails with a clear message when no driver is installed.
- CI: `.github/workflows/tests.yml` — PHP matrix 8.3–8.6 (security-supported
  versions per php.net/supported-versions.php), MySQL 8 service, WP test
  suite installed via wp-cli `install-wp-tests.sh`, PHPUnit 12 + Yoast
  polyfills from `composer.json` (`vendor/` and `composer.lock` are not
  tracked).
- Locally: `composer install`, then install the WP test suite the same way
  (`install-wp-tests.sh wordpress_test <user> <pass> 127.0.0.1 latest`),
  set `WP_TESTS_DIR` and `WP_TESTS_PHPUNIT_POLYFILLS_PATH`, then
  `vendor/bin/phpunit --configuration tests/php/phpunit.xml`.
- PHPUnit 12 naming: a test class name must **end with the file basename**
  (case-insensitive) — files are named `Test*.php` (phpunit.xml prefix
  `Test`), e.g. `tests/php/TestPluginLoad.php` → class `TestPluginLoad`.
  Hyphenated `test-*.php` file names do not work with PHPUnit 12.
- `TestSettingsCrud.php` walks the full CRUD lifecycle (create, read,
  update, delete → default) of **every** named option from
  `etc/options.php` and exercises each `sanitize_callback` with hostile
  input — extend it (and its `good_value()` map) when adding a setting.
  Framework quirk it documents: `get_option()` only falls back to a
  default when the default is truthy, and `mode` is re-validated on
  every read.
- Dropped with Grunt: jshint (dead tooling) and `checktextdomain` (no bun-era
  equivalent; gettext usage is covered by `make-pot` output review).

## Runtime quirks / pitfalls (do not fix without approval)

- The build's prettier step **rewrites source files** — that is intended
  (formatting is part of the pipeline, like the theme bundler). A diff after
  `bun run build` containing only formatting is expected.
- `2026` stays literal in built ZIPs (scaffold-only replacement).
- Copy rules: negations must precede the catch-all `**/*` include — reordering
  silently leaks sources into the ZIPs.
- `install-libs` uses `git submodule add --force` on purpose: it recovers a
  half-registered state (`.gitmodules` entry without a working dir, e.g. after
  an interrupted clone) and reuses an existing local `.git` checkout.
- Terser mangles variable names differently than grunt-uglify (e.g. `t` vs `e`)
  — minified bundles are not byte-identical to old artifacts, only equivalent.
- `bun run make-pot` needs network on the first run (wp-cli.phar download) —
  `postinstall` retries it on every `bun install`.
