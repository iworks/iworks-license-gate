# iWorks License Gate

A **license server** for WordPress: sell license keys via [WP Simple Pay](https://wpsimplepay.com/)
(Stripe), manage keys and site activations in WP-Admin, and serve
license-gated plugin updates to connected sites from a directory outside the
document root.

Requirements: WordPress >= 6.0, PHP >= 8.1.
The plugin is available also on [GitHub - iWorks License Gate](https://github.com/iworks/iworks-license-gate).

## Features

- **Selling**: licenses are generated automatically when a WP Simple Pay
  payment completes — one-time payments and subscriptions (renewals extend
  the expiry, cancellations expire the license).
- **Accounts**: buyers get a WordPress account (email is the join key), with
  email confirmation, configurable reminders and automatic cleanup of
  long-unconfirmed accounts (licenses survive account deletion).
- **Management**: a **License Gate** admin screen — licenses list (search,
  status filters, detail view with activations), products (plugin slug,
  version, changelog, protected ZIP package) and a settings page (validity,
  activation limits, email templates).
- **Site connection**: REST API (`iworks-license-gate/v1`) with
  `activate` / `check` / `deactivate` endpoints and per-key rate limiting.
- **Updates**: `/update/<plugin-slug>/<key>/<site-url>` (or
  `?update=<plugins-slug>&key=<key>&site-url=<url>`) returns update info as
  JSON (`?info=1` / `Accept: application/json`) or streams the plugin ZIP —
  the package is stored outside the document root and served by PHP only
  after license validation.
- **Customer portal**: a "My Account" page (select it in Settings → Pages;
  requires login) with a menu of sections: Subscriptions (licenses +
  connected sites), Websites (add any number of sites — the name is fetched
  from the page title, availability is checked automatically, each site can
  be connected to a subscription),
  Downloads (protected ZIP downloads), Orders and Payments (purchase
  history), Billing Data (address book), Settings (profile data; password
  change via wp-admin) and logout. Visitors can log in and self-register
  directly on the portal page.
- **Reminders**: configurable renewal reminder emails (days before expiry),
  logged once per threshold.

## Installation

There are 2 ways to install this plugin:

### The easy way

1. Download the plugin `.zip` file from the
   [GitHub releases page](https://github.com/iworks/iworks-license-gate/releases).
2. Navigate to WP Admin > Plugins and click the `Add New` button.
3. Select the `Upload Plugin` button.
4. Upload the `.zip` file you just downloaded.
5. Activate the plugin. A new `License Gate` menu will appear in your Admin.

### The old and reliable way (FTP)

1. Upload the `iworks-license-gate` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. A new `License Gate` menu will appear in your Admin.

## Quick start

1. Configure the **update storage directory** (outside the document root) and
   the general settings in _License Gate > Settings_.
2. Add a **product** in _License Gate > Products_ (plugin slug, version and
   the path to its ZIP inside the storage directory).
3. Map your WP Simple Pay form to the product (Stripe form metadata
   `license_product` or the `iworks-license-gate/simpay/product_id` filter).
4. Create a page (e.g. "My Account") and select it in Settings → Pages
   (used to render the portal and in email links).

## Frequently Asked Questions

### I have a problem with the plugin, or I want to suggest a feature. Where can I do this?

Please add your ticket to
[GitHub Issues](https://github.com/iworks/iworks-license-gate/issues/new).

### See room for improvement?

Awesome! There are several ways you can get involved to help enhance
iWorks License Gate:

- **Report Bugs**: If you encounter a bug, error, or any other issue, please
  report it! Simply [create a new issue on GitHub](https://github.com/iworks/iworks-license-gate/issues/new).
- **Suggest New Features**: Got a great idea? Open an issue explaining why
  the feature would be valuable.
- **Submit Pull Requests**: If you're a developer, the best way to contribute
  is by helping with [existing issues on GitHub](https://github.com/iworks/iworks-license-gate/issues).
  Be sure to check out our
  [contributing guide for developers](https://github.com/iworks/iworks-license-gate/blob/master/contributing.md)
  to get started.

Thank you for helping us make **iWorks License Gate** better for everyone!

## How to prepare development environment?

1. get this repo: `git clone git@github.com:iworks/iworks-license-gate.git`
2. run `bun install` (the `postinstall` script downloads `wp-cli.phar`)
3. run `bun run dev` to watch assets, or `bun run build` for a production build
   (`release/{name}.{version}.zip`)

Full task list and build pipeline details:
[.opencode/docs/build.md](.opencode/docs/build.md)

## How to prepare test environment?

1. `composer install` (installs PHPUnit 12 + Yoast PHPUnit Polyfills)
2. install the WordPress test suite:
   `bash install-wp-tests.sh wordpress_test <db-user> <db-pass> 127.0.0.1 latest`
   (script: <https://raw.githubusercontent.com/wp-cli/sample-plugin/master/bin/install-wp-tests.sh>;
   needs a local MySQL)
3. set environment variables: `WP_TESTS_DIR=/tmp/wordpress-tests-lib`
   and `WP_TESTS_PHPUNIT_POLYFILLS_PATH=$PWD/vendor/yoast/phpunit-polyfills`
4. add tests as `tests/php/Test*.php` — the class name must end with the
   file basename (PHPUnit 12 requirement), e.g. `TestPluginLoad.php`
5. run `vendor/bin/phpunit --configuration tests/php/phpunit.xml`

CI runs the same setup on PHP 8.3–8.6 — see
[.github/workflows/tests.yml](.github/workflows/tests.yml).

## Changelog

[CHANGELOG](CHANGELOG.md)

## Roadmap

[ROADMAP](ROADMAP.md) — planned features and ideas not implemented yet.
