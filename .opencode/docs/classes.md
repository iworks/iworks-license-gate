# Classes — iWorks License Gate

> Reference for work on PHP classes: base class, main class, feature classes,
> and the vendored iworks frameworks.
> Read only when the task involves these areas.

## What the plugin is

A **license server**: it sells (via WP Simple Pay), stores and manages license
keys, lets customer sites activate/deactivate against a REST API, and serves
license-gated plugin updates from a directory outside the document root.

```
iworks_iworks_license_gate_base                         (abstract-ish foundation)
├── iworks_iworks_license_gate                          (main class, bootstrap)
├── iworks_iworks_license_gate_licenses                 (core license service)
│   └── owns an iworks_iworks_license_gate_db instance
├── iworks_iworks_license_gate_db                       (schema + table names)
├── iworks_iworks_license_gate_api                      (REST: activate/check/deactivate)
├── iworks_iworks_license_gate_update_server            (/update/ endpoint, ZIP streaming)
├── iworks_iworks_license_gate_integrations_simpay      (WP Simple Pay integration)
├── iworks_iworks_license_gate_accounts                 (email confirmation + cleanup)
├── iworks_iworks_license_gate_portal                   (portal on the configured page; no shortcode)
├── iworks_iworks_license_gate_cron                     (schedules + daily jobs)
├── iworks_iworks_license_gate_wp_admin                 (admin menu, list tables, forms)
└── iworks_iworks_license_gate_privacy                  (GDPR exporters / erasers)
iworks_iworks_license_gate_github                       (standalone self-updater)
```

The old boilerplate post types (featured, hero, opinion, testimonial, project,
publication, person, faq, post, page) and the `posttypes` loader were removed
in 1.1.0 together with `assets/templates/`.

## Base class (class-iworks-iworks-license-gate-base.php)

`iworks_iworks_license_gate_base` — shared properties and helpers; all plugin
classes extend it (except the `github` updater).

Properties (constructor-filled):

- `$debug` — `WP_DEBUG` or `IWORKS_DEV_MODE`; `$dev` — `''` in debug, otherwise `'.min'`.
- `$eol` — `PHP_EOL` in debug, otherwise `''`.
- `$base` (`__DIR__` of includes/iworks), `$dir` (plugin directory name),
  `$url` (plugin URL), `$plugin_file`, `$plugin_file_path`.
- `$includes_directory` — `includes/iworks/iworks-license-gate/` (feature classes dir).
- `$version` — literal `'PLUGIN_VERSION.BUILDTIMESTAMP'` (replaced at build).
- `$meta_prefix` `'_iw'`; `$capability` `manage_options`; `$options` (lazy `iworks_options`).

Methods:

- `get_version( $file )` — version; with `IWORKS_DEV_MODE` returns an md5 for cache busting.
- `get_meta_name( $name )` / `get_post_meta( $post_id, $meta_key )` — prefixed meta.
- `get_option_value( $name )` — reads `get_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . $name )`
  with the default from `etc/options.php` (added 1.1.0).
- `check_option_object()` — lazily creates `$this->options`.
- `html_title( $text )`, `print_table_body( $post_id, $fields )` — admin helpers.
- `simple_history_logger_helper( $message, $data, $level )` — logs via the
  Simple History plugin when active (levels: debug / warning / notice).

## Main class (class-iworks-iworks-license-gate.php)

`iworks_iworks_license_gate extends iworks_iworks_license_gate_base` —
instantiated once in `iworks-license-gate.php`.

- `__construct()` — parent setup, sets `$version = 'PLUGIN_VERSION'`, registers
  `init` → `action_init_settings()`, then loads feature classes with the
  **canonical loading pattern**:

    ```php
    $filename = $this->includes_directory . '/class-iworks-iworks-license-gate-{name}.php';
    if ( is_file( $filename ) ) {
        include_once $filename;
        new iworks_iworks_license_gate_{name}();
    }
    ```

    Loads: `licenses` (which creates the `db` instance itself), `api`,
    `update-server`, `integrations/class-iworks-iworks-license-gate-integrations-simpay.php`,
    `integrations/class-iworks-iworks-license-gate-integrations-debug-bar.php`,
    `accounts`, `portal`, `cron`, `privacy`, `block`;
    `wp-admin` only
    inside `is_admin()`. Do **not** add `db` to the list — `licenses`
    instantiates it; a second `new iworks_iworks_license_gate_db()` is harmless
    (class guard + idempotent constructor) but redundant.

- `action_init_settings()` — on `init`: non-admin only, enqueues
  `assets/styles/iworks-license-gate-frontend{dev}.css`.
- `register_post_types()` — on `init` (both frontend and admin). Registers
  CPT `iworks_lg_product` ("Product Descriptions"): public, publicly
  queryable, searchable, rewrite slug `product` (`/product/<post_name>/`),
  `show_in_menu` → License Gate, block editor (`show_in_rest`), supports
  title/editor/excerpt/thumbnail/revisions. Products link to it via
  `products.post_id` (see db class). Slug is shortened because
  `wp_posts.post_type` is varchar(20).
- `filter_the_content()` — priority 20, singular `iworks_lg_product` only.
  Looks up the product attached to the post
  (`get_product_by_description_post()`) and appends the attached WP Simple
  Pay payment form (`[simpay id="…"]`, when the form is published and the
  shortcode exists). Filter: `iworks-license-gate/product/payment-form`.
- `register_activation_hook()` — options `activate()` +
  `do_action( 'iworks/iworks-license-gate/register_activation_hook' )`
  (the db class hooks `db_install()` there; the update server flushes rewrites).
- `register_deactivation_hook()` — options `deactivate()` + the matching action.

## Feature classes (includes/iworks/iworks-license-gate/)

Every file: `defined( 'ABSPATH' ) || exit;` + `class_exists` guard +
`require_once` of the base class (included directly, not autoloaded).

### class-iworks-iworks-license-gate-db.php

Schema + table registry. `$table_names` map (unprefixed names):

Tables are **registered on the `$wpdb` object** —
`register_tables()` (public, hooked on `init` at priority 0 and also
called directly in the constructor so early requests work) sets
`$wpdb->iworks_license_gate_{name}`. Reference tables in queries as
`{$wpdb->iworks_license_gate_products}` or the `%i` placeholder —
never `get_table()` concatenation.

- `products` → `iworks_license_gate_products` — slug (unique), name, version,
  type (`plugin|theme`, selects the package subdirectory), changelog_url
  (remote CHANGELOG source), changelog (markdown cache), `post_id` (DB v6:
  the attached description post — CPT `iworks_lg_product` (public,
  searchable, `/product/<post_name>/`), block-editor
  content; one description per product, the product form lists only
  unattached posts plus its own), `simpay_form_id` (DB v7: the attached
  WP Simple Pay payment form — post type `simple-pay`, one form per
  product; used to resolve the product from `metadata.simpay_form_id`
  in payments, see the simpay class), `logo_id` (DB v26: media library
  attachment ID set on the product form — leads the JSON-LD `image`
  array and the OG image), `screenshots` (DB v26: JSON array of media
  library attachment IDs, repeatable field on the product form; the
  rest of the JSON-LD `image` array), `prices` (DB v27: JSON array of
  `{amount, currency}` rows — repeatable "Price" rows on the product
  form, used by the JSON-LD offers with precedence over the payment
  form), `unique_key` (DB v8: 32-char random
  string, generated on first insert only, never shown in the GUI, UNIQUE
  index; sent to Stripe as `metadata.<prefix>plugin_key` — see the simpay
  class), timestamps. The
  package path is **not stored** — it is computed as
  `<storage>/<type>/<slug>-<version>.zip` (see below).
