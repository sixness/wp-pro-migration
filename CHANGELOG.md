# Changelog

## 1.2.0 — 2027-01-01
- New: maintenance page for visitors during an import, with logo, background photo, heading, message, optional countdown, contact buttons (phone, email, LINE, booking) and social icons. Details come from Site Info (WP Pro Hotel Schema or ACF Site Info fields), or are typed in.
- The page is saved as a ready-made page and served through WordPress's own maintenance mode, before the database and plugins load, so it keeps showing while the database is being replaced. Logged-in users, wp-admin, login, cron and REST are not affected. An import that stops for an hour re-opens the site by itself.
- New: maintenance mode switch, to show the page any time.
- New: Coming soon — show the page in place of a Home page that is still empty (Automatic), or on the whole site (Always).
- Previews for both pages; "Maintenance ON" / "Coming soon ON" in the admin bar.

## 1.1.2 — 2026-12-18
- Fix: import could stop with HTTP 500 ("critical error") while restoring files. Large files (videos, big databases) are now written in pieces over several requests, both when creating and when restoring a backup, so no single request runs into the server's time limit. Helps sites of 10–20 GB.
- Server-specific drop-ins (`object-cache.php`, `advanced-cache.php`, `db.php`) are no longer exported or restored — another server's cache drop-in can take a site down.
- If PHP stops during a backup or import (time limit, memory, broken file), the dialog now shows the real PHP error instead of "critical error", and Retry continues where it stopped.

## 1.1.1 — 2026-12-18
- Fix: importing could stop with "The server rejected the upload chunk" on servers whose real upload limit is lower than what WordPress reports. The piece size now comes from PHP's own upload_max_filesize / post_max_size, and if the server still refuses a piece, the upload automatically retries with smaller pieces (down to 256 KB).
- The error message now shows the server's upload limits.

## 1.1.0 — 2026-12-18
- Scheduled backups: twice a day, daily, weekly or monthly at a chosen time, run in the background (no browser needed). "Run backup now" button with live progress.
- Google Drive and Dropbox destinations: resumable chunked uploads, list backups in the cloud, copy one back to the server to restore it, delete.
- "Also upload to" on manual backups, and an upload button for every backup in the list.
- Retention: keep the newest N automatic backups on the server and in each cloud storage; optionally delete the server copy after upload. Backups made by hand are never deleted automatically.
- Email report after every backup, or only when something goes wrong.
- Importing a backup keeps this site's own cloud connections and schedule.
- Updates from GitHub Releases ("Update now" on the Plugins page, "Check for updates" link).
- WP-CLI: `run-schedule` and `upload`.

## 1.0.0 — 2026-12-18
- First version: export database + wp-content into one standard .zip (ZIP64), protected download, chunked import with no size limit, URL / path / table-prefix replacement that is safe for serialized data, staging tables swapped in at the end, maintenance page, WP-CLI `export` / `import` / `list`.
