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
├── iworks_iworks_license_gate_simpay                   (WP Simple Pay integration)
├── iworks_iworks_license_gate_accounts                 (email confirmation + cleanup)
├── iworks_iworks_license_gate_portal                   ([license-gate-portal] shortcode)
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
    `update-server`, `simpay`, `accounts`, `portal`, `cron`, `privacy`;
    `wp-admin` only
    inside `is_admin()`. Do **not** add `db` to the list — `licenses`
    instantiates it; a second `new iworks_iworks_license_gate_db()` is harmless
    (class guard + idempotent constructor) but redundant.

- `action_init_settings()` — on `init`: non-admin only, enqueues
  `assets/styles/iworks-license-gate-frontend{dev}.css`.
- `register_activation_hook()` — options `activate()` +
  `do_action( 'iworks/iworks-license-gate/register_activation_hook' )`
  (the db class hooks `db_install()` there; the update server flushes rewrites).
- `register_deactivation_hook()` — options `deactivate()` + the matching action.

## Feature classes (includes/iworks/iworks-license-gate/)

Every file: `defined( 'ABSPATH' ) || exit;` + `class_exists` guard +
`require_once` of the base class (included directly, not autoloaded).

### class-iworks-iworks-license-gate-db.php

Schema + table registry. `$table_names` map (unprefixed names):

- `products` → `iworks_license_gate_products` — slug (unique), name, version,
  type (`plugin|theme`, selects the package subdirectory), changelog_url
  (remote CHANGELOG source), changelog (markdown cache), timestamps. The
  package path is **not stored** — it is computed as
  `<storage>/<type>/<slug>-<version>.zip` (see below).
- `licenses` → `iworks_license_gate_licenses` — license_key (unique, plain),
  status (`active|expired|revoked|disabled`), product_id, user_id, owner_email,
  max_activations, expiry_date, subscription_id, payment_reference,
  reminders_sent (CSV of day-thresholds already emailed), timestamps.
- `activations` → `iworks_license_gate_activations` — license_id, site_url
  (normalized host+path), token (unique), status, last_check, timestamps.

`get_table( $key )` returns the prefixed name; `register_tables()` sets
`$wpdb->{name}`. `db_install()` runs dbDelta on version bump (option
`iworks_license_gate_db_version`); `drop_tables()` on the uninstall hook.

### class-iworks-iworks-license-gate-licenses.php

Core service; used by api, update-server, simpay, portal, wp-admin, cron.
Key facts:

- Key format `IWL-XXXXX-XXXXX-XXXXX`, charset `A-Z` minus `I,O` plus `2-9`
  (32 chars), generated with `random_int` (CSPRNG) — 75 bits, 0 collisions in
  100k-sample tests. Uniqueness enforced by a DB check loop + UNIQUE index.
- `normalize_site()` strips scheme/`www`/trailing slash so subdirectory
  installs of a registered domain match.
- `activate_site()` re-activates a previously deactivated site on its old
  token; enforces `max_activations`.
- `renew_license()` extends from `max( now, current expiry )` and clears
  `reminders_sent`; `extend_license( $subscription_id )` is the subscription
  variant.
- `expire_overdue()`, `get_licenses_for_reminder( $days )`,
  `mark_reminder_sent()` — consumed by cron.
- `save_product()` validates `file_path` via `validate_storage_path()`
  (realpath must be inside the configured storage dir).
- `STATUSES` constant; `PRODUCT_TYPES` constant (`plugin`, `theme`) — product
  type is validated against it in `save_product()`.
- `get_product_file_path( $product )` — computes and confines the package path
  `<storage>/<type>/<slug>-<version>.zip`: the type directory is `realpath()`
  checked inside the storage dir, the filename is appended lexically (the ZIP
  may not exist yet; the update server checks `is_file()` on serve). The
  directory must be created manually (admin form shows the expected path).
- `normalize_changelog_url()` — converts GitHub blob URLs to
  raw.githubusercontent.com; `fetch_changelog()` — `wp_safe_remote_get`,
  5s timeout, response-code check; `refresh_changelogs()` — daily cron refresh
  for all products with a changelog URL (failures keep the cached changelog).
  `save_product()` fetches immediately on save and stores the normalized URL.
- `get_db()` exposes the db instance.

### class-iworks-iworks-license-gate-api.php

REST namespace `iworks-license-gate/v1`:
`POST /activate` (key + site_url), `POST /check` (token), `POST /deactivate`
(token). Transient-based rate limiting (60 req/key/hour). Error mapping:
`unknown*` → 404, `db-insert` → 500, else 403, rate limit → 429.

### class-iworks-iworks-license-gate-update-server.php

Serves update info and packages:

- Rewrite `^update/([^/]+)/([^/]+)/([^/]+)/?$` → query vars `iwlg_update`,
  `iwlg_key`, `iwlg_site`; plus the query-string form `?update=&key=&site-url=`.
  Handled on `template_redirect`.
- JSON info mode (`Accept: application/json` or `?info=1`): name, slug,
  version, changelog, download_url.