- `licenses` → `iworks_license_gate_licenses` — license_key (unique, plain),
  status (`active|expired|revoked|disabled`), product_id, user_id, owner_email,
  expiry_date, subscription_id, payment_reference,
  origin (`purchase` default | `collaborator`, DB v24),
  reminders_sent (CSV of day-thresholds already emailed), timestamps.
- `activations` → `iworks_license_gate_activations` — license_id, site_url
  (normalized host+path), token (unique), status, last_check, timestamps. Kept
  as the **per-license token store for the update API**; the portal syncs it
  whenever a connector is created/removed.
- `sites` → `iworks_license_gate_sites` — standalone websites registered by
  portal users: site_url (unique per user, no trailing slash), title (fetched
  from the remote page `<title>`), user_id, token, status
  (`active|unverified`), last_check, timestamps.
- `license_sites` → `iworks_license_gate_license_sites` — **connector**
  subscription ↔ site (UNIQUE `license_id`, KEY `site_id`): one site per
  subscription, but a user can have any number of sites, including
  unconnected ones.
- `download_log` → `iworks_license_gate_download_log` (DB v21) — one row
  per served package: `product_id`, `version`, `flavor`, `wp_version`,
  `php_version`, `locale`, `ip`, `license_id` (0 for free downloads),
  `user_agent`, `request_data` (allowlisted `$_GET` JSON; the license key
  is stripped), `created_at` (GMT). Written by
  `log_download()` from `serve_package()` and from the REST
  `/version` and `/download` routes; `wp_version` comes from the
  client's `wp` query param (client lib `env_params()`), with a
  fallback parsing `WordPress/<version>` from the user agent for
  clients deployed before the param existed; queried by
  `get_download_logs()` / `count_download_logs()`.

`get_table( $key )` returns the prefixed name; `register_tables()` sets
`$wpdb->{name}`. `db_install()` runs dbDelta on version bump (option
`iworks_lg_db_version`); when the stored version is behind, the install
is deferred to `init` — migrations call pluggable functions
(`get_user_by`), which do not exist while plugins load. Every option
and transient the plugin stores in the options table uses the
`iworks_lg_` prefix (settings via `IWORKS_IWORKS_LICENSE_GATE_PREFIX`;
db version `iworks_lg_db_version`; rate-limit transients
`_transient_iworks_lg_rate_*`); `drop_tables()` on the uninstall hook.

### class-iworks-iworks-license-gate-licenses.php

Core service; used by api, update-server, simpay, portal, wp-admin, cron.
Key facts:

- Key format `IWL-XXXXX-XXXXX-XXXXX`, charset `A-Z` minus `I,O` plus `2-9`
  (32 chars), generated with `random_int` (CSPRNG) — 75 bits, 0 collisions in
  100k-sample tests. Uniqueness enforced by a DB check loop + UNIQUE index.
- `normalize_site()` strips scheme/`www`/trailing slash so subdirectory
  installs of a registered domain match.
- `activate_site()` re-activates a previously deactivated site on its old
  token; unlimited activations; registered_at (first registration) and
  registered_data (JSON: ip, browser, metadata) captured from the request;
  registration rules: a license with empty registered_at/site_url can be
  attached to any site; a bound license accepts registration only for the
  same site (scheme and www prefix ignored) — anything else answers
  `license-in-use` (409); a registered activation blocks other sites too.
- `renew_license()` extends from `max( now, current expiry )` and clears
  `reminders_sent`; `extend_license( $subscription_id )` is the subscription
  variant.
- `expire_overdue()`, `get_licenses_for_reminder( $days )`,
  `mark_reminder_sent()` — consumed by cron.
- `save_product()` validates `file_path` via `validate_storage_path()`
  (realpath must be inside the configured storage dir).
- `save_product_version()` validates the version with an anchored
  `^\d+\.\d+\.\d+(\.\d+)*$` (no traversal sequences in the package
  filename) and the publish date as strict `Y-m-d` (empty allowed for
  drafts, stored as NULL). Junk status/price-type values fall back to
  `published`/`paid`. `get_product_file_path()` additionally rejects
  any version carrying characters outside `[A-Za-z0-9._-]`, so a
  hostile DB value cannot escape the type directory.
- Slug rules in `save_product()`: a slug is lower case letters, digits,
  dashes and underscores only (`^[a-z0-9_-]+$`). An invalid slug is
  rejected with `iworks-license-gate/invalid-slug`, never silently
  rewritten; an empty slug falls back to `generate_slug()` from the
  name (runs of non-alphanumerics collapse to one dash, trimmed).
- `STATUSES` constant; `PRODUCT_TYPES` constant (`plugin`, `theme`) — product
  type is validated against it in `save_product()`.
- `FLAVORS` constant (`paid`, `free`) — product flavor, `paid` is the
  default. Stored in the products table `flavor` column (db version 18);
  validated in `save_product()` against `iworks-license-gate/invalid-flavor`;
  chosen with radios on the product form. A **free** flavor product skips
  the license gate everywhere: the public `/plugin` and `/version`
  endpoints answer its flavor, the update rewrite serves info + package
  without a key (keyless `?update=<slug>` download URL in info mode) and
  REST `/download` streams without key/site.
- `has_free` flag (products table, db version 19) — a **paid** product may
  also publish a free version (a published product-version with
  `price_type='free'`). Checkbox on the product form (paid only, toggled
  by the flavor radios). When the license gate fails for such a product,
  the update rewrite and REST `/download` fall back to the latest
  published free version's package; without a free version the usual
  error stands. The public `/plugin` and `/version` endpoints answer
  `has_free`, and the client skips the site-mismatch suppression when it
  is set.
- `name_free` display name (products table, db version 25) — optional,
  editable on the product form ("Free flavor name"); shown on portal
  download rows for **free-flavor** rows and free packages (e.g. "Omnibus"
  when the product name is "Omnibus Pro"). Empty → the product name is
  used.
- Package-discovered fields (products table, db version 20):
  `description`, `author`, `requires` (WP), `requires_php`.
  `discover_package_data()` parses the standard plugin headers from the
  package ZIP's main file (`Plugin Name:` carrier, ≤20 PHP files
  scanned) and fills **only empty** fields — manual edits win. Triggered
  on the public `/plugin` request when fields are missing and by the
  daily changelog-refresh cron. Editable on the product form; exposed by
  `/plugin` when non-empty.
