=== AB Free Theme Plugin ===
Contributors: absiddikshakib
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPL-2.0-or-later

Searchable WordPress theme/plugin catalog with a free request and delivery system.

== Description ==

Visitors search a catalog of 11,220 WordPress themes and plugins on a page
(shortcode: [ab_free_theme_plugin]), see whether an item is available, and
request it for free with their name and email. After email confirmation the
admin is notified, uploads the ZIP once from the request screen, and the
system emails the visitor a private download link that expires after a set
number of days and downloads.

Uploaded files are kept in a protected library: later verified requests for
the same item are delivered automatically without admin work.

Misuse tracking: each person can receive a maximum of 3 free files
(configurable), tracked by email address, IP address and WhatsApp number.
The admin Tracking screen shows top requesters and IP addresses, and an
admin can grant a person +3 more from any request screen.

There is no payment option. Files are stored in a deny-all private uploads
folder with random names and are only served through hashed, expiring
download tokens.

== Installation ==

1. Upload the plugin ZIP in WordPress Admin > Plugins > Add New > Upload.
2. Activate it.
3. Create a page (for example "Free Theme Plugin", slug free-theme-plugin)
   containing the shortcode [ab_free_theme_plugin] and publish it.
4. Check Free Theme Plugin > Settings for the notification email, download
   expiry, max downloads and max free files per person.

== Changelog ==

= 1.2.0 =
* Import / Export screen: full backup ZIP (all user data, allowances, settings and library files), data JSON and requests CSV export; merge or replace-all import with duplicate skipping.

= 1.1.1 =
* Sticky search bar now has a solid background so results do not show through it.

= 1.1.0 =
* Per-person limit (default 3 free files) tracked by email, IP and WhatsApp.
* Admin Tracking screen and per-request person history.
* Admin can grant a person +3 more.

= 1.0.0 =
* Catalog search, free request form, email confirmation, admin ZIP upload,
  automatic private download-link delivery and file library.
