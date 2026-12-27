# Client lib — sync list

The license-gate client library lives in this repo as the source of truth:

- `assets/license-gate-client/class-iworks-license-gate-client.php`
  (key-deletion flow with confirm modal; the plugin is unpublished —
  everything stays at version 1.0.0)

There is no submodule or shared path: consumer plugins **copy the file**
into their own tree and load it from there. After any change to the
client lib, sync it to every consumer and rebuild their release ZIPs
(the client ships inside their packages).

| Consumer                       | Path                                                   | Checked                 |
| ------------------------------ | ------------------------------------------------------ | ----------------------- |
| `iworks-test-plugin`           | `inc/class-iworks-license-gate-client.php`             | 2026-12-27: in sync     |
| `omnibus-dev` (wordpress.test) | `includes/iworks/class-iworks-license-gate-client.php` | 2026-12-27: in sync     |
| `disable-purchasing-for-woo`   | `includes/iworks/class-iworks-license-gate-client.php` | 2026-12-27: in sync     |
| `omnibus` (omnibus.test)       | `includes/iworks/class-iworks-license-gate-client.php` | 2026-12-27: **missing** |

## Quick check

```sh
SRC=assets/license-gate-client/class-iworks-license-gate-client.php
PLUGINS=/var/virtuals/wordpress/wp-content/plugins
for f in \
  "$PLUGINS/iworks-test-plugin/inc/class-iworks-license-gate-client.php" \
  "$PLUGINS/omnibus-dev/includes/iworks/class-iworks-license-gate-client.php" \
  "$PLUGINS/disable-purchasing-for-woo/includes/iworks/class-iworks-license-gate-client.php" \
  "$PLUGINS/omnibus/includes/iworks/class-iworks-license-gate-client.php"
do cmp -s "$SRC" "$f" && echo "IN SYNC: $f" || echo "OUT OF SYNC: $f"; done
```

## Notes

- Client changes do not force a new License Gate release: the server
  side (`update-server` / API classes) is versioned independently. A
  client `@version` bump belongs in the consumer's changelog.
- Test only on `wordpress.test` / `omnibus.test` — never against
  premium.iworks.pl.