- `get_product_file_path( $product )` — computes and confines the package path
  `<storage>/<type>/<slug>/<flavor>/<slug>.<version>.zip` (type = product type,
  flavor = product flavor):
  the product directory is created on demand (`wp_mkdir_p`), `realpath()`
  checked inside the storage dir, the filename is appended lexically (the ZIP
  may not exist yet; the update server checks `is_file()` on serve).
- `get_latest_published_version( $product_id, $price_type = '' )` — newest
  published version row, optionally restricted to a version `price_type`
  ('free' / 'paid'); each variant cached in its own transient.
- `normalize_changelog_url()` — converts GitHub blob URLs to
  raw.githubusercontent.com; `fetch_changelog()` — `wp_safe_remote_get`,
  5s timeout, response-code check; `refresh_changelogs()` — daily cron refresh
  for all products with a changelog URL (failures keep the cached changelog).
  `save_product()` fetches immediately on save and stores the normalized URL.
- `sanitize_changelog()` — the only changelog write path (save, fetched
  override, `update_product()`): strips all HTML (script/style blocks
  including their content) and normalizes as textarea text; the changelog
  is markdown and stores no HTML.
- `import_versions_from_changelog( $product_id )` — parses version headings
  ("1.2.3 (2024-01-02)", "1.2.3 - 2024-01-02", "[1.2.3] - 2024-01-02").
  A placeholder date (`2026-xx-xx` or `2026-01-xx`) imports the version as
  a draft with a NULL publish date, so it is not served until published.
- `is_valid_nip()` / `ajax_fetch_vat()` — Polish NIP checksum validation and
  the MF VAT white-list lookup for the Billing Data form (pl_PL only).
  Rate-limited: 20 lookups per user + NIP per hour.
- `get_available_description_posts( $exclude_product_id )` — description
  posts (CPT `iworks_lg_product`) not attached to any product; consumed by
  the product form's Description select.
- `get_available_payment_forms( $exclude_product_id )` — WP Simple Pay
  payment forms (post type `simple-pay`) not attached to any product;
  consumed by the product form's Payment Form select.
- `get_product_by_payment_form( $form_id )` — product ID attached to a
  WP Simple Pay form (0 when unmapped); used by the simpay class.
- `get_product_by_description_post( $post_id )` — product row attached to
  a description post; used by the main class's `the_content` filter.
- `get_product_by_unique_key( $key )` — product row by its 32-char
  unique key; used for `plugin_key` metadata matching.
- `find_renewable_license( $user_id, $email, $product_id )` — newest
  active license the buyer holds for a product; renewal detection for
  the payment hooks.
- `find_license_by_payment_reference( $reference )` /
  `find_license_by_subscription_id( $subscription_id )` — webhook
  idempotency: a reference or subscription that already issued or
  extended a license marks the event as a re-delivery.
- `get_db()` exposes the db instance.

### class-iworks-iworks-license-gate-api.php

REST namespace `iworks-license-gate/v1`:
`POST /activate` (key + site_url), `POST /check` (token), `POST /deactivate`
(token). Public GET endpoints (no license required, rate-limited, drafts never
exposed, unknown slug → generic 404, missing slug → 400): `GET /version`
(latest published version; optional `key` — a valid key lifts the
free-version cap) and `GET /plugin` (full public data: slug, name,
type, version, last_update, homepage, changelog_url, download_url,
changelog — the `version` and keyless `?update=<slug>` `download_url`
reflect what an anonymous visitor can obtain: everything for a free
flavor product, only the free version for a paid product with
`has_free`; a plain paid product exposes no `download_url`). Both
serve `changelog`; `/version` also logs an `update` row in
`download_log` for the Statistics page (same 60-second per-client
dedup as `/download`; the key is never stored)
as only the current version's section, extracted by
`get_changelog_section()` (heading `X.Y.Z - date` / `X.Y.Z (date)`,
body until the next heading of the same or higher level); the key is
omitted when the changelog has no section for that version.
`POST /license` checks a license by key (+ optional `site_url`):
answers `valid`/`expired` ("yes"/"no"; expired keys keep
`valid: "yes"`). When the checked site differs from the license
binding (and has no active activation), a valid key answers with
`site_mismatch: "yes"`; the response then hides the bound domain
(`license.site_url` is empty) and the flat expiry/product data. A
correct check also returns the full license data
in the `license` object: `license_key`, `status`, `expiry_date`,
`site_url`, `registered_at`, `created_at`, `product`
(slug/name/type or null); internal fields (payment reference,
subscription id, reminders, user id) are never exposed. Flat
`expiry_date` and `product` are added only when `site_url` matches
the activated site (`normalize_site()`, so the `www.` prefix is
ignored). A correct check from a site also binds it: when the
license has no `site_url`, the first checking site claims the
license (`licenses.site_url`) and is registered in the sites table,
attached to the license owner's user id when set (an existing site
row gets the owner only when it has none); later sites only
register in the sites table. Unknown key → generic 404. Transient-based rate limiting
(60 req/key/hour). Error mapping:
`unknown*` → 404, `db-insert` → 500, else 403, rate limit → 429.
`GET /download` (key + site + slug): license-gated package
download. Serves the ZIP only when the key is active and unexpired, the
license covers the product (`product_id` match, filterable) and
and the site matches the license binding (`normalize_site()`, so
scheme and `www.` prefix are ignored) or an active activation of
that license; everything else fails closed with a generic 403
(unknown slug → 404, no package → 404). The response never reveals
whether the package exists for unauthorized callers.

### class-iworks-iworks-license-gate-update-server.php

Serves update info and packages:

- Rewrite `^update/([^/]+)/([^/]+)/([^/]+)/?$` → query vars `iwlg_update`,
  `iwlg_key`, `iwlg_site`; plus the query-string form `?update=&key=&site-url=`.
  Handled on `template_redirect`.
- JSON info mode (`Accept: application/json` or `?info=1`): name, slug,
  version, changelog, download_url.
- Otherwise streams the product ZIP via PHP (chunked `fread`, `Content-Type:
application/zip`) from the configured storage dir **outside the document
  root**; the license key + active status is the access control. The site
  is **required** for paid products (same rule as REST `/download`: a bare
  key never fetches a paid package) and must match the license binding or
  an active activation, otherwise the request answers 403
  (`This site is not registered on this license.` / `Invalid license key
or site.`) before info or package mode. Streaming
  itself lives in `licenses::stream_package()`, shared with the REST
  `GET /download` route. Failures → JSON error with 403/404/429/500.
  Info mode (`?info=1` / `Accept: application/json`) serves the latest
  published version from `get_latest_published_version()` (version +
  publish_date) and the changelog section for that version; with no
  published version it answers 404.
- Also updates the activation's `last_check` (heartbeat) when the site matches.
- Filter `iworks-license-gate/update/license_covers_product` (default:
  license's `product_id` must match the product, via
  `licenses::license_covers_product()`) — return true to allow any
  active license to download any managed plugin; applied on both the
  update rewrite and REST `/download`.

### integrations/class-iworks-iworks-license-gate-integrations-debug-bar.php

Debug Bar panel "iWorks Licenses" (loads only when Debug Bar is
active — the file bails out when the `Debug_Bar_Panel` class is
missing, and the main loader now instantiates a file's class only
when it exists). Panel (managers only, `manage_options`):

