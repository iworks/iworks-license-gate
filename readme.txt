=== iWorks License Gate ===
Contributors: iworks
Tags: license, licensing, updates, stripe, software licensing
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Sell WordPress plugin licenses with Stripe, manage keys and activations, and serve protected updates from outside the document root.

== Description ==

iWorks License Gate turns your WordPress site into a license server for your own plugins:

* **Selling** — licenses are generated automatically when a WP Simple Pay (Stripe) payment completes. One-time payments and subscriptions are supported; renewals extend the expiry and cancellations expire the license.
* **Accounts** — buyers get a WordPress account with email confirmation, configurable reminders and automatic cleanup of long-unconfirmed accounts.
* **Management** — a License Gate admin screen with the licenses list, products (versions, changelog, protected ZIP package) and settings.
* **Site connection** — a REST API (`iworks-license-gate/v1`) with `activate`, `check` and `deactivate` endpoints and per-key rate limiting.
* **Updates** — connected sites receive update info and download the plugin ZIP, which is stored outside the document root and served by PHP only after license validation.
* **Customer portal** — a "My Account" page with subscriptions, websites, protected downloads, orders, billing data and profile settings. Visitors can log in and self-register on the portal page.
* **Reminders** — configurable renewal reminder emails sent a set number of days before expiry.

Requirements: WordPress 6.0 or newer, PHP 8.1 or newer.

== Installation ==

1. Upload the plugin files and activate the plugin.
2. Open Settings → License Gate and set the storage directory. It must be an absolute path outside the document root.
3. Select the pages used for the customer portal and the cached changelog.
4. Add a product, upload its ZIP package and set the version.
5. Connect a WP Simple Pay form to the product to start selling licenses.

== Changelog ==

= 1.0.0 =
Initial release.
