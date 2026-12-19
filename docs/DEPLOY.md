# Deploying Go (one server)

Status: the files in `deploy/` were written but **not built or run** (no Docker in the development sandbox). The application itself is tested (suite on SQLite and Postgres). Expect to fix small things on the first `docker compose build`.

## Render, free, for a trial on a phone

The root `Dockerfile` and `render.yaml` are for a host that swaps containers. One image serves the API, the admin page, the queue worker and the scheduler.

**What was verified here** (PHP 8.4.23, real Postgres 16.2, the same commands the image runs): `composer install --no-dev`, `npm ci && npm run build` for the admin page, `config:cache`, all 70 migrations on Postgres, `storage:link`, the demo seeder with two finished rides, `GET /up` 200, login for the three roles, the captain's earnings (97 EGP, 1 trip, 10.78 commission debt) and the admin revenue report (237.05 EGP, 23.71 commission).

**Not verified**: an actual `docker build` / `docker run` of this image, Render itself, and the free-tier limits in practice. Nobody has deployed this yet.

### What the server needs

| Item | Value | Why |
|---|---|---|
| PHP | 8.4 (8.3 works, 8.4 is what the tests use) | `composer.json` asks for `^8.3`, the framework for `^13.8` |
| PHP extensions | `pdo_pgsql`, `mbstring`, `openssl`, `curl`, `fileinfo`, `gd` (freetype + jpeg), `zip`, `intl`, `bcmath`, `pcntl`, `exif`, `opcache` | `pcntl` is for the queue worker, `gd` for image uploads and the PDF report, `intl`/`bcmath` for money and dates. The image installs all of them |
| Database | Postgres 15 or newer, 1 GB is plenty for a trial | The app is tested on Postgres and SQLite. **MySQL is not tested**: the migrations use no MySQL syntax, but nothing has run against MySQL |
| RAM | 512 MB minimum, 1 GB comfortable | Apache + PHP + a queue worker + the scheduler in one container |
| Disk | none needed beyond the image | The container disk is wiped on every deploy, so uploads (captain documents, avatars, InstaPay receipts) do not survive a redeploy |
| Redis | not needed | Session, cache, queue and driver positions all work in the database |

### Steps on Render

1. Push `phase2`. Render reads `render.yaml` (New > Blueprint) or set up New > Web Service > Docker with `./Dockerfile`.
2. Fill the three values left blank in the blueprint: `APP_KEY` (`php artisan key:generate --show`), `APP_URL` (`https://<service>.onrender.com`) and `SANCTUM_STATEFUL_DOMAINS` (the same host without `https://`).
3. First boot runs the migrations and, with `SEED_DEMO=true`, the demo data: `admin@test.com`, `rider@test.com`, `driver@test.com`, `driver2@test.com`, `driver3@test.com`, password `password123`, plus two finished cash rides.
4. Check `https://<service>.onrender.com/up` returns 200, then the admin page on `/`.

### What the container does on boot

`docker/entrypoint.sh`: Apache listens on `$PORT`; `storage:link`; `config:cache`; `migrate --force` (retries for 30 s while the database wakes); the demo seeder when `SEED_DEMO=true`; then supervisor starts Apache, `queue:work --queue=dispatch,default` and `schedule:work`, plus `reverb:start` when `REVERB_ENABLED=true`.

`route:cache` is skipped on purpose: `routes/web.php` serves the admin page through a closure, and Laravel cannot cache closure routes.

### Addresses to give the apps

- API base: `https://<service>.onrender.com/api/v1`
- Health: `https://<service>.onrender.com/up`
- Admin page: `https://<service>.onrender.com/`
- WebSockets, only when Reverb is on: `wss://<service>.onrender.com`, path `/app`, port 443

### Free tier limits that will be noticed

- The service sleeps after 15 minutes without traffic; the first request after that takes about a minute. While it sleeps the queue worker and the scheduler are stopped too, so a booked ride waits and a scheduled ride is not released on time.
- Render's free Postgres is deleted 30 days after creation. The data is disposable by design; move to a paid database or another provider before then.
- Live push is off (`BROADCAST_CONNECTION=log`): the API answers, the apps have to poll for the ride stage. To turn Reverb on set `REVERB_ENABLED=true` and `BROADCAST_CONNECTION=reverb`, fill `REVERB_APP_ID/KEY/SECRET`, and give the container 1 GB.
- Uploads are lost on redeploy (no persistent disk on the free plan, and the S3 adapter is not installed).