- one block per raw option: the main `iworks_license_gate` option
  plus every client-library option (`iwl_*`, one per product),
- each block is a key-value table; nested arrays are flattened with
  dot-notation keys, values escaped.

### integrations/class-iworks-iworks-license-gate-integrations-simpay.php

WP Simple Pay (Stripe) integration:

- `simpay_webhook_payment_intent_succeeded` → one-time purchase.
  **Idempotent:** a `payment_reference` that already issued or extended
  a license (`find_license_by_payment_reference()`) is a re-delivered
  Stripe event — it is ignored (logged, existing license returned).
  Otherwise the buyer's newest **active license for the product**
  (`user_id` metadata or email, `find_renewable_license()`) is
  **renewed by one year**; else a **new one-year license**
  (`validity_days = 365`) is created and the key emailed.
  Subscriptions additionally attach `subscription_id` +
  `payment_reference` to the renewed license, so later invoice
  renewals extend the same license.
- `simpay_webhook_subscription_created` → same renewal-first logic as
  one-time (renewal: +1 year, `subscription_id` attached; new buyer:
  one-year license with `subscription_id`). `payment_reference` is
  stamped with `latest_invoice`, so the first invoice event is a no-op.
- `simpay_webhook_invoice_payment_succeeded` → renewal →
  `extend_license()` (by `subscription_id`), then stamps the invoice id
  into `payment_reference` (`find_license_by_subscription_id()`).
  A re-delivered invoice — or the first invoice of a subscription —
  matches the stored reference and is ignored.
- Email from `$object->customer->email` (falls back to metadata/receipt_email).
- Product mapping: the **attached payment form** only
  (`metadata.simpay_form_id` resolved via `products.simpay_form_id`,
  see the licenses class) or the filter
  `iworks-license-gate/simpay/product_id`. Stripe metadata sent by the
  client never names the product directly (`license_product` is not
  read).
- `ensure_user()` honors the `create_account` option: when off, no
  WordPress account is created or promoted (`user_id` 0, license is
  delivered by email only); when on, it creates the account with the
  **Customer** role (`iworks-license-gate/account/role` filter; fires
  `iworks-license-gate/account/created`), promotes existing subscriber/
  awaiting accounts to Customer, then sends the key email
  (template options `key_delivery_subject`/`key_delivery_body`).
- `filter_payment_intent_args()` — tags outgoing payment intents with the
  product's unique key as `metadata.<prefix>plugin_key` (prefix
  `IWORKS_IWORKS_LICENSE_GATE_PREFIX`). Hooked on
  `simpay_get_payment_intent_args_from_payment_form_request` and
  `simpay_get_paymentintent_args_from_payment_form_request` (newer/pro
  versions, `$form->id`) plus `simpay_create_paymentintent_args` fallback
  (older releases — the form is identified by
  `metadata.simpay_form_id`). When a user is logged in, the payment is
  also tagged with `metadata.<prefix>user_id` (guests get none).
  Products without a key or attached form
  are left untouched.
- Settings → **Stripe (WP Simple Pay)** section shows the integration
  status via `iworks_iworks_license_gate_stripe_info()` (etc/options.php):
  plugin-active notice or the list of attached forms → products.

### class-iworks-iworks-license-gate-accounts.php

Email confirmation (meta keys `_iw_license_gate_confirmed/_token/_token_time/
_registered/_reminders/_warned` — the last two now store the `Y-m-d` day the
email was sent):

- `login_redirect()` on the core `login_redirect` filter: after a
  standard wp-login.php login, users without a portal role
  (`ROLE_CUSTOMER` / `ROLE_AWAITING` / `ROLE_COLLABORATOR`) are sent to
  `admin_url()`; portal roles keep the requested redirect.
- `mark_new_account()` on `iworks-license-gate/account/created` → stores
  registration time, sends the confirmation email.
- Accounts with no registration meta (admin-created) count as confirmed.
- **Token storage:** only the HASH of the confirmation token is stored
  (`_token`, plus `_token_time` = issue timestamp). The raw token exists
  only inside the email. `get_confirmation_url()` issues a FRESH token on
  every call (a link cannot be rebuilt from the database; issuing
  invalidates the previous link). Tokens expire after `TOKEN_LIFETIME`
  (7 days); reminders therefore always carry a fresh link.
- Confirmation link: `home_url( '/?iwlg-confirm=<token>' )`, handled on
  `template_redirect`. Verification is per user with `wp_check_password()`
  against the stored hash. Valid
  token → account confirmed (idempotent: re-clicks skip the action/log),
  then redirect to the portal set-password form
  (`/my-account/?iwlg-rp-token=<token>`; the link proves the email, so
  the user picks a password immediately and is signed in after saving).
  The redirect carries the confirmation TOKEN, not a reset key: reset
  keys live in a single mutable activation-key field, so every
  `get_password_reset_key()` call invalidates the previous one — mail
  scanners prefetching the confirmation link would make the human's
  key stale before the page loads. The token is idempotent (all
  prefetches carry the same value), SURVIVES confirmation, and the
  portal validates the set-password POST against it
  (`get_user_by_token()`; the lost-password flow keeps using reset
  keys). The token is deleted when the password is set
  (`clear_confirm_token()` on `after_password_reset`).
  Stale/invalid token → portal with `iwlg-confirm-status=failed` error
  notice (must NOT reuse the `iwlg-confirm` var — it re-triggers the
  handler and loops). Success/failure notices render in both portal views
  (logged-in `render_section()` and `render_logged_out()`).
- Daily cron (`run_daily()`) for unconfirmed accounts (settings in the
  **Users** tab; email texts under **Email Messages → Account confirmation**):
    - **One-time reminder:** a fresh confirmation email after
      `confirm_resend_days` days (default 14, 0 = off; sent once, not
      repeated), deduplicated by the Y-m-d value in `_reminders`.
    - **Deletion warning** at `confirm_delete_days` − 3 days (delete period
        > 4) or − 1 day (period 3–4); **no warning when the period is < 3
        > days**. Deduplicated via `_warned`.
    - **Deletion** after `confirm_delete_days` (default 14, 0 = off): the
      "account deleted" email (`confirm_delete_subject/_body`) is sent
      first, then the account is deleted. Deletion keeps licenses (they
      carry owner_email and re-attach when the account is recreated with
      the same email).

**Roles (1.2.0):** static helpers on the accounts class:

- `ROLE_CUSTOMER` (`iworks_license_gate_customer`, "Customer", caps: `read`) —
  license holders; assigned at purchase and by admin manual license save;
  **never removed** (a customer without an active license is still a customer).
- `ROLE_AWAITING` (`iworks_license_gate_awaiting`, "Awaiting", caps: `read`) —
  default role for portal self-registration (easy users-screen filtering).
