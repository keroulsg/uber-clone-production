# Go on Render Free (test only)

Prepared on branch `deploy/render-free-test` (cut from `phase2`). Nothing is deployed, no account
resource exists yet, and nothing here costs money.

## Shape

| Piece | Where | Cost |
|---|---|---|
| Laravel API + admin React app | one Render **Free** web service (Docker, Frankfurt) | $0 |
| Postgres | **Neon** free project (external, so it survives Render restarts) | $0 |
| Uploads | container disk by default, or any S3-compatible bucket | $0 |
| APKs | GitHub releases / Firebase App Distribution | $0 |

Render's own free Postgres was deliberately not used: it expires 30 days after creation and cannot
be backed up. Neon's free project does not expire.

## Render Free limits that shape this setup

Read from <https://render.com/docs/free> on 6 Dec 2026:

- Spins down after 15 minutes without inbound traffic; the next request takes about a minute.
- Ephemeral filesystem: anything written to disk is lost on redeploy, restart or spin-down.
- No shell access and no one-off jobs: migrations and demo data have to run from the container
  entrypoint.
- No cron jobs on Free: Laravel's scheduler does not run.
- Outbound SMTP ports 25/465/587 are blocked: no mail can leave the service.
- 0.1 CPU / 512 MB RAM, 750 instance hours per workspace per month.

## What this branch adds

- `render.yaml` - the Blueprint: one free Docker web service, health check `/up`, env var list.
- `deploy/render/Dockerfile` - PHP 8.4 + Apache image that builds the React admin app and serves
  the API on `$PORT`. The VPS stack in `deploy/` is untouched.
- `deploy/render/apache-vhost.conf`, `deploy/render/entrypoint.sh` - port handling, `migrate
  --force` at boot, optional demo seed at boot.
- `config/filesystems.php` - `UPLOADS_DRIVER=s3` sends the private and public upload disks to one
  S3-compatible bucket. Unset, behaviour is exactly as before.
- `database/seeders/DemoSeeder.php` - `DEMO_SEED_ALLOWED` lets the seeder run on a non-local test
  server (there is no shell to run it by hand) and `DEMO_PASSWORD` replaces the public
  `password123`.

## Deploy steps

1. **Neon** (free, no card): create a project, copy the *pooled* connection string. It must carry
   `sslmode=require`.
2. **Render** (free, no card): New -> Blueprint -> repo `keroulsg/uber-clone-production`, branch
   `deploy/render-free-test`. Render reads `render.yaml`.
3. Fill the secrets it asks for (`sync: false` in `render.yaml`):
   - `APP_KEY` - `php artisan key:generate --show`, or any `base64:` + 32 random bytes.
   - `APP_URL` - `https://<service-name>.onrender.com`
   - `DB_URL` - the Neon connection string from step 1.
   - `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS` - the same `https://<service>.onrender.com`
     (no scheme in the Sanctum one).
   - `DEMO_PASSWORD` - a real password, not `password123`.
   - `DEMO_SEED` - `1` for the first deploy only.
4. First deploy: the entrypoint runs `migrate --force`, then seeds the demo data.
5. Set `DEMO_SEED` to `0` (or delete it) so later cold starts do not re-seed.
6. Open `https://<service>.onrender.com` and sign in as `admin@test.com` with `DEMO_PASSWORD`.

## Demo accounts

From `database/seeders/DemoSeeder.php`: `admin@test.com`, `rider@test.com`, and the captain
accounts created there, all with `DEMO_PASSWORD`. Phone logins in the apps need an OTP; with
`OTP_DRIVER=log` the code is printed in the Render log stream (Logs tab).

## Env vars, and why

| Var | Value | Why |
|---|---|---|
| `APP_ENV` | `staging` | `LogOtpSender` throws in `production`; see the OTP note below. |
| `APP_DEBUG` | `false` | Never show stack traces on a public URL. |
| `DB_CONNECTION` / `DB_URL` / `DB_SSLMODE` | `pgsql` / Neon string / `require` | Neon requires TLS. |
| `SESSION_DRIVER`, `CACHE_STORE` | `database` | No Redis on Free. |
| `QUEUE_CONNECTION` | `sync` | No worker process, and a worker would eat the whole free instance. |
| `LOCATION_STORE` | `database` | Redis geo index is optional; database works. |
| `BROADCAST_CONNECTION` | `log` | Reverb cannot be exposed on a single-port free service. |
| `MAIL_MAILER` | `log` | SMTP ports are blocked by Render. |
| `OTP_DRIVER` | `log` | No SMS provider; the code lands in the log stream. |
| `PUSH_DRIVER` | `log` | No Firebase credentials in the repo. |
| `TRUSTED_PROXIES` | `*` | Render terminates TLS; without it Laravel builds `http://` URLs. |
| `ROUTING_DRIVER`, `OSRM_BASE_URL`, `PLACES_BASE_URL` | osrm, public OSRM, Photon | Real distances and address search. |

## What does not work on this setup

- **Live push.** No websockets, so the captain app gets no live ride offers and the dashboard map
  does not update by itself. The REST API still works. Fixing it needs either Pusher Channels
  (free tier, app-side config change) or a paid Render instance running Reverb.
- **Scheduled commands.** No cron on Free, so none of these run: `rides:release-scheduled`,
  `rides:check-stationary` (the "is the captain still there" check), `rides:generate-recurring`,
  `drivers:expiry-reminders`, `bonuses:award`, `backup:run`, `backup:verify`.
- **Uploads survive only with `UPLOADS_DRIVER=s3`.** Otherwise avatars, captain documents and
  InstaPay proofs disappear on every restart or spin-down.
- **No shell.** Anything that needs `artisan` by hand has to become an env-driven step or a route.

## Not verified

- The Docker image has never been built or run: there is no Docker in the sandbox it was written
  in. Expect to fix small things on the first build.
- The whole stack has never been deployed or opened in a browser.
- `php -l` was not available either; the changed PHP files were parsed with a PHP parser
  (php-parser) and are syntactically valid, but their runtime behaviour is unverified.
