=== Lostcopse ===
Contributors: woodbetweenstudio
Donate link: https://woodbetweenstudio.gumroad.com
Tags: 404, redirect, logs, monitor, 301
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight 404 logging with CSV export and simple 301/302 redirects. IP addresses are not stored. Nothing is sent off-site.

== Description ==

Lostcopse keeps a short, honest record of paths that 404 on your site so you can fix the important ones. From the same Tools screen you can add a 301 or 302 redirect and export the log as CSV.

It is built to stay small: a 404 log, a CSV export, and a handful of careful same-site redirects on one Tools screen.

= Free features =

* Log unique 404 paths with a hit count, last referrer, and first/last seen times
* Export the log as CSV
* Create and delete 301 or 302 redirects from a 404 path to a safe local target
* Optional retention (delete log rows after a number of days)
* Optional skip of logged-in administrators and `/favicon.ico`
* Open redirects are rejected: targets must be a path starting with `/` or a URL on the same site
* IP addresses are not stored

= Optional Pro add-on =

A separate Pro plugin, available on [Gumroad](https://woodbetweenstudio.gumroad.com/l/lostcopse-pro), can add suggested targets from your published content, regex redirects, and an opt-in weekly email digest of the top 404s. That add-on is not bundled in this directory plugin and is not required for the free features above.

= Privacy =

The plugin stores paths, optional query strings, and the last referrer. It does not store IP addresses or user agents. It does not send data to Wood Between Studio or to any third party.

= Support =

woodbetweenstudio+plugins@mail.grokbot.com

== Installation ==

1. Upload the `lostcopse` folder to `/wp-content/plugins/`, or install the zip through Plugins → Add New → Upload Plugin.
2. Activate the plugin.
3. Visit Tools → Lostcopse after some 404s have occurred, or add a redirect by hand.
4. Optionally set how long log rows are kept.

== Frequently Asked Questions ==

= Does this lock features unless I pay? =

No. Logging, CSV export, and simple redirects are all included. Pro is a separate plugin that only adds extras.

= Will it slow my site down? =

Each 404 writes one database upsert. Redirect lookups are a single indexed query on the request path. There is no front-end script and no external request.

= Why is my 404 missing? =

Logged-in administrators are ignored by default so your own typo tests do not fill the log. Turn that setting off if you want to capture them. `/favicon.ico` is also ignored by default.

= Does it collect visitor personal data? =

It stores the request path, an optional query string, and the last referrer. It does not store IP addresses.

== Screenshots ==

1. The Tools → Lostcopse screen, showing the 404 path log with hit counts and last-seen times, the add-redirect form, a saved 301 redirect, and retention settings.

== Changelog ==

= 1.0.2 =
* Use a short hash unique key for the 404 log table so activation succeeds on older MySQL setups with the 767-byte InnoDB index limit.

= 1.0.1 =
* Remove WordPress.org directory icon assets from the plugin package.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.2 =
Fixes log-table creation on older MySQL configurations.

= 1.0.1 =
Directory icon assets removed from the plugin package.

= 1.0.0 =
Initial release.