- `ROLE_COLLABORATOR` (`iworks_license_gate_collaborator`, "Collaborator",
  caps: `read`) — same portal access as Customer, plus free license
  generation. Assigned by admin (`assign_role` or the users screen). On
  assignment a **static collaborator ID** (random 5-char group from the key
  charset) is minted once into user meta `META_COLLABORATOR_ID`
  (`_iw_license_gate_collaborator_id`) and never changes; unique among
  collaborators. Licenses the collaborator generates in the portal have
  `origin = 'collaborator'` and keys ending with that ID; bought licenses
  are regular. Generated licenses get a one-year default expiry that the
  collaborator can change (`set_license_expiry` action →
  `set_expiry_date()`, future dates only, own collaborator-origin licenses
  only).
- `register_roles()` idempotent; hooked to activation + called lazily in the
  constructor; `unregister_roles()` on uninstall.
- `assign_role( $user_id, $role )` — validates the role, applies only when the
  user's current role is empty, subscriber, awaiting or customer; admins,
  editors etc. are **never downgraded**.
- `iworks-license-gate/account/role` filter (user_id, email) to override the
  assigned role on account creation.

### class-iworks-iworks-license-gate-portal.php

Portal rendered **without a shortcode**: `the_content` filter injects it on
the page selected in Settings → Pages (`portal_page_id`); legacy
`[license-gate-portal]` strings in the page content are stripped. The page
ID is resolved through `get_portal_page_id_translated()` (base class):
under WPML (`wpml_object_id`) or Polylang (`pll_get_post`) it maps to the
translation of the language being served, so translated "My Licenses"
pages get the portal content, permalinks and legacy redirect too — with
fallback to the stored ID when no translation or no multilingual plugin.
When the page is not set, a warning notice shows in the admin panel (skipped on the
plugin's own settings screen, which has an inline notice on the Pages tab):

- Not logged in → `wp_login_form()` inside the portal wrapper (`.portal form[name=loginform]`
  styles in `assets/sass/frontend/portal.scss` follow the active block theme
  via its global-styles custom properties, with static fallbacks), plus a
  **registration form** (`<details>` toggle, option
  `portal_allow_registration`, default on): email-only signup — account
  created without a password, `wp_new_user_notification( 'user' )` sends the
  set-password link, the `iworks-license-gate/account/created` action fires
  (confirmation flow applies). Nonce + 5/hour rate limit (email+IP);
  enumeration-safe (identical "check your email" notice for existing
  addresses); status notices via `?iwlg-register=ok|invalid|busy`; redirect
  always targets the **configured portal page permalink** (option
  `portal_page_id`, referer/homepage only as fallbacks) with the
  `#iwlg-portal` anchor and the panel kept open. New accounts get
  the **Awaiting** role (`iworks-license-gate/account/role` filter).
  The portal login form (marker + nonce via `login_form_bottom`) is
  authenticated in place with `wp_signon()` on init — failed logins return
  to the portal with an inline `?iwlg-login=failed` notice, never to
  wp-login.php.
- **Password reset lives in the portal** (never wp-login.php): a
  "Forgot your password?" `<details>` toggle posts to
  `handle_lost_password()` (nonce `iworks-license-gate-lost`, reuses the
  register rate limit) which calls core `retrieve_password()` and
  redirects with `?iwlg-lost=sent` — the same generic notice for existing
  and unknown addresses (no enumeration). The branded reset email links
  to `/my-account/?iwlg-rp=<key>&login=<login>`; a valid key (checked
  with `check_password_reset_key()`) replaces the whole logged-out view
  with the set-password form (`render_reset_password_form()`), which
  posts to `handle_reset_password()` (nonce, pass1/pass2 match) →
  `reset_password()` + auto-login (`wp_set_auth_cookie` + `wp_login`
  action). Consumed/invalid keys redirect with `?iwlg-lost=invalid`.
- **wp-login.php is redirected to the portal** on `login_init`
  (`redirect_wp_login()`): plain GETs (login, lostpassword, register,
  checkemail) go to the portal, old `?action=rp&key=...` links are
  forwarded to the portal set-password form, and after a lost-password
  request the user sees the `iwlg-lost=sent` notice. POSTs and the
  logout/confirm actions still reach wp-login.php; nothing redirects
  when no portal page is configured.
- Portal-only roles (Customer (IWL), Awaiting (IWL)) are kept out of
  wp-admin: `profile.php` redirects to the portal profile section
  (`?iwlg-section=settings`), any other admin page to the portal root.
- Logged in → **My Account area**: left dashed-border menu card
  (`.iworks-license-gate-account-menu`, inline SVG icons, `is-active` state)
    - content panel (`.iworks-license-gate-account-content`); sections via
      `?iwlg-section=` slug (`SECTIONS` const): **Licenses** (collaborators
      only, prepended to the menu and the default section for them: the free
      licenses they generated, `origin='collaborator'` filtered from
      `get_licenses_with_products()`; header row (`h2` + "+ Generate
      license" button) opening the generate `<dialog>` — product
      required, website **optional** (no site → the license is created
      in the `waiting` status); with a site it is upserted via the
      shared `upsert_user_site()` helper (extracted from
      `action_add_website()`) and connected in `license_sites`
      (previous connection replaced); per-license expiry
      controls; delete via the `delete_license` action (collaborator-origin
        - owned only; removes connector rows + activations + the license
          row, the site row stays) with a JS confirm dialog (listing the
          license key, connected site and owner email); **waiting
          licenses** get a globe icon opening the `connect_license_site`
          dialog — a reachable site activates the license, an
          unreachable one is connected + flagged (`website_unverified`
          notice) until re-checked; non-collaborators
          are redirected to the Subscriptions renderer), **Subscriptions**
          (default for everyone else; header `h2`, lists only — generation
          lives in the Licenses section; all

        licenses of the current user matched by `user_id` **or** `owner_email` —
        the email is the join key, so licenses created before the account existed
        or anonymized by the privacy eraser are still visible — with key, status,
        expiry and activations), **Websites** (all sites of the user from the
        `sites` table + "Add website" form: URL only — the title is fetched from
        the remote page `<title>` via `fetch_site()`; availability is checked
        with `wp_safe_remote_get()`, an unreachable-but-valid host is added with
        the `unverified` status and re-checked on the daily cron
        (`recheck_unverified_sites()`, now over the `sites` table, syncing the
        activations rows too); fully unresolvable hosts are rejected by
        `wp_http_validate_url()` with an inline error), **Downloads** (customers:
        active licenses only; collaborators: **all products in both flavors**
        (`paid` + `free` via `get_free_version()`), no license needed; protected
        ZIP stream via nonce'd `?iwlg-download=<product_id>&_wpnonce=…` — for
        collaborators additionally `&k=<collaborator_id>&f=<flavor>` with the
        nonce action bound to the collaborator ID
        (`iworks-license-gate-download-<id>-<k>`, `hash_equals()` check),
        `Content-Type: application/zip`, `get_product_file_path()`). Rows are
        listed only when the package file actually exists on disk —
        `is_package_available()` on the licenses service (paid and free flavors
        gated independently; paid version = newest published `product_versions`
        row), cached per product + flavor as a one-hour transient
        (`iwlg_pkg_avail_<id>_<flavor>`, values 0/1) and flushed by
        `save_product()`, `save_product_version()`, `delete_product_version()`
        and `delete_product()`). Each downloads row has an action cell
        (`iwlg-row-actions`): the **Versions** trigger comes first as a
        quiet, de-emphasized text action (no border/background, muted
        color — the Download pill stays the dominant action), followed
        by the Download pill, right-aligned. The Versions trigger opens the **all-versions
        dialog** (`iwlg-versions-dialog`, one per product): every published
        version row lists a Download link per flavor whose package file is on
        disk (direct `is_file()` check, no cache); the links carry
        `&v=<version>` and the download handler validates `v` against the
        published version rows of that product before serving.
        **Orders** and **Payments** (derived from
        license rows: `payment_reference` / `subscription_id`), **Billing Data**
        (address book CRUD in user meta `_iw_license_gate_billing`, edit via
        `?iwlg-billing-edit=<id>`; **VAT / Tax ID is the first field** and is
        checksum-validated as a Polish NIP when the site locale is `pl_PL`
        (`invalid-nip` notice). On pl_PL sites a **"Fetch Data"** button next
        to the VAT field calls the `iwlg_fetch_vat` AJAX endpoint
        (nonce-checked, logged-in only), which validates the NIP checksum and
        queries the **MF VAT white list** (`wykazpodatnikowvat.mf.gov.pl`,
        moved from the retired `wl-api.mf.gov.pl` on 2026-10-15; NIP is the only
        user-controlled URL part); the response fills/overwrites name, street,
        postal code and city in the form (inline JS, loading + error states)., **Settings** (profile data via
        `wp_update_user()`; the **email address is read-only** — licenses match by
        `owner_email`, so it must not change; "Change password" links to
        `wp-admin/profile.php#password`). Per-section status notices via
        `?iwlg-website=…`, `?iwlg-billing=…`, `?iwlg-settings=…`. All POST actions
        (`deactivate_site`, `resend_key`, `add_website`, `save_billing`,
        `delete_billing`, `save_settings`, `generate_license`,
        `delete_license`, `connect_license_site`, `set_license_expiry`) verify
        `wp_verify_nonce( 'iworks-license-gate-portal' )` and ownership checks
        (same user_id-or-email rule). Action forms carry a hidden
        `iwlg_section` field so `redirect_to_section()` returns the user to
        the section the form was submitted from (e.g. after generating a
        license from the Licenses section). "Log out" link at the bottom of every
        section; legacy `/my-licenses/` 301-redirects to the portal's
        subscriptions section. The portal fills the page container (100% width;
        menu collapses to horizontal tabs under 600px). **Sites are standalone
        entities**: a user can add any number of websites (stored in the
        `sites` table, DB v4); the site is connected to the first active
        subscription without a site via the `license_sites` connector table —
        with no free subscription it is stored **unconnected** (product "—",
        no Deactivate button). Re-adding revives and re-checks the site.
        Deactivating removes the connector row and deactivates the matching
        `activations` row (the site stays in the list). Each site can be
        **edited** in the Websites section (`edit_website` action): name and
        address; changing the address re-validates, re-checks the site and
        syncs the matching activations row (URL re-fetched from the page
        title unless a custom name was typed). The portal hides internal
        data (`Added` timestamps are admin/stats only). Site URLs in both
        tables link out in a new tab (`target="_blank" rel="noopener"`).
        The `title` column
        stores the website name, fetched automatically from the remote page's
        `<title>` (via `fetch_site()`, shared with the availability check),
        shown in the Websites and Subscriptions tables.
- Styles: `assets/sass/frontend/portal.scss`. Portal buttons use the
  canonical block markup — primary submits wrapped in
  `<div class="wp-block-button">`, secondary actions (Deactivate, Resend
  key, Delete, Fetch Data, toggle summaries) in
  `<div class="wp-block-button is-style-outline is-style-outline--2">` /
  `<details class="… is-style-outline is-style-outline--2">` with
  `wp-block-button__link wp-element-button` on the control. The theme's
  outline-variation rules are only enqueued on pages containing that
  block, so portal.scss replicates them (theme.json `core/button`
  "outline" values: transparent background, contrast border, accent
  hover/focus/active states).

### class-iworks-iworks-license-gate-cron.php

Schedules hourly/twicedaily/daily/weekly events firing
`iworks-license-gate/cron/{interval}/run`. On the daily run (priority 5):
`expire_overdue()` + renewal reminders at `renewal_reminder_days` thresholds
(deduplicated via `reminders_sent`). The accounts class hooks the same daily
action for confirmation reminders/cleanup, and the rates class for the
currency refresh.

### class-iworks-iworks-license-gate-rates.php

Daily PLN-based currency rates (EUR, USD) from the Frankfurter API:

- Hooks `iworks-license-gate/cron/daily/run` → `run_daily_jobs()` →
  `fetch_rates()`.
- Endpoint: `https://api.frankfurter.dev/v1/latest?base=PLN&symbols=…`
  (filterable via `iworks-license-gate/rates/url`); symbols are the
  defaults (EUR, USD) plus the settings-field extra currencies
  (`get_symbols()`, capped at 12 total incl. base); `wp_remote_get` with a
  15 s timeout.
- Stores `iworks_license_gate_currency_rates` (not autoloaded):
  `{base: 'PLN', rates: {EUR, USD}, date, fetched}`; rates sanitized to
  positive floats rounded to 6 decimals. On a failed/malformed response the
  previous stored data is kept and `fetch_rates()` returns `false`.
- `get_rates()` public accessor: returns fresh stored data; refetches when
  the stored `fetched` day is not today, nothing is stored, or a
  configured extra currency is missing from the snapshot (settings field
  changed), falling back to stale data when the refetch fails.
- **Settings tab** "Currencies" (`etc/options.php`), in order:
    1. **`rates_base_currency`** select (all 143 national ISO
       currencies, labeled with the translated name + code, e.g.
       "Zloty (PLN)"; funds codes, X codes and 3-decimal currencies
       excluded), sanitized by
       `iworks_iworks_license_gate_sanitize_base_currency()`,
       default PLN.
    2. **`rates_extra_currencies`** repeater (`serialize` type rendered
       by `iworks_iworks_license_gate_extra_currencies_field()`): a list
       of chosen currencies (code + translated name) each with a delete
       button, an "Add currency" button and a modal with a select of all
       not-yet-used eligible currencies; the value is a hidden input with
       the comma-separated code list, sanitized by
       `iworks_iworks_license_gate_sanitize_currencies()` (uppercase
       3-letter codes, base + defaults removed, deduplicated, max 10).
       The list/modal script is embedded in the field markup (admin-only,
       bound once per page load).
    3. **Full matrix** (`iworks_iworks_license_gate_rates_info()`):
       ONLY the added currencies — base + the picker extras, no EUR/USD
       defaults (unless added) and no leftovers. Visible "Base \ Quote"
       corner header, plain "1" on the diagonal, 5-decimal cross rates,
       right-aligned tabular figures, tinted odd rows. When an added
       currency is missing from the snapshot the matrix fetches it
       directly (`wp_safe_remote_get` + `update_option`) — deliberately
       NOT via the rates class, whose `get_option_value()` re-enters
       this options config during info-field evaluation (infinite
       recursion → fatal OOM); otherwise read-only — a "no rates stored
       yet" notice appears before the first fetch.
- **ISO 4217 data** (`etc/iso4217.php`): all 177 active codes, each with
  `i18n` (English string wrapped in `__()` — extracted to the .pot and
  already translated at runtime), `english` (untranslated English name),
  `native` (untranslated local name) and `country` → `{i18n` (English,
  `__()`-wrapped), `english` (untranslated), `native`}`. Sources: ISO
  list via iban.com, names/countries via CLDR.
- **Helpers** (`etc/options.php`, all guarded with
  `function_exists`): `iworks_iworks_license_gate_iso_currencies()`
  (cached loader for the file), `iworks_iworks_license_gate_is_iso_currency()`
  (used by both currency sanitize callbacks; format-only fallback when the
  file is missing), `iworks_iworks_license_gate_currency_name( $code )` and
  `iworks_iworks_license_gate_country_name( $code )` (translated names,
  case-insensitive, fall back to the code itself).

### class-iworks-iworks-license-gate-privacy.php

GDPR tooling, registered via `wp_privacy_personal_data_exporters` /
`wp_privacy_personal_data_erasers` (key `iworks-license-gate`):

- **Exporter**: by email — license keys (status, expiry, payment references)
  and activated sites (site URL, status, last check).
- **Eraser**: by email —
    - licenses **with** billing data (`payment_reference` / `subscription_id`)
      are **retained** (legal hold: accounting/tax) but anonymized:
      `owner_email` → `anonymized@anonymized.invalid`, `user_id` → 0;
    - licenses **without** billing data are deleted together with their
      activations;
    - the buyer's user meta (confirmation keys, `self::META_*` of the accounts
      class) is removed.

### class-iworks-iworks-license-gate-rich-data.php

Product rich data on single `iworks_lg_product` posts (`wp_head`, prio 9):

- **Open Graph meta** (social sharing field set, mirroring Yoast SEO's
  presenters): `og:locale` (site locale), `og:type` (`product`),
  `og:title`, `og:url`, `og:site_name`, `og:description` (excerpt, or
  trimmed content), and when the post has a featured image
  `get_og_image()` adds `og:image` plus `og:image:width`/`height`
  (attachment metadata), `og:image:alt` (`_wp_attachment_image_alt`)
  and `og:image:type` (attachment MIME).
- **Product JSON-LD** (`application/ld+json`): `@type` Product with
  `name`, `url`, `description`, `productID` (products.slug), `brand`,
  `image` (array: product logo first, then screenshots; falls back
  to the description post featured image; single entry stays a
  string), and an `offers` Offer: `url`,
  `availability` (InStock), `itemCondition` (NewCondition),
  `seller` (Organization from the Seller settings, see below), plus
  `price`/`priceCurrency` read from the product price rows first
  (products.prices JSON, DB v27 — see below), then the attached WP
  Simple Pay form (form object when available, `_amount`/`_currency`
  meta fallback), then the description-post custom fields
  `iworks_lg_price_amount` / `iworks_lg_price_currency`. When the
  product has 2+ price rows, `offers` becomes an array with one
  Offer per currency (each with the same seller) — rows win over the
  payment form.
- **Reviews**: approved comments on the description post carrying a
  `rating` comment meta (int 1-5) become an `aggregateRating`
  (average + `reviewCount`) and `review[]` nodes; no rated comments,
  no rating emitted (nothing is invented).
- **Seller settings** (Settings → License Gate → Seller tab):
  `seller_name` / `seller_url` (fallbacks: site name, home URL) and
  `seller_logo` (media-library attachment ID via the image field; a
  plain URL also works).
  All product-specific fields live in the JSON-LD — no `product:*`
  OG meta tags are printed.
- Filters: `iworks-license-gate/product/rich_data` (whole payload;
  remove keys by setting null), `iworks-license-gate/product/price`,
  `iworks-license-gate/product/images`, `iworks-license-gate/product/og_image`,
  `iworks-license-gate/product/seller` (null drops the seller),
  `iworks-license-gate/product/review_comments`. Prints nothing
  outside single product posts or when no product row is attached.

### class-iworks-iworks-license-gate-usage.php

Anonymous, aggregate-only usage statistics (DB v28). **Golden rule:
no personal data is ever stored** — no emails, IPs, license keys,
site URLs or user agents, not even hashed. The only identifier is a
random client-generated install UUID, not derived from anything.

- **REST**: `POST /iworks-license-gate/v1/usage` — anonymous by
  design (no key), payload validation is the permission. Required:
  `install_id` (UUID-ish string), `product` (existing slug, else
  404). Optional: `site_url` (client home URL, stored — the only
  site-identifying column), `client_version`, `wp_version`, `php_version`,
  `multisite`, `post_types` (read via `get_json_params()`; counts
  only, max 20 types / 6 statuses, statuses allowlisted, zero-count
  rows deleted). The client assembles the whole payload — its
  `custom` dimension block (added by the host plugin via the
  client-side `usage_data` filter) is received and stored as-is
  (sanitized keys/values, max 10 × 64 chars) into the JSON
  `custom` column; the server adds, filters and invents nothing. Product slugs can be restricted with
  `iworks-license-gate/usage/allowed_products` (empty array = every
  existing product reports; non-empty = only those slugs, others get
  the same 404 as unknown products). Throttled repeats (29-day
  window) return
  200 `{"accepted":false,"reason":"throttled"}`.
- **Tables**: `usage_installs` (state per install×product, UNIQUE
  install_product, upserted), `usage_daily` (rollup by
  day×product×versions×multisite, pruned after 365 days),
  `usage_post_types` (install×product×type×status counters),
  `usage_plugins` (install×product×plugin_slug×status snapshot,
  replaced on every ping; DB v30). The
  schema guard test (`TestUsageRest::test_schema_allowlist_golden_rule`)
  asserts the exact column allowlist of all usage tables.
- **Plugins reporting**: the client sends `plugins` as a
  slug → {name, version, status} map (status: active/inactive/
  network-active/must-use, max 200); the server sanitizes name and
  version to plain text, allowlists the status and replaces the
  install's snapshot per ping (DB v31 adds the name + version
  columns). Stats expose a per-product installed-plugin
  distribution among active installs (top 50).
- **Cron**: hooked to `iworks-license-gate/cron/daily/run` —
  `rollup_daily()` (active installs in the last 35 days snapshot)
  and `prune_daily()`.
- **Statistics screen**: meta boxes "Active installs" (active/new/
  total cards, per-product table, version distribution) and
  "Content" (post type × status avg/max per install among active
  installs, plus the installed-plugin distribution), rendered by
  wp-admin from `get_usage_stats()`.
- Loaded by the main class outside `is_admin()` (REST is needed on
  the front). Free versions never report: the ping code does not
  exist in their build.

### class-iworks-iworks-license-gate-wp-admin.php

Admin layer (`manage_options`, filter `iworks_iworks_license_gate_capability`):

- Top-level menu **License Gate**: Licenses (list table + add/edit form +
  detail view with activations), Products (list + add/edit form, delete) and
  the CPT "Descriptions" screen (CPT itself is registered by the main class).
  Products list: Type column plain (`plugin`, no ucfirst) + Flavor column
  with a colored pill badge — free → green (`#edfaef`/`#00a32a`), paid →
  yellow (`#fcf9e8`/`#8a6116`, `#dba617` outline) — `.iwlg-flavor` CSS.
  Product form: type select (Plugin/Theme), slug, version, **Description**
  select (CPT posts not attached to another product, via
  `get_available_description_posts()`; products list has a matching column
  linking to the block editor), **Payment Form** select (WP Simple Pay
  forms not attached to another product, via
  `get_available_payment_forms()`, shown only when WP Simple Pay is active),
  read-only computed
  package path hint, Changelog URL + manual changelog fallback (no
  package-path input — the path is computed, see the licenses class).
  **Preview modal** (`ajax_product_preview`, nonce + capability): returns
  product data incl. a `prices` cell — with stored rates a two-column
  table (`.iwlg-prices-table`: "Entered price" / "Calculated") where each
  non-PLN row shows its PLN equivalent in blue
  (`.iwlg-price-converted`, from the daily exchange rates;
  `get_prices_cell_html()` + `get_row_conversions_html()`; PLN rows get
  no calculation); without rates the entered prices are plain lines,
  with no prices at all just `—`.
- Forms post to `admin-post.php` (`iworks_license_gate_save_product`,
  `iworks_license_gate_save_license`) with nonces + capability checks.
  Manual license save promotes the owner's account to Customer (via
  `assign_role()`, never downgrading elevated roles).
