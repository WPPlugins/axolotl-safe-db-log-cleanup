=== Axolotl Safe DB Log Cleanup ===
Contributors: medienvirus
Tags: database, cleanup, logs, action scheduler, performance
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Clean up the log, session and temporary tables of other plugins – with a preview, a switch per table and a fixed catalogue of tables.

== Description ==

Security, SEO, mail and scheduling plugins write logs into tables of their own: Solid Security, Action Scheduler (WooCommerce and many others), Rank Math, Post SMTP, Borlabs Cookie and more. These tables grow for years and are rarely emptied by the plugins themselves.

**Axolotl Safe DB Log Cleanup** removes old rows from exactly these tables – and nothing else. It never touches posts, pages, options, post meta, users or files.

**How it keeps you safe**

* **Fixed list of tables.** Only tables from a built-in catalogue are cleaned. There is no free input of table names.
* **Entries with a date column are cleaned by age.** Most entries are logs. The catalogue names exactly one date column for each of them, and only rows older than your retention are deleted. If the column is missing or has a different type (for example after an update of the other plugin), the entry is skipped and the log says why.
* **Entries without a date column are only emptied with an extra switch.** A few entries have no date column at all: caches, statistics, sessions and one debug log. They are marked "empty completely" in the Tables tab and can only be emptied as a whole – and only while "Empty tables without a date column completely" is switched on. This switch is off after installation.
* **Orphaned rows are found through a fixed key.** Post SMTP log meta is only deleted when its log entry no longer exists.
* **Preview.** Counts with the same conditions as the real run and shows, table by table, how many rows would be deleted. Nothing is changed.
* **A switch per table.** Proof and analytics data are off by default: the Borlabs Cookie consent log, the Post SMTP email log, the Rank Math Search Console history and the Download Monitor report data.
* **Tables of inactive plugins are only shown,** never cleaned.
* **Backup confirmation** before every manual run, and a log of every run.

**Tables in the catalogue**

* Solid Security: log, temporary entries, expired lockouts, dashboard events
* Action Scheduler: logs, completed/failed/canceled actions (pending actions are never touched), orphaned claims
* WooCommerce: expired sessions
* Rank Math: 404 log, redirection cache (empty completely), Search Console history (off by default)
* Post SMTP: email log (off by default), orphaned log meta
* Borlabs Cookie: consent log v2 and v3 (off by default), statistics (empty completely), error log (empty completely)
* WordPress Download Manager: download statistics, expired sessions
* Download Monitor: download log (legacy), sessions (empty completely), daily report data (off by default)
* Elementor Pro: form actions log
* WP Fusion: log
* WP RSS Aggregator: log

**Free features**

* Manual cleanup with a retention of 3, 7, 15 or 30 days, or all entries.
* Scheduled cleanup every 1–30 days at a fixed time.
* Preview (dry run) with the number of rows per table.
* Switch per table, log of the last run.

**Premium add-on**

A separate premium add-on from medienvirus, not hosted on WordPress.org, adds an automatic backup of the deleted rows with one-click restore and your own retention values (for example 60, 90 or 365 days). The free plugin is fully usable on its own. [More about the premium add-on](https://medienvirus.de/axolotl-safe-db-log-cleanup-premium/)

== External services ==

This plugin does not connect to any external service. It sends no data to third parties, loads no external scripts or fonts and sets no cookies. All work happens in your own database.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it from the Plugins screen.
2. Activate the plugin.
3. Open **Log Cleanup** in the admin menu.
4. Check the **Tables** tab, then run the **Preview**.
5. Make sure you have a current database backup, then start the cleanup – or switch on the scheduled cleanup.

== Frequently Asked Questions ==

= Do I need a backup? =

Yes. Deleted rows are gone. The plugin asks you to confirm a current database backup before every manual run. Run the scheduled cleanup shortly after your regular backup.

= Does it delete anything outside the listed tables? =

No. Only tables from the built-in catalogue are cleaned, and only when the plugin that owns the table is active. Posts, pages, options, meta data, users and files are never touched.

= Why is the consent log of Borlabs Cookie off by default? =

It is your proof of consent under the GDPR. Switch it on only when you know how long you have to keep it, and set the retention accordingly.

= What happens if another plugin changes its table? =

Every entry that is cleaned by age has one fixed date column in the catalogue. If the column is missing or its type does not fit, the entry is skipped and the log tells you why. Nothing is guessed. Entries without a date column are never cleaned by age: they are only emptied completely, and only while the switch "Empty tables without a date column completely" is on.

= Does it work on multisite? =

The plugin cleans the tables of the site it runs on (with that site's table prefix). On a multisite network, activate and run it per site.

= Can developers add tables? =

Yes, with the filter `axsdlc_plan`. Table names must start with the site's table prefix and contain only letters, digits and underscores.

== Screenshots ==

1. The tables tab: one switch per table, the fixed date column (or "empty completely") and the state.
2. The preview: how many rows each table would lose.
3. Manual cleanup with backup confirmation and the log of the last run.
4. Scheduled cleanup.

== Changelog ==

= 2.0.2 =
* Readme and admin texts now describe both kinds of entries clearly: cleaned by a fixed date column, or emptied completely only with the extra switch.
* Translations are no longer bundled; they come from translate.wordpress.org.

= 2.0.1 =
* Fix: the switches no longer show an extra native checkbox next to them.
* The admin page links to the page of the optional premium add-on (hidden while the add-on is active).

= 2.0.0 =
* New name and slug: axolotl-safe-db-log-cleanup. Settings of version 1.x are taken over automatically.
* Preview (dry run) is now part of the free plugin.
* One switch per table; one fixed date column for every entry that is cleaned by age.
* Consent log, email log and Search Console history are off by default; Rank Math link data and the WP Rocket cache were removed from the catalogue.
* Tables of inactive plugins are only shown.
* All queries use prepared statements with identifier placeholders.
* Translatable, with German (informal and formal).

== Upgrade Notice ==

= 2.0.0 =
New slug and a safer catalogue. Settings of version 1.x are taken over; deactivate and delete the old version afterwards.
