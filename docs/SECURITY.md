# Security

What the code does, what was checked, and what you must do on the server. Run `php artisan security:check` on the production box: it fails while a required item below is wrong.

## In the code (tested in tests/Feature/SecurityPassTest.php and SecurityHardeningTest.php)

| Area | What is done |
|---|---|
| Brute force, credential stuffing | Login locks after 5 failures per account and per IP+account for 15 minutes (`LOGIN_MAX_ATTEMPTS`, `LOGIN_LOCK_MINUTES`). Locked replies are `429 LOGIN_LOCKED` with `Retry-After`, even for the right password. A good login clears the counter. Route throttles stay on register, login, OTP send/verify, forgot/reset password. |
| OTP abuse | Resend wait 60 s, 5 verify attempts, 10 minute life (config/otp.php), plus the route throttles. The `log` OTP driver is refused in production. |
| IDOR / isolation | Every ride, receipt, bid, chat, ticket, payment, InstaPay and document endpoint checks that the caller is a party to the record or an admin. Fixed in this pass: `GET /rides/track-driver/{id}` gave any rider the live position of any online captain. It now needs that captain to be on the rider's own live ride (403 otherwise). `GET /ratings/rider/{id}` used "has any role" as the admin test, it now requires the admin role. |
| Roles | `role_or_profile` guards rider and captain routes, `admin` guards `/admin/*` and reports. Tested: a rider cannot call admin or captain endpoints. |
| Admin audit log | Every state-changing admin call (POST/PUT/DELETE under `/admin`) writes an `admin_action` audit row with actor, method, path, status, IP and the input key names (never values). Money and moderation actions also write their own detailed rows. |
| Mass assignment | Controllers pass validated or explicit arrays. Models with `$guarded = []` (journal, tours, intercity, hex overrides, penalties) are only ever written from explicit arrays in code. New models use `$fillable`. |
| Input size and pagination | JSON bodies over 256 KB get 413 (`MAX_JSON_KB`). Page sizes are capped at 100. Uploads: images only, 2 to 5 MB, stored on the private disk with random names, served only through authorised endpoints. |
| GPS spoofing | Captain pings outside Egypt are refused (422). An implied speed over 250 km/h between two pings is refused (`LOCATION_IMPLAUSIBLE`) and logged to the security log. Rides must start and end inside the Cairo and Giza service areas (server side). |
| Fake bookings / captains | Max 5 open scheduled rides per rider, booking throttled to 5/min, idempotency keys on booking, cancel, complete, settlements. Captains need approved documents. Bonus and loyalty ignore self-booked, cancelled, tiny, and farmed (same pair, more than 2 a day) trips. |
| Races on money and seats | Ride acceptance locks the ride row and the captain row, so a captain cannot get two live rides and a ride cannot get two captains. Dispatch holds a per-ride lock so two workers cannot create two offers. Seat booking is row locked. The journal and loyalty/bonus awards have unique keys, so a retry cannot pay twice. |
| Replay | `Idempotency-Key` header on the money and state-changing POSTs: same key and body replays the stored answer, same key and a different body is 422. |
| Real-time channels | `routes/channels.php`: ride and chat channels only for the rider and the assigned captain, captain channels only for that captain, the live-location channel only for the captain or the rider on his live ride, rider channel only for that rider. Authorisation goes through Sanctum. |
| Tokens | Sanctum tokens expire after 30 days, logout deletes the token, suspended and blocked users are refused by `not_suspended`. |
| Headers | API responses: `Content-Security-Policy: default-src 'none'`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Cache-Control: no-store`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Resource-Policy`, `Cross-Origin-Opener-Policy`, and HSTS on HTTPS. |
| Errors | SQL errors are masked on `/api/*` and logged server side. Errors are `{success:false, message, code}`. |
| Logging | Failed logins, lockouts, teleporting captains, reused InstaPay proofs, repeated disputes and shared InstaPay numbers go to `storage/logs/security.log` (daily, 60 days). Audit rows hide passwords, tokens, OTPs. |
| Secrets | No keys, `.env` files or credentials are committed (scan of tracked files found none). `.env.example` has no real values. |
| Dependencies | `composer audit` had 50 advisories in 12 packages (guzzle, commonmark, dompdf, symfony/*, laravel/framework patch level and others). Updated within the allowed ranges: now "No security vulnerability advisories found". Re-run it in CI. |

## You must do on the server (checklist)

1. HTTPS only. Put the API behind a reverse proxy or CDN with a valid certificate. Redirect http to https. Set `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`.
2. `APP_ENV=production`, `APP_DEBUG=false`, a fresh `APP_KEY`, `php artisan config:cache route:cache`.
3. `TRUSTED_PROXIES` = your proxy or CDN IPs, so rate limits and the audit log see real client IPs, and HTTPS is detected. Without it every user looks like the proxy and shares one rate limit.
4. `CORS_ALLOWED_ORIGINS` = the exact admin web origin. The mobile apps do not need CORS.
5. Change or delete the demo accounts (`admin@test.com` and friends, password `password123`). Never run `DemoSeeder` in production. `security:check` fails while they exist.
6. A real OTP provider (Twilio or an Egyptian SMS gateway). Never `OTP_DRIVER=log` in production.
7. Postgres and Redis on a private network, not exposed to the internet. Strong passwords, TLS if they are on another host. Redis needs a password.
8. Cache, queue and rate limits on Redis (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`), run `queue:work --queue=dispatch,default` under a supervisor, run the scheduler every minute.
9. WAF and DDoS: put Cloudflare (or similar) in front. Turn on bot fight mode and a rate rule for `/api/v1/auth/*` (for example 20 per minute per IP) as a second layer. The app already limits, but the CDN stops floods before PHP.
10. fail2ban: ban IPs that cause many 401/429 on `/api/v1/auth/login`, or many 4xx on the web server log. Alert on `storage/logs/security.log` lines `login_locked_out`, `gps_teleport_rejected`, `instapay_repeated_disputes`, `instapay_proof_reused`.
11. Web server limits: `client_max_body_size 6m` (uploads are at most 5 MB), request and read timeouts, hide server version, disable directory listing, block everything except `public/`.
12. Backups: nightly `pg_dump` (or managed point-in-time recovery), kept 30 days, stored off the server and encrypted. Back up `storage/app` (documents, InstaPay proofs). Do a restore test once a month. A backup you never restored is not a backup.
13. Firewall: only 80/443 open to the world, SSH by key only and ideally restricted by IP.
14. Rotate the GitHub token and any provider keys that were ever pasted in chat. Keep secrets in the host's secret store, not in the repo.
15. Monitoring: uptime check on `/up`, error tracker (Sentry or similar), disk and queue-length alerts. A growing `dispatch` queue means offers are late.

## Known gaps (honest list)

- No penetration test was run. The checks above are code review plus automated tests.
- Rate limits use the cache store. On the `array` or `file` store (single process) they are weaker. Use Redis in production.
- Registration is throttled per IP (5/min) but there is no CAPTCHA. A CDN bot rule is the practical fix.
- Sanctum tokens are not bound to a device. A stolen token works until logout or the 30 day expiry.
- InstaPay: there is no InstaPay API, so the platform cannot verify that a transfer happened. It records who claims what, keeps proof privately, and gives the admin a queue. Proof screenshots can be faked, which is why reuse of the same image is flagged.
- The Flutter apps were not part of this backend pass.