- Users list: "Licenses" column (`manage_users_columns` /
  `manage_users_custom_column`) — active license count per user, matched by
  `user_id` or email (prepared query, one per row).
- Pages list: "License Gate" column (`manage_pages_columns` +
  `manage_pages_custom_column` **action** — pages custom columns echo, they
  do not return) — shows "My Account (portal)" on the configured portal
  page, mirroring the "Front page" marker.
- `iworks_license_gate_licenses_list_table` (WP_List_Table, defined in
  `class-iworks-iworks-license-gate-licenses-list-table.php`, loaded lazily via
  `require_list_table()`): search by key/email, status views, activations column.
  Status column renders a colored pill (`.iwlg-status`): active → green
  (`#edfaef`/`#00a32a`), expired → yellow (`#fcf9e8`/`#8a6116`), revoked → red
  (`#fcf0f1`/`#b32d2e`), disabled → gray (`#f0f0f1`/`#50575e`).
- `admin_enqueue_scripts` (priority 0) → admin CSS; `wp_loaded` →
  options init.

### class-iworks-iworks-license-gate-block.php

Gutenberg block "Gate: list button action" (`iworks-license-gate/plugin`):

- Registered on `init` via `register_block_type_from_metadata()` from
  `includes/iworks/iworks-license-gate/blocks/plugin/block.json`; the
  editor script (`blocks/plugin/index.js`, no build step, plain ES5) is
  registered manually (`iworks-license-gate-block-plugin`).
