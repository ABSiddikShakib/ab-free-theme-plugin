# AB Free Theme Plugin

A WordPress plugin that turns a page into a searchable catalog of 11,220 WordPress themes and plugins with a free request and delivery system. Live at [absiddikshakib.com/free-theme-plugin](https://absiddikshakib.com/free-theme-plugin/).

## How it works

1. A visitor searches the catalog and sees whether a theme or plugin is **Available**.
2. They click **Request free** and enter their name and email. No payment, no account.
3. The system emails them a confirmation link. After they confirm, the admin gets a notification email.
4. The admin opens the request in **WP Admin → Free Theme Plugin → Requests**, uploads the ZIP once, and clicks **Upload & send**.
5. The system emails the visitor a private download link that expires after 7 days and allows a maximum of 5 downloads (both configurable).
6. Uploaded files stay in a protected library, so later verified requests for the same item are delivered automatically without admin work.

## Misuse tracking

- Each person can receive a maximum of **3 free files** (configurable).
- A person is tracked by **email address, IP address and WhatsApp number**, so changing only the email does not reset the limit.
- Verified pending and delivered requests count toward the limit; a 4th request is blocked automatically.
- The admin **Tracking** screen shows top requesters and IP addresses (an IP using several different emails is flagged as a misuse signal).
- An admin can grant a person **+3 more** from any request screen.

## Security

- Files are stored in a deny-all private uploads folder (`wp-content/uploads/abftp-private/`) with random names and `0600` permissions.
- Downloads are served only through hashed, expiring tokens with a download-count limit.
- Only valid `.zip` files are accepted for upload; admin actions require `manage_options` and nonces.
- Request form has a honeypot, per-IP and per-email rate limits, and email confirmation before the admin is notified.
- Item name/category are verified server-side against the bundled catalog, not trusted from the browser.

## Installation

1. Upload the plugin ZIP in **WordPress Admin → Plugins → Add New → Upload Plugin** and activate it.
2. Create a page (for example "Free Theme Plugin", slug `free-theme-plugin`) containing the shortcode `[ab_free_theme_plugin]` and publish it.
3. Check **Free Theme Plugin → Settings**: notification email, download link expiry, max downloads per link, auto-deliver from library, max free files per person, and the search page slug.

## Catalog data

`assets/catalog.json` contains 11,220 items (7,556 plugins, 3,672 themes) with name, slug, category and category names, fetched from the public WorldPressIT sitemap/REST API. The search UI does instant multi-token substring search with a fuzzy fallback, All/Themes/Plugins filters, result counts and 50-per-page pagination — no external libraries.

## Import / Export

**WP Admin → Free Theme Plugin → Import / Export**

- **Full backup ZIP** — all requests/user data, tracking allowances, settings and the actual library ZIP files. Use it to move or restore the whole system.
- **Data JSON** — all user data and settings without the library files.
- **Requests CSV** — spreadsheet-friendly export of all requester data.
- **Import** accepts the ZIP, JSON or CSV. *Merge* adds new records and skips duplicates (nothing deleted); *Replace all* wipes current data first for a full restore and requires a confirmation tick.

Exports contain personal data and download-token hashes — keep them private.

## Requirements

- WordPress 6.0+
- PHP 7.4+

## Author

**AB Siddik Shakib** — Bangladesh-based freelance web developer and marketing specialist working remotely worldwide, focusing on marketing, SEO, website development, and AI/workflow automation.
[absiddikshakib.com](https://absiddikshakib.com/)

## License

GPL-2.0-or-later
