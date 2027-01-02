# Project mechanics — iWorks License Gate

> Loading flow, data model, APIs, assets, translations, options framework,
> dependencies, general conventions.
> Read only when the task involves these areas.

## Overview

A **license server** plugin in the iWorks style. Customers buy licenses
through WP Simple Pay (Stripe) forms; the plugin creates a WordPress account
and a license key (`IWL-XXXXX-XXXXX-XXXXX`), emails the key, and lets the
customer's sites activate against a REST API. Connected sites receive
license-gated plugin updates streamed from a directory **outside the document
root**. The plugin grew out of the iWorks boilerplate — the boilerplate post
types were removed in 1.1.0.

Source files contain **literal placeholders** (`PLUGIN_VERSION`,
`PLUGIN_TAGLINE`, `PLUGIN_TILL_YEAR`, `BUILDTIMESTAMP`, …) — they are replaced
by the bun bundler at build time (see `build.md`), never in the source. The
version lives only in `package.json`.

## Directory structure

```
/
├── iworks-license-gate.php   # Plugin bootstrap (header, constants, options fn)
├── etc/
│   └── options.php             # Options page configuration (iworks_options format)
├── includes/
│   └── iworks/
│       ├── class-iworks-iworks-license-gate-base.php      # Base class
│       ├── class-iworks-iworks-license-gate.php           # Main plugin class
│       ├── iworks-license-gate/                           # Feature classes
│       │   ├── class-iworks-iworks-license-gate-licenses.php
│       │   ├── class-iworks-iworks-license-gate-db.php
│       │   ├── class-iworks-iworks-license-gate-api.php
│       │   ├── class-iworks-iworks-license-gate-update-server.php
│       │   ├── integrations/
│       │   │   └── class-iworks-iworks-license-gate-integrations-simpay.php
│       │   ├── class-iworks-iworks-license-gate-accounts.php
│       │   ├── class-iworks-iworks-license-gate-portal.php
│       │   ├── class-iworks-iworks-license-gate-cron.php
│       │   ├── class-iworks-iworks-license-gate-wp-admin.php
│       │   └── class-iworks-iworks-license-gate-github.php
│       ├── options/              # Vendored iworks options framework (own git repo)
├── assets/
│   ├── sass/admin/               # Admin SCSS sources
│   ├── sass/frontend/portal.scss # Portal styles (compiled into frontend bundle)
│   ├── scripts/src/admin/        # Admin JS sources
│   └── scripts/src/frontend/     # Frontend JS sources (may not exist yet)
├── languages/                    # iworks-license-gate.pot (+ .po/.mo built)
├── tests/php/                    # PHPUnit (phpunit.xml, bootstrap.php)
├── bundler/                      # Bun build system — see build.md
├── package.json                  # Version + release metadata (single source of truth)
└── README.md                     # Product + developer readme (no wp.org readme.txt)
```

## Loading flow

1. WordPress loads `iworks-license-gate.php` (textdomain `iworks-license-gate`):
    - defines `IWORKS_IWORKS_LICENSE_GATE_VERSION` (`'PLUGIN_VERSION'`) and
      `IWORKS_IWORKS_LICENSE_GATE_PREFIX` (`'iworks_iworks-license-gate_'`);
    - requires the main class (guarded by `class_exists`), `etc/options.php`,
      and the vendored `iworks_options` class;
    - defines `iworks_iworks_license_gate_get_options()` and instantiates
      `iworks_iworks_license_gate`, registering activation/deactivation hooks.
2. `iworks_iworks_license_gate::__construct()` loads feature classes from
   `includes/iworks/iworks-license-gate/` with the `is_file()` + `include_once`
    - `new` pattern: `licenses` (which creates the shared `db` instance), `api`,
      `update-server`, `simpay`, `accounts`, `portal`, `cron`; `wp-admin` only
      when `is_admin()`.
3. Frontend CSS (`assets/styles/iworks-license-gate-frontend{dev}.css`) is
   enqueued on non-admin requests in `action_init_settings()`.

## Data model (custom tables, installed via dbDelta)

| Table                             | Key columns                                                                                                                                                                                                    |
| --------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `iworks_license_gate_products`    | slug (unique), name, type (`plugin/theme`), changelog_url, changelog (cache) — package path computed as `<storage>/<type>/<slug>-<version>.zip` (version from published `product_versions` rows), never stored |
| `iworks_license_gate_licenses`    | license_key (unique, plain text), status (`active/expired/revoked/disabled`), product_id, user_id, owner_email, expiry_date, subscription_id, payment_reference, reminders_sent                                |
| `iworks_license_gate_activations` | license_id, site_url (normalized host+path), token (unique), status, last_check                                                                                                                                |

