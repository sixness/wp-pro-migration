# WP Pro Migration

WordPress plugin by **WP Pro Design**. Back up, move and restore a whole WordPress site as a **standard .zip file** — with scheduled backups to **Google Drive** and **Dropbox**.

- **Export** the database and wp-content (themes, plugins, uploads) into one .zip that opens in any unzip tool. Skip media, themes, plugins, revisions, spam or transients if you like.
- **Download** backups from the Backups list (the backup folder itself is blocked from the web).
- **Import with no size limit** — the file is uploaded in small pieces, so `upload_max_filesize` doesn't matter.
- **Migrate between domains**, folders, http/https and table prefixes: URLs, paths and the prefix are replaced automatically, also inside serialized data (Elementor, widgets, theme options) and JSON.
- **Safe import**: the database goes into staging tables first and is swapped in only at the very end.
- **Maintenance page** during imports, built from Site Info (WP Pro Hotel Schema / ACF) or typed in, served before the database loads; a maintenance mode switch; and **Coming soon** for sites whose Home page is still empty.
- **Big sites**: work is done in short, resumable slices; ZIP64 for files and archives over 4 GB.
- **Scheduled backups** (twice a day / daily / weekly / monthly) running in the background, with retention and email reports.
- **Google Drive & Dropbox**: upload, list, copy back to the server, delete.
- **WP-CLI**: `wp pro-migration export | import <file> | list | run-schedule | upload <file> --to=gdrive,dropbox`.
- **Updates from GitHub Releases** — "Update now" appears on the Plugins page.

Requires WordPress 5.6+, PHP 7.4+, the mysqli driver, and the PHP zip extension (ZipArchive) for importing. Multisite is not supported yet.

## Install

1. Download `wp-pro-migration.zip` from the [latest release](https://github.com/sixness/wp-pro-migration/releases/latest).
2. WordPress admin → **Plugins → Add New → Upload Plugin** → choose the zip → **Install Now** → **Activate**.
3. Open **Pro Migration** in the admin menu.

## Moving a site

1. Old site: **Pro Migration → Export → Create backup → Download .zip**.
2. New site: fresh WordPress + WP Pro Migration → **Import** → choose the .zip.
3. Log in with an account from the old site, then **Settings → Permalinks → Save**.

## Connecting Google Drive / Dropbox

Each site uses your own free developer app, so files go straight from the server to your account. The **Schedule & Cloud** tab shows the steps and the Redirect URI (`/wp-admin/admin-post.php`).

- **Google Drive**: enable *Google Drive API*, create an OAuth client (*Web application*), and **Publish app** on the consent screen — apps left in *Testing* are disconnected by Google after 7 days. Scope `drive.file`: the plugin only sees files it created.
- **Dropbox**: Scoped *App folder* app with `files.metadata.read`, `files.content.write`, `files.content.read`, `account_info.read`. Redirect URI must be https.

WP-Cron only runs when the site gets visits — on quiet sites add a real cron job for `wp-cron.php`, or run `wp pro-migration run-schedule` from the server's cron.

## What's inside a backup .zip

- `package.json` — source URL, paths, table prefix, versions, options
- `database.sql` — one statement per line, table names use the placeholder `__WPPM_PREFIX__`
- `wp-content/…` — the files

## Releasing a new version

1. In `wp-pro-migration.php` bump **both** the `Version:` header and `WPPM_VERSION` to the same number (and `Last Updated` / `WPPM_UPDATED`).
2. Add a `## X.Y.Z — YYYY-MM-DD` section at the top of `CHANGELOG.md`.
3. Commit to `main`.

The **Release** workflow then builds `wp-pro-migration.zip`, creates Release `vX.Y.Z` with the changelog notes and attaches the zip. Sites pick it up within ~6 hours, or immediately via **Check for updates** under the plugin name.

## License

GPL-2.0-or-later
