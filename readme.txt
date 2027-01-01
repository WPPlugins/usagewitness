=== UsageWitness - What Really Runs on Your Site ===
Contributors: claudy44
Tags: plugins, audit, usage, cleanup, performance
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Watches your site at work for weeks and tells you, plugin by plugin, what really acts. It never says "remove".

== Description ==

Most sites carry plugins nobody remembers installing. Tools that scan your content can tell you whether a shortcode is still used, but they cannot tell you whether a plugin actually does something while visitors browse, while you work in the admin, or while scheduled tasks run.

This plugin watches the site at work and counts, per plugin and per day:

* scripts and stylesheets actually printed in pages;
* shortcodes and dynamic blocks actually rendered, and on which public pages;
* hooks on wp_head and wp_footer that actually write something in the page;
* its admin screens opened, its AJAX actions and REST routes served;
* its scheduled tasks run (including through WP-CLI when WP-Cron is disabled);
* its part in login checks.

After a few weeks, Tools > UsageWitness gives each plugin a verdict (Active, Discreet, Silent, Deactivated) with what was seen and over how long. Weak signals (a hook that does nothing visible, a file loaded on every admin screen) prove that a plugin takes part, never that it is useful: they are never enough for "Active".

The report never tells you to remove anything. It tells you what it saw. You decide.

= Privacy =

Nothing leaves your site. The plugin stores aggregated counters only (day, plugin, signal, context, detail such as a hook name or a public page path) in one database table. It stores no IP address, no user, no visitor data. Days older than 60 days are erased automatically, and uninstalling the plugin removes the table and its options.

= Known limits =

* What a plugin does while it loads, before WordPress fires its first hooks, stays out of sight. A firewall or a country blocker that filters visitors this early may show as Silent or Discreet while it works hard.
* A plugin that only acts on a rare event (a login, a payment, a yearly task) needs that event to happen during the observation.
* WP-CLI commands other than "wp cron event run" are not observed.
* Seeing which hooks write in the page relies on the output buffer WordPress provides since version 6.9. On older versions, this signal may be missing and such a plugin may show as Discreet.
* It has not been tested on multisite networks.

== Installation ==

1. Install and activate the plugin.
2. Use your site as usual for two or three weeks.
3. Open Tools > UsageWitness.

== Frequently Asked Questions ==

= Does it slow my site down? =

It counts in memory during each request and writes once at the end, in a single query. It was tried on two live sites, for six weeks and three weeks: no slowdown could be clearly measured.

= How big does its table get? =

It depends on traffic and on the number of plugins. On a classifieds site with 34 plugins and about 60,000 requests in three weeks, it stayed under 10 MB. Each night, past days keep the 20 most viewed page paths per plugin and group the rest as "other pages". The table stops growing at 100,000 rows, and the report tells you if that happens.

= Can it break a page? =

Every collection step is guarded: an error stops the counting for that request and the page goes on. Errors are kept for the report when the database still answers; if the database connection itself fails, the error only appears in your PHP error log.

== Screenshots ==

1. The report after 23 days on a real site: for each plugin, a verdict (Active, Discreet or Silent), what the witness saw and in which contexts.
2. Details of a plugin seen as Discreet: hooks only, on admin screens and when media are added or deleted, nothing that shows on a page.
3. The end of the report, with the CSV export and the known limit, stated plainly.

== Changelog ==

= 1.0.2 =
* The plugin no longer opens any output buffer: it reads the one WordPress provides (6.9 and later).
* Smaller table index. If the table cannot be created, the report says so and a new attempt is made every hour.

= 1.0.1 =
* Report styles are loaded the WordPress way, and page paths are cleaned before they are counted.

= 1.0.0 =
* First public release.

= 0.6.1 =
* Past days keep the 20 most viewed page paths per plugin; the rest is grouped as "other pages", so the table no longer grows with the size of the site.
* Fixed plurals in the report ("1 day out of 22").

= 0.6.0 =
* New public name: UsageWitness.

= 0.5.0 =
* Files loaded in the admin are now a weak signal: a script printed on every admin screen no longer makes a plugin "Active".
* Longer prefix (temoin_) for functions, options and hooks.
* All texts translatable; French translation included.
* Known limits stated in the report.

= 0.4.0 =
* Hooks on wp_head and wp_footer that write in the page are counted as a strong signal.
* Login checks are counted as a strong signal.

= 0.3.0 =
* Scheduled tasks run through WP-CLI are observed.
* Verdicts count days per context.