- Keys: `IWL-XXXXX-XXXXX-XXXXX`, charset `A-HJ-NP-Z2-9` (32 chars), 75-bit
  entropy, generated with `random_int`. Stored plain by design (admin can
  re-display and resend keys).
- Site normalization strips scheme/`www`/trailing slash; re-activating a
  deactivated site reuses its activation row and token.
- Access the tables via `iworks_iworks_license_gate_licenses::get_db()->get_table( 'key' )`
  and always `$wpdb->prepare()` — table names interpolated only with the
  hardcoded `get_table()` values (add the `phpcs:ignore WordPress.DB.PreparedSQL`
  comment where phpcs requires it).

## License lifecycle

1. **Purchase** (WP Simple Pay webhook) → account created/attached (email is
   the join key) → license created (validity/max activations from options or
   product) → key emailed.
2. **Subscription**: renewal invoice → expiry extended from
   `max( now, current expiry )`; cancellation/expiry → daily cron flips status.
3. **Activation**: client site calls `POST /iworks-license-gate/v1/activate`
   with key + site URL → instance token; `/check` revalidates (heartbeat
   updates `last_check`); `/deactivate` frees the slot.
4. **Updates**: client requests `/update/<slug>/<key>/<site-url>` (or
   `?update=&key=&site-url=`) → JSON info (`?info=1` / `Accept: application/json`)
   or the ZIP streamed by PHP from the storage dir outside the doc root.
   The request doubles as a heartbeat. Auto-updates use the REST
   `GET /download` route (key + site + slug, same authz) via the client's
   `download_url()`. **Free-flavor products need no key**: the server
   streams without any license, and the client skips the site-mismatch
   suppression when the `/version` answer carries `flavor: "free"`.
5. **Reminders**: daily cron emails at `renewal_reminder_days` before expiry
   (default `14`; CSV list for a sequence; deduplicated via `reminders_sent`).
6. **Accounts**: confirmation link `/?iwlg-confirm=<token>`; reminders at
   `confirm_reminder_days` (default `7`); unconfirmed accounts deleted after
   `confirm_delete_days` (default `14`) — licenses survive and re-attach by
   email if the account is recreated.

## Client library storage

The embedded client library (`assets/license-gate-client/`) keeps all its
data in one option per product: `iwl_<slug>` (autoload off), an array with
`key` (license key), `license` (last `/license` response + `checked_at`)
and `update` (last `/version` response + `checked_at`). Sites with the
legacy separate options (`iworks_license_gate_client_key_{slug}` /
`…_status_{slug}`) are migrated on the fly; the old options are removed
after the first write.

The client also sends a **monthly anonymous usage ping** to
`POST /usage` on the license server — **opt-in only**: disabled by
default, the host plugin enables it via
`iworks/license-gate-client/usage_send` (`( $enabled, $plugin_slug )`,
must return exactly `true`). The payload (no personal data, no
license key — the ping runs before the key early-return so keyless
pro installs report too): a random install UUID (option
`usage_install_id`, generated fresh, never derived), `product`
(slug), `site_url` (the site's home URL — the only site-identifying
field), `client_version`, `wp_version`, `php_version`, `multisite`,
and publish-status counts per public post type (`post_types`,
built-ins included, max 20 types), plus the installed plugins
(`plugins`, slug → {name, version, status} map:
active/inactive/network-active/must-use, max 200 — product
metadata only, no authors/descriptions/paths). The client assembles the whole payload: host plugins
adjust it via `iworks/license-gate-client/usage_data`
(`( array $payload, $slug )` — receives the full payload, may change
`post_types`/`plugins` and add dimensions; anything outside the
reserved keys becomes the `custom` dimension block, scalars only,
max 10 × 64 chars). The server only receives: it sanitizes and
stores what the client sent, adds nothing.
Fires lazily from the weekly cron check when ≥30 days since the last
accepted ping (`usage_last_ping`). Free builds never contain the
ping code at all (build-time exclusion).

## External surfaces

