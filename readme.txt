=== WP Pro Migration ===
Contributors: wpprodesign
Tags: backup, migration, scheduled backup, google drive, dropbox
Requires at least: 5.6
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later

Back up, move and restore a whole WordPress site as a standard .zip file.

== Description ==

* One-click export of the database and wp-content (themes, plugins, uploads, mu-plugins) into ONE standard .zip that opens in any unzip tool.
* Download the .zip from the Backups list (streamed through WordPress — the backup folder itself is blocked from the web).
* Import with no upload size limit: the file is uploaded in small pieces, so upload_max_filesize does not matter.
* Moves between domains, folders, http/https and different table prefixes: URLs, file paths and the prefix are replaced automatically, including inside serialized data (widgets, page builders, theme options) and JSON-escaped URLs.
* Safe import: the database is first loaded into staging tables (wppmtmp_*). The live database is only swapped at the very end, so a failed import does not break the current site's database.
* Big sites: every step runs in short slices (default 12 seconds) and resumes, so PHP time limits are not a problem. ZIP64 is used automatically for archives or files over 4 GB.
* Maintenance page for visitors while an import runs (details from Site Info), a maintenance mode switch, and a Coming soon page for sites whose Home page is still empty.
* Scheduled backups: twice a day, daily, weekly or monthly at a chosen time; runs in the background (no browser needed).
* Google Drive and Dropbox: send scheduled or manual backups to the cloud (resumable chunked uploads), list cloud backups, copy one back to the server to restore it, delete.
* Retention: keep the newest N automatic backups on the server and in each cloud storage; optionally delete the server copy after upload. Backups made by hand are never deleted automatically.
* Email after every backup or only when something goes wrong.
* WP-CLI: `wp pro-migration export`, `import <file>`, `list`, `run-schedule`, `upload <file> --to=gdrive,dropbox`.

== What is inside the .zip ==

* package.json — source site URL, paths, table prefix, versions and options
* database.sql — one SQL statement per line; table names use the placeholder __WPPM_PREFIX__
* wp-content/… — the exported files

Not included: WordPress core files and wp-config.php (the destination keeps its own), cache and other backup plugins' folders.

== Moving a site ==

1. On the old site: Pro Migration → Export → Create backup → Download .zip.
2. On the new site: install a fresh WordPress, install and activate WP Pro Migration.
3. Pro Migration → Import → choose the .zip → Import.
4. Log in with a username and password from the old site, then open Settings → Permalinks and click Save.

== Connecting Google Drive / Dropbox ==

Each site uses your own free developer app, so files go straight from your server to your account. The Schedule & Cloud tab shows the exact steps and the Redirect URI to paste (wp-admin/admin-post.php).

* Google Drive: enable "Google Drive API", create an OAuth client (Web application), and click "Publish app" on the consent screen — apps left in Testing are disconnected by Google after 7 days. The plugin uses the drive.file scope: it can only see files it created.
* Dropbox: create a Scoped "App folder" app with files.metadata.read, files.content.write, files.content.read and account_info.read. The redirect URI must be https.

Importing a backup keeps this site's own cloud connections and schedule.

== Reliable schedules ==

WP-Cron only runs when the site gets visits. On quiet sites add a real cron job, e.g. every 10 minutes: wget -q -O /dev/null "https://example.com/wp-cron.php?doing_wp_cron"
Or run `wp pro-migration run-schedule` from the server's cron.

== Developer filters ==

* `wppm_time_budget` (int seconds, default 12) — length of each work slice.
* `wppm_export_excludes` (array) — folders under wp-content never exported.
* `wppm_export_rows_per_query` (int, default 2000).
* `wppm_cloud_chunk_size` (bytes, default 8 MB).
* `wppm_watchdog_seconds` (int, default 200) — how long the cron watchdog works when background requests are blocked.

== Limitations (1.0.0) ==

* Multisite is not supported.
* Backups made by other plugins (.wpress etc.) cannot be imported.
* Requires the PHP zip extension (ZipArchive) to import, and the mysqli driver.

== Changelog ==

= 1.2.0 =
* New: maintenance page during imports (from Site Info or typed in), served before the database loads.
* New: maintenance mode switch and Coming soon mode for sites whose Home page is still empty.

= 1.1.2 =
* Fix: large files are backed up and restored in pieces over several requests (no more HTTP 500 on big files).
* Cache/DB drop-ins are no longer exported or restored.
* Shows the real PHP error in the dialog if a request fails.

= 1.1.1 =
* Fix: upload pieces now fit the server's real PHP limits, and shrink automatically if the server refuses one.

= 1.1.0 =
* New: scheduled backups with background runner, retention and email reports.
* New: Google Drive and Dropbox destinations (upload, list, copy back to server, delete).
* New: "Also upload to" on manual backups and an upload button per backup.
* Import keeps this site's cloud connections and schedule.

= 1.0.0 =
* First release.