- **Post-bound, no product select**: the product is looked up by the
  current post ID via `get_product_by_description_post()`
  (products.post_id). Post ID comes from the block context
  (`usesContext: postId/postType`; the editor passes `postId` to
  `ServerSideRender`) with a `get_the_ID()` loop fallback. Use the
  block inside a product description post.
- Attributes: `show_description` (default true),
  `show_free_download` (default false), `show_title` (default true),
  `show_requirements` (default true), `show_version` (default true).
  SSR via `render()`; the editor previews with `ServerSideRender`.
- Render: optional name, version (latest published), optional
  description (`wp_kses_post`), requirements as a `<ul>` list
  (`.iwlg-plugin-requires`). Free → "Download"
  button on the keyless `/?update=<slug>` URL; paid → "Buy" button on
  the post permalink. Paid with a published free version and
  `show_free_download` on gets a secondary free-download link.
  No product, no published version or a draft post → renders nothing.

- Statistics page (`iworks-license-gate-downloads` slug kept for backward
  compatibility): dashboard-style meta boxes. The `load-` hook
  (`prepare_stats_screen()`) enqueues `common`/`postbox`, registers the
  `iworks_lg_downloads_per_page` screen option (default 20, persisted via
  the `set_stats_screen_option()` `set-screen-option` filter) and
  registers three meta boxes: **Downloads**, **Update requests** and
  **Licenses**. Downloads and Update requests each have three count
  cards (last 7 days, last 31 days, total) plus their own per-product
  table (product names link to the drill-down — update-box links carry
  `&type=update`). The Licenses box has three cards (new licenses in
  the last 7/31 days, total) plus a per-product table with active /
  expired / total columns (no links; data from
  `get_license_stats( int $product_id = 0 )` — single grouped query
  over `licenses` LEFT JOIN `products`). No
  `layout_columns` option: column count follows the screen size via core
  dashboard.css breakpoints. The render uses the Dashboard's exact markup
  (`#dashboard-widgets-wrap > #dashboard-widgets.metabox-holder` with
  four `postbox-container` divs — normal boxes in container-1, side in
  container-2, empty column3/column4 placeholders — plus
  `do_meta_boxes()`), so core `dashboard.css` provides the layout,
  breakpoints and dashed empty-column placeholders, and drag, collapse,
  hide all work per user. The inline `postbox.add_postbox_toggles()`
  script targets `window.postboxes` first (WP 7.3 renamed the object from
  `postbox` to `postboxes`).
  Drill-down: `?product=ID` (optionally `&type=download|update`) replaces
  the meta-box grid with the revived `iworks_license_gate_downloads_list_table`
  (WP_List_Table): date (+ type label), version, flavor, environment, IP,
  collapsed request-data JSON; type + product filters in `extra_tablenav`,
  per-page from the screen option, pagination, sortable date; the product
  column is hidden when filtered to one product. Back link returns to the
  two-block view. Data layer: `get_download_logs( array $args )` supports
  `product_id`/`type`/`per_page`/`offset`; `count_download_logs( int
$product_id = 0, string $type = '' )` counts with the same filters.
  Data comes from a single grouped query over `download_log` LEFT JOIN
  `products`, split by the `type` column (`download` = served package,
  `update` = update-info request, logged by the update server's
  `serve_info()`; DB_VERSION 24 — licenses.`origin`; v23 — composite index
  `product_type_created (product_id, type, created_at)` on `download_log`,
  added to the v21 CREATE and via a guarded v23 `SHOW INDEX`/ALTER
  migration).

## Vendored frameworks (includes/iworks/)

- `options/` — `iworks_options`: settings pages, option storage and upgrade
  routines. Configured from `etc/options.php`; option names get the
  `IWORKS_IWORKS_LICENSE_GATE_PREFIX` prefix. Separate git repo with its own
  README — treat as vendor, do not refactor.

## Adding a new feature class

Create `includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-{name}.php`
with the ABSPATH guard, `class_exists` guard, base-class `require_once`, and
the class extending `iworks_iworks_license_gate_base`; add `{name}` to the
loading loop in the main constructor (admin-only classes go inside the
`is_admin()` branch).