- **REST** (`iworks-license-gate/v1`): `POST /activate` (key, site_url),
  `POST /check` (token), `POST /deactivate` (token). Rate-limited
  (transient-based, 60/key/hour). Status codes: 403 invalid/expired, 404
  unknown, 429 rate limit, 500 db failure. Plus the anonymous
  `POST /usage` ping (see Client library storage) — validation is the
  permission, 29-day throttle, no rate-limit transient.
- **Update endpoint** (front controller on `template_redirect`): rewrite
  `update/<slug>/<key>/<site-url>` (flushed on activation) plus the
  query-string form. Products' ZIPs live outside the doc root at
  `<storage>/<type>/<slug>-<version>.zip` (type dir must exist; the handler
  confines the path with `realpath()` against the configured storage dir).
  Info JSON includes `type` and the cached changelog.
- **Changelog**: fetched on product save and refreshed by the daily cron for
  products with a `changelog_url` (GitHub blob URLs normalized to raw;
  failures keep the previous cached changelog). No remote calls on update
  requests.
- **WP Simple Pay hooks**: `simpay_webhook_payment_intent_succeeded`,
  `simpay_webhook_subscription_created`,
  `simpay_webhook_invoice_payment_succeeded`. Product mapping via Stripe
  metadata `license_product` or filter `iworks-license-gate/simpay/product_id`.
- **Cron**: hourly/twicedaily/daily/weekly scheduled events firing
  `iworks-license-gate/cron/{interval}/run`; daily maintenance on priority 5
  (expiry, reminders, changelog refresh) plus the daily Frankfurter
  currency-rates refresh (base PLN, EUR + USD, stored in the
  `iworks_license_gate_currency_rates` option; rates class exposes
  `get_rates()`).
- **Portal shortcode**: `[license-gate-portal]` (WP login gate; nonce +
  ownership checks on all actions).
- **Privacy**: exporter + eraser registered under `iworks-license-gate` —
  licenses with billing data are retained (legal hold) but anonymized
  (`anonymized@anonymized.invalid`, user link removed); licenses without
  billing data are deleted with their activations.

## Options layer (etc/options.php + iworks_options)

- Single options page, now a **submenu under the License Gate menu**
  (`'menu' => 'submenu'`, `'parent' => 'iworks-license-gate'`), `use_tabs`.
- Field shape: `name`, `type`, `th`, `description`, `sanitize_callback`,
  `default`, `since`; extensible via the `iworks-license-gate/etc/config/options`
  filter (plus `.../metaboxes`, `.../pages`).
- Read values with the base-class helper `get_option_value( $name )`
  (prefix + default fallback) — never raw `get_option()` in feature classes.
- Groups (1.3.0): General (mode — radio development/test/production, default
  development; validity days, storage path), Users (create account, portal
  allow registration — both switch-button checkboxes), Pages (customer
  portal page — page selector), Stripe (WP Simple Pay — info-only
  integration status, no stored options), Email Messages (subheadings:
  Renewal reminders, Account confirmation, Key delivery email; days CSVs +
  subject/body templates). Template
  placeholders: `{key}`, `{email}`, `{expiry}`, `{days}`, `{site_name}`,
  `{portal_url}`, `{confirm_url}`. The settings submenu is labelled
  "Settings" (`menu_title`). Page-selector options use `options` (not
  `extra_options` — that path re-indexes numeric keys via `array_merge`).
  Radio `options` values must be arrays with a `label` key (plain strings
  fatally break `iworks_options` rendering). The mode radio uses the
  main-class sanitizer `iworks_iworks_license_gate::sanitize_mode()`.
  Checkboxes rendered as yes/no sliders use `'classes' => array(
'switch-button' )` — the iWorks options class' jQuery switch-button
  (convention from dev-fleet/etc/options.php).
- When mode is development/test, administrators see a vivid badge in the
  admin bar (both front and admin) linking to the settings page
  (`admin_bar_mode_notice()`); production stays silent. Portal registration
  renders an info note instead of the register form when
  `create_account` is off (the register POST handler also refuses to run).

## Assets layer

- **CSS**: `assets/sass/admin/*.scss` → `assets/styles/admin/` → concat
  `{name}-admin.css`; `assets/sass/frontend/*.scss` (portal) →
  `assets/styles/frontend/` → concat `{name}-frontend.css`; clean-css → `.min.css`.
- **JS**: `assets/scripts/src/{admin,frontend}/*.js` → concat → terser
  `.min.js` (frontend sources dir may be banner-only).