## One server with Docker (the `deploy/` stack)

## What you need
- A VPS (2 vCPU, 4 GB RAM is a sane start for a pilot) with Docker, a domain, and its DNS A record pointing at the server. Caddy gets the HTTPS certificate by itself.
- No payment gateway is involved: cash and the captain's InstaPay number only.

## Steps
1. `cp deploy/.env.production.example .env` and fill every `change-me`. `APP_KEY`: `docker compose run --rm app php artisan key:generate --show`.
2. `docker compose -f deploy/docker-compose.yml up -d --build`
3. `docker compose -f deploy/docker-compose.yml exec app php artisan migrate --force` (additive migrations only; never `migrate:fresh`).
4. Create the first admin (do not run the demo seeder in production; it refuses outside `APP_ENV=local`).
5. `docker compose -f deploy/docker-compose.yml exec app php artisan security:check` and fix every required item.
6. Point the apps at `https://YOUR_DOMAIN/api/v1` and Reverb at `wss://YOUR_DOMAIN` port 443 (Caddy proxies `/app`).

## Backups
`backup:run --verify` runs daily at 03:00 (scheduler container) and `backup:verify` at 09:00 (fails loudly if the newest dump is damaged or older than 26 hours). Dumps are gzip plus sha256 in `storage/app/backups`, kept 14 days. A backup on the same disk is not a backup: set `BACKUP_DISK` to an S3-compatible disk (Cloudflare R2, Backblaze B2, Wasabi) for an off-server copy. Restore: `gunzip -c go-DATE.sql.gz | psql -U go go` into an empty database, then `php artisan migrate --force`. Test a restore once before launch.
Verified: dump and checksum on SQLite (test) and on a real Postgres dump. Not verified: the S3 copy, a full restore drill.

## Push notifications (Firebase)
`PUSH_DRIVER=log` by default (nothing leaves the server). To turn push on: create a Firebase project, download the service-account JSON key (Project settings, Service accounts), put it on the server outside the repo, set `PUSH_DRIVER=fcm`, `FCM_PROJECT_ID`, `FCM_CREDENTIALS=/path/key.json`. The apps register their token at `POST /devices` (body token, platform). Verified with faked Google endpoints only; never sent a real push.

## Monitoring
Set up an uptime check on `https://YOUR_DOMAIN/up` (UptimeRobot, Better Stack: free tiers) and watch `storage/logs/security-*.log`. For error tracking pick Sentry or similar; not wired.

## Not done
Load test on production-like hardware, Postgres tuning, server hardening (firewall, SSH keys, unattended upgrades), log shipping, a staging environment.

## Free map and routing (no per-use fees)
Checked live: OpenFreeMap (`https://tiles.openfreemap.org/planet`) serves free vector tiles with no key; the public OSRM demo (`router.project-osrm.org`) answered a Cairo route. Neither is a production promise: the OSRM demo server is for light testing only.
- **Map tiles**: OpenFreeMap (free, no key, no signup) for vector tiles in the apps. For full control, self-host later. Do not use `tile.openstreetmap.org` for a production app (its usage policy forbids heavy use).
- **Routing, ETA, distance**: self-host OSRM with the Egypt extract from Geofabrik (`https://download.geofabrik.de/africa/egypt-latest.osm.pbf`; file size not checked). Needs about 2 to 4 GB RAM to prepare (`osrm-extract`, `osrm-partition`, `osrm-customize`) and 1 GB or so to serve; it runs well on the same VPS. Then set `ROUTING_DRIVER=osrm` and `OSRM_BASE_URL=http://osrm:5000` in the backend `.env` (already supported, falls back to straight line if it is down). The apps can call the backend for ETAs or use the same OSRM through the backend.
- **Place search**: Photon (`PLACES_BASE_URL`). The public server is fair-use; self-hosting Photon with an Egypt-only index needs its search index download and about 2 to 8 GB disk, and is the heavier of the three. Fine to start on the public one for a pilot.
- Realistic order: tiles from OpenFreeMap now, OSRM self-hosted before launch, Photon self-hosted when traffic grows. All three are free software and free data (OpenStreetMap, credit required: "(c) OpenStreetMap contributors").
Not verified: a self-hosted OSRM or Photon run (not done in the sandbox).
