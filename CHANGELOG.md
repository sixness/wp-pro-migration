# Changelog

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