- Otherwise streams the product ZIP via PHP (chunked `fread`, `Content-Type:
application/zip`) from the configured storage dir **outside the document
  root**; the license key + active status is the access control. Failures →
  JSON error with 403/404/429/500.
- Also updates the activation's `last_check` (heartbeat) when the site matches.
- Filter `iworks-license-gate/update/license_covers_product` (default true) —
  set false to restrict a license to its own product.

### class-iworks-iworks-license-gate-simpay.php

WP Simple Pay (Stripe) integration:

- `simpay_webhook_payment_intent_succeeded` → one-time purchase → new license.
- `simpay_webhook_subscription_created` → new license with `subscription_id`.
- `simpay_webhook_invoice_payment_succeeded` → renewal → `extend_license()`.
- Email from `$object->customer->email` (falls back to metadata/receipt_email).
- Product mapping: Stripe metadata `license_product` (product ID) or the
  filter `iworks-license-gate/simpay/product_id` (e.g. map by form ID).
- `ensure_user()` creates an account for new emails with the **Customer**
  role (`iworks-license-gate/account/role` filter; fires
  `iworks-license-gate/account/created`), promotes existing subscriber/
  awaiting accounts to Customer, then sends the key email
  (template options `key_delivery_subject`/`key_delivery_body`).

### class-iworks-iworks-license-gate-accounts.php

Email confirmation (meta keys `_iw_license_gate_confirmed/_token/_registered/
_reminders`):

- `mark_new_account()` on `iworks-license-gate/account/created` → stores
  registration time + token, sends the confirmation email.
- Accounts with no registration meta (admin-created) count as confirmed.
- Confirmation link: `home_url( '/?iwlg-confirm=<token>' )`, handled on
  `template_redirect`, single use (token deleted after confirmation).
- Daily cron: reminders at `confirm_reminder_days` (CSV, e.g. `7,10`) and
  **deletion** of unconfirmed accounts after `confirm_delete_days` (default
  14, 0 = off). Deletion keeps licenses (they carry owner_email and re-attach
  when the account is recreated with the same email).

**Roles (1.2.0):** static helpers on the accounts class:

- `ROLE_CUSTOMER` (`iworks_license_gate_customer`, "Customer", caps: `read`) —
  license holders; assigned at purchase and by admin manual license save;
  **never removed** (a customer without an active license is still a customer).
- `ROLE_AWAITING` (`iworks_license_gate_awaiting`, "Awaiting", caps: `read`) —
  default role for portal self-registration (easy users-screen filtering).
- `register_roles()` idempotent; hooked to activation + called lazily in the
  constructor; `unregister_roles()` on uninstall.
- `assign_role( $user_id, $role )` — validates the role, applies only when the
  user's current role is empty, subscriber, awaiting or customer; admins,
  editors etc. are **never downgraded**.
- `iworks-license-gate/account/role` filter (user_id, email) to override the
  assigned role on account creation.

### class-iworks-iworks-license-gate-portal.php

Shortcode `[license-gate-portal]`:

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
  back to `#iwlg-portal` anchor with the panel kept open. New accounts get
  the **Awaiting** role (`iworks-license-gate/account/role` filter).
- Logged in → all licenses of the current user (matched by `user_id` **or**
  `owner_email` — the email is the join key, so licenses created before the
  account existed or anonymized by the privacy eraser are still visible),
  with key, status, expiry and their activations; per-site deactivate and
  resend-key actions via POST with
  `wp_verify_nonce( 'iworks-license-gate-portal' )` and ownership checks
  (same user_id-or-email rule).
- Styles: `assets/sass/frontend/portal.scss`.

### class-iworks-iworks-license-gate-cron.php

Schedules hourly/twicedaily/daily/weekly events firing
`iworks-license-gate/cron/{interval}/run`. On the daily run (priority 5):
`expire_overdue()` + renewal reminders at `renewal_reminder_days` thresholds
(deduplicated via `reminders_sent`). The accounts class hooks the same daily
action for confirmation reminders/cleanup.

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

### class-iworks-iworks-license-gate-wp-admin.php

Admin layer (`manage_options`, filter `iworks_iworks_license_gate_capability`):

- Top-level menu **License Gate**: Licenses (list table + add/edit form +
  detail view with activations) and Products (list + add/edit form, delete).
  Product form: type select (Plugin/Theme), slug, version, read-only computed
  package path hint, Changelog URL + manual changelog fallback (no
  package-path input — the path is computed, see the licenses class).
- Forms post to `admin-post.php` (`iworks_license_gate_save_product`,
  `iworks_license_gate_save_license`) with nonces + capability checks.
  Manual license save promotes the owner's account to Customer (via
  `assign_role()`, never downgrading elevated roles).
- Users list: "Licenses" column (`manage_users_columns` /
  `manage_users_custom_column`) — active license count per user, matched by
  `user_id` or email (prepared query, one per row).
- `iworks_license_gate_licenses_list_table` (WP_List_Table, defined in
  `class-iworks-iworks-license-gate-licenses-list-table.php`, loaded lazily via
  `require_list_table()`): search by key/email, status views, activations column.
- `admin_enqueue_scripts` (priority 0) → admin CSS; `wp_loaded` →
  options init.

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