- **Enqueue**: admin CSS via `admin_enqueue_scripts` (priority 0); frontend
  CSS via `action_init_settings()` (non-admin only).
- Compiled files are **gitignored** — edit sources and rebuild.

## Translations (i18n)

- Textdomain: `iworks-license-gate`; `languages/iworks-license-gate.pot`.
- `bun run make-pot` updates the `.pot` and every existing `.po`;
  `.mo` compiled in `bun run build`. All user-facing strings in
  feature classes use the textdomain with translators comments where needed.

## GitHub self-updater

`class-iworks-iworks-license-gate-github.php` — updates **this plugin** from
the GitHub repository (`iworks/iworks-license-gate`). Standalone; excluded
from the wp.org ZIP. Distinct from the update **server** (which serves
_managed products_ to customer sites).

## PHP dependencies

- No Composer. Requires (from `package.json`): WordPress ≥ 6.0, PHP ≥ 8.1.
- Vendored framework lives in `includes/iworks/options/` (`iworks_options`).
  It is a separate git repo — treat it as vendor code.

## Coding standards (WPCS)

- Config: `phpcs.xml.dist` (WordPress standard). Run: `bun run check`
  (phpcs from PATH or `~/.config/composer/vendor/bin/phpcs`).
- Scope: plugin's own PHP only — vendored `includes/iworks/options/` +
  `includes/iworks/options/`, `tests/`, `release/`, `node_modules/` are excluded.
- Waived sniffs (project conventions, do not "fix"):
  `PEAR.NamingConventions.ValidClassName` (iWorks lowercase `iworks_*` names),
  `WordPress.WP.CapitalPDangit`, `WordPress.NamingConventions.ValidHookName`
  (hyphenated iWorks hook API), part of `Squiz.Commenting` (see ruleset).
- Hard requirements (never regress): `WordPress.Security.EscapeOutput`,
  `WordPress.Security.NonceVerification`, `WordPress.WP.I18n` translators
  comments, strict comparisons.
- Direct DB queries are expected in the license/db layers — silence
  `WordPress.DB.DirectDatabaseQuery` and `WordPress.DB.PreparedSQL` with
  inline `phpcs:ignore` comments at the query line, as the existing code does.
- Known remaining debt: Squiz.Commenting style items and the lowercase
  "iWorks …" file-header docblocks — tracked, low priority.

## Tests

- PHPUnit in `tests/php/` (`phpunit.xml`, `bootstrap.php`), run via
  `bun run test`. Needs a WordPress test environment.
- Manual end-to-end verification with wp-cli (activate plugin, drive the
  licenses service, dispatch REST requests, invoke the update handler) is the
  current integration check — see the classes doc for the service entry points.

## General conventions

- Formatting: tabs for PHP/JS/SCSS, 4 spaces for YAML, LF, final newline
  (`.editorconfig`); WordPress-style docblocks everywhere.
- Every PHP file: `defined( 'ABSPATH' ) || exit;` plus a
  `if ( class_exists( ... ) ) { return; }` guard.
- File naming: kebab-case, `class-iworks-iworks-license-gate-{name}.php`;
  class names: `iworks_iworks_license_gate_{name}` (snake_case, lowercase).
- Hooks and options: `iworks-license-gate/...` or `iworks_iworks_license_gate_...`.
- Security invariants (do not weaken): keys/tokens from CSPRNG only
  (`random_int` / `wp_generate_password`); all admin form handlers via
  `admin-post.php` with nonce + `current_user_can`; portal actions verify
  ownership; storage paths confined by `realpath()` to the configured dir.
- Scratch files live in `.opencode/tmp/` — never outside the project.
  Gitignored; delete them when the task is done.

## Known pitfalls (do not fix without approval)

- Source placeholders (`PLUGIN_VERSION`, `2026`, `BUILDTIMESTAMP`, …) are
  intentional — do not replace them with real values in the repo.
- Do **not** add `db` to the main-class loading loop — `licenses` creates the
  db instance; loading it twice re-runs its constructor hooks.
- `iworks-license-gate.php` must stay inactive-safe: the update server's
  rewrite rule is only flushed on activation
  (`iworks/iworks-license-gate/register_activation_hook`).
- The dev environment (`disable-emails-mu.php`) stubs `wp_mail` — email flows
  cannot be verified by content there, only by hooking `pre_wp_mail` or
  observing `wp_mail` return values.
- `get_stub_data()` still reports boilerplate metadata (published/version/
  github) — used by the plugin row meta.
