# Live snapshot - 21 December 2026

This branch is the code that was running on the Byethost server (`htdocs`) at 21:48 on 21 December 2026, taken file by file from the server itself, not from any earlier backup.

## What is here

- `app/`, `config/`, `database/`, `routes/`, `resources/`, `bootstrap/`, `composer.json` - copied from `/htdocs` exactly as they were.
- `public/` - the whole public tree: `index.php`, `landing.html`, `site/`, `terms/`, `privacy/`, `cancellation/`, `join/`, `admin/` (built SPA), `rider/` and `driver/` (the built Flutter web apps, 43 files each, `main.dart.js` included as it runs, with the 10% commission text patched in), `sounds/`, `.htaccess`.
- `.htaccess` at the repository root - the file that runs in the `htdocs` root on Byethost (also kept in `deploy/byethost/`).
- `backups/code-backup-2026-12-21.zip`, `backups/rider-backup-2026-12-21.zip`, `backups/driver-backup-2026-12-21.zip` - the three archives taken on the server that morning, unmodified. Note they are older than the live tree: the rider/driver archives are 43-file web builds whose `index.html`, `version.json` and icons differ from the live ones, so use the live `public/rider` and `public/driver` in this branch as the truth.

## What is deliberately not here

- `.env` - holds the database password, `APP_KEY` and mail credentials.
- `bootstrap/cache/config.php` - the compiled config cache, which embeds the same secrets.
- `vendor/` - Composer dependencies, reproducible from `composer.lock`.
- `storage/` - logs, sessions and uploaded rider/driver documents (real user data).
- `public/download/*.apk` - the two release APKs, 71 MB each.
- `data/`, `dokkan/`, `dokkan-old/`, `shop/` - other sites in the same hosting account, unrelated to Go.

## Not in this repository at all, but running on the server

Nothing: every PHP file under `app/`, `config/`, `database/` and `routes/` on the server is in this branch. The only server-side state that is not a file is the database itself (settings rows and the demo ride used for the fare test).
