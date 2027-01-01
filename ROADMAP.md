# Roadmap — iWorks License Gate

Ideas and planned features that are **not implemented yet**. Implemented
behaviour is documented in `README.md` and the changelog.

## Customers & marketing

1. **Marketing consent** — opt-in checkbox (sources: portal page, profile
   field, WP Simple Pay form metadata `marketing_consent`); stored as a
   timestamped user meta (consent proof); revocable at any time. **No email
   sending in v1** — audience collection only.
2. **Privacy extension for consent** — exporter: "Marketing consent" group
   (granted date + source); eraser: delete the consent meta with the rest of
   the account data.
3. **Abandoned checkout alert** — when a customer starts the WP Simple Pay /
   Stripe checkout (e.g. `checkout.session.completed` with
   `payment_status=unpaid`, or an expired session) but does not finish the
   purchase, send the site admin an email with the customer email, product
   and session link, so the sale can be followed up manually. Deduplicated
   per session; no automatic customer-facing reminders.
4. _(later)_ **Newsletter sending / ESP integration** (Mailchimp etc.) and
   double opt-in flows — deferred until a sending tool is chosen.

_Implemented in 1.2.0: customer + awaiting roles, `iworks-license-gate/account/role`
filter, users-list "Licenses" column._

## Update server & products

5. **Theme updates** — full theme-update payload semantics for products with
   `type=theme` (the schema field and JSON `type` are already in place).
6. **Changelog section extraction** — serve only the version-matching section
   of the cached CHANGELOG in update info (the whole file is served today);
   keep the truncated full-file fallback.
7. **Changelog cache force-refresh** — a "refresh now" row action on the
   products list (today the cache refreshes on save and daily via cron).
8. **Product type extensibility filter** —
   `iworks-license-gate/product/types` (custom types beyond plugin/theme)
   once a second consumer exists.
9. _(done)_ **Single release flavor** — collapsed the wporg/github ZIP
   variants into one `bun run build` ZIP in `release/`.

## Admin UX

10. **Products list table** — upgrade to a full `WP_List_Table` (search,
    status views, pagination, row actions), matching the licenses list.
11. **Licenses list table extras** — bulk actions, CSV export (evaluate on
    demand).
12. **Activity log** — new DB table (`license_gate_log`: `id`, `created_at`,
    `type`, `user_id`, `email`, `product_id`, `license_id`, `site_url`,
    `ip`, `data` JSON) plus an admin WP_List_Table screen ("License Gate →
    Log") with filters by type, site, date range and free search. Event
    types logged everywhere we already hook: purchase (started/completed/
    failed/abandoned), license (created/renewed/expired/deleted), site
    (activated/deactivated), update requests (served/denied), portal
    (login, registration, key resend), emails sent. Retention setting
    (e.g. auto-purge after N days) + CSV export.
13. **Boilerplate sweep** — remove unused base-class helpers (`html_title()`,
    `print_table_body()`, `get_attachment_data()`, `get_media_html()`) and
    their Squiz.Commenting debt.
14. **Product reviews UI** — the rich-data rendering already turns rated
    comments (comment meta `rating`, int 1–5) on the description post into
    JSON-LD `aggregateRating` + `review[]` (today managed only via WP-CLI /
    the comments screen). Add a **Reviews tab on the product edit form**:
    list rated comments on the description post, add/edit/remove reviews
    with a star rating, and per-product control (e.g. exclude unrated
    testimonials). Closes the Google Rich Results "missing review /
    aggregateRating" optional warnings with manageable data entry.

## Privacy (pending decision)

15. **Wipe site URLs of retained licenses** on GDPR erasure — billing-hold
    rows currently keep their activations (site URLs); a one-line change to
    also remove them, awaiting approval.

## Bigger future items

16. **Client plugin** — the reference WordPress client consuming
    activate/check/deactivate and the update endpoint (the server API is
    complete; no client has been built).
17. **Customer portal expansion** — purchase history, invoice downloads,
    support tier (per-customer features that would give the customer role its
    first real capability).
18. **License key hashing option** — keys are stored plain by design (admin
    re-display and re-delivery); evaluate a hash mode only if requirements
    change.
