# Usage stats — host plugin guide

How your plugin (pro flavor) reports anonymous usage statistics to the
license server through the `iworks_license_gate_client` library.

Everything here is **off by default**: nothing is sent until your plugin
opts in, and free builds do not contain this code at all.

## What is sent

Monthly, lazily from the weekly cron, when at least 30 days passed since
the last accepted ping:

| Field | Meaning |
|---|---|
| `install_id` | Random UUID, generated once per installation; never derived from the site or the user |
| `product` | Your plugin slug (as passed to `get_instance()`) |
| `site_url` | The site's home URL (`home_url()`) |
| `client_version` | Your plugin version |
| `wp_version` | WordPress version |
| `php_version` | PHP version |
| `multisite` | Whether the site is a multisite |
| `post_types` | Publish-status counts per public post type, built-ins included (counts only — no titles, content or authors; max 20 types) |
| `plugins` | Installed plugins as slug → `{name, version, status}`; status is `active`, `inactive`, `network-active` or `must-use`; product metadata only — no authors, descriptions or file paths; max 200 |
| `custom` | Your own dimensions (see *Add your own fields*) — Omnibus adds `currency_default` (store base currency) and `currency_used` (default first, then the distinct price-log currencies) |

**Never sent:** license key, user data, emails, IPs, user agents.

## 1. Turn it on

The Omnibus plugin ships a ready-made consent surface: a checkbox in
**WooCommerce → Settings → Omnibus → Advanced** ("Help us improve
Omnibus?") and a one-time-per-minor-version admin notice with Allow /
Ignore buttons. Both store the consent in the same option; until an
admin allows it, nothing is sent.

Standalone (any host plugin), use the filter:

```php
add_filter( 'iworks/license-gate-client/usage_send',
	function ( $enabled, $plugin_slug ) {
		return 'omnibus' === $plugin_slug; // per product
	}, 10, 2 );
```

The default is `false`; the callback must return exactly `true`. The
second argument is the slug this client was registered with.

## 2. Registering the product

No extra client-side registration: the slug and version passed to
`get_instance()` are sent as-is. The product must exist on the license
server (same slug) or the ping is rejected with 404.

The server can restrict reporting further:

```php
add_filter( 'iworks-license-gate/usage/allowed_products',
	fn( array $slugs ) => array( 'omnibus' ) );
```

## 3. Add your own fields

The `iworks/license-gate-client/usage_data` filter receives the full
payload, so you can add dimensions and trim the collected data:

```php
add_filter( 'iworks/license-gate-client/usage_data',
	function ( array $payload, string $plugin_slug ) {
		$payload['wc_version'] = '9.4';        // simple field
		// $payload['post_types'] = array(); // report none
		// $payload['plugins']    = array(); // report none
		return $payload;
	}, 10, 2 );
```

Rules:

- `install_id`, `product`, `site_url`, `client_version`, `wp_version`,
  `php_version` and `multisite` are **reserved** — the filter cannot
  rewrite them (they are re-forced after the filter runs).
- Everything else you add becomes the `custom` dimension block:
  scalar values only, keys sanitized (`sanitize_key`), values capped at
  64 characters, max 10 dimensions.
- A `custom` array key is also merged into the dimension block.
- The server stores the custom block as-is (sanitized) — it adds
  nothing.
- `post_types` and `plugins` can be emptied (set to `array()`) but not
  reshaped into something else.

## 4. Debugging

```php
add_filter( 'iworks/license-gate-client/debug', '__return_true' );
```

Ping failures appear in the debug log as
`[iworks-license-gate-client] usage ping failed: …`. Successful pings
are silent.

To force a test ping, delete the `usage_last_ping` key from the
`iwl_<slug>` option:

```php
$data = get_option( 'iwl_omnibus', array() );
unset( $data['usage_last_ping'] );
update_option( 'iwl_omnibus', $data );
```

## 5. Debug Bar panel

With the Debug Bar plugin active, the client adds a
**"License Gate: \<slug\>"** panel showing the install state (usage ping
enabled/disabled, install UUID, last ping, throttle status, key
presence) and the exact payload that would be sent, plus a
**"Send usage stats now"** button.

Notes about the button:

- It always posts to `premium.iworks.pl`, regardless of the configured
  update URL.
- It does **not** count as the monthly ping — it never resets the
  throttle.
- Admins only.
