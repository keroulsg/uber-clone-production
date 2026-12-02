# Run the backend on your own PC (no server)

Goal: the API runs on your PC, and the Flutter apps on your phone talk to it over your home Wi-Fi.
No Postgres and no Redis needed. Everything below uses SQLite (one file) and the database queue.

The steps were run and checked on Linux with a fresh clone of this branch: migrate, seed, login for the three roles,
booking a ride, and the queue worker offering it to a driver. They were not run on Windows itself.
The commands are the same on Windows; only the installation of PHP differs.

## 1. Install the tools

You need PHP 8.3 or newer (8.4 is what the tests use), Composer, and Git. Node.js is only needed for the React web page.

**Windows, easiest: Laravel Herd** (https://herd.laravel.com). It installs PHP, Composer and Node together.
Pick PHP 8.4 in Herd. Then use a normal PowerShell window for every command below.

PHP extensions that must be on: `sqlite3`, `pdo_sqlite`, `mbstring`, `openssl`, `curl`, `fileinfo`, `zip`, `gd`.
Herd has them. If you install PHP by hand, enable them in `php.ini` by removing the `;` in front of each `extension=` line.
Check with `php -m`. Add `intl` and `bcmath` too if Composer complains.

**Windows, alternative: WSL2** (Ubuntu). Everything works as on Linux. Reaching it from the phone needs one more step, see section 8.

## 2. Get the code

```
git clone https://github.com/keroulsg/uber-clone-production.git
cd uber-clone-production
git checkout phase2
composer install
```

## 3. Configure

```
copy .env.example .env
php artisan key:generate
type nul > database\database.sqlite
```
(Mac/Linux/WSL: `cp .env.example .env` and `touch database/database.sqlite`.)

The defaults already fit a local run: SQLite, `APP_ENV=local`, database queue and cache, log mailer.
Two lines are worth knowing in `.env`:
- `QUEUE_CONNECTION=database`. Keep it. Do not use `sync`: driver offers expire on a delayed job, and `sync` ignores the delay.
- `OTP_DRIVER` is empty, so in local mode OTP codes are written to `storage/logs/laravel.log` instead of sent by SMS.

## 4. Create the tables and the test data

```
php artisan migrate
php artisan db:seed --class=DemoSeeder
```

The demo seeder only runs when `APP_ENV=local`. It is safe to run again. It creates (password for all: `password123`):

| Role | Email | Where |
|---|---|---|
| Admin | admin@test.com | |
| Rider | rider@test.com | |
| Driver (online, approved, Economy) | driver@test.com | Zamalek, Cairo (30.0600, 31.2400) |
| Driver 2 (Economy) | driver2@test.com | Dokki, Giza |
| Driver 3 (Comfort) | driver3@test.com | Giza |

It also creates the Cairo and Giza service areas, the Economy / Comfort / Premium / Motorcycle vehicle types,
the feature flags, cancellation reasons, and three intercity routes from Cairo (Alexandria, Ain Sokhna, Hurghada).
Login is by email and password.

Use pickup and destination points inside Cairo or Giza (for example Zamalek 30.06, 31.24 and Giza 30.0131, 31.2089).
Anything outside is refused with OUTSIDE_SERVICE_AREA.
Phones report their real GPS. If you test from elsewhere, use an emulator location in Cairo, or the drivers will not be near you.
Drivers stay "online" at the seeded spot until the driver app sends its own location.

## 5. Start everything (one PowerShell window each, from the project folder)

```
php artisan serve --host=0.0.0.0 --port=8000
```
`--host=0.0.0.0` is what lets your phone reach it. Without it only your PC can.

```
php artisan queue:work --queue=dispatch,default --tries=1 --sleep=1
```
This is the worker that sends ride offers to drivers. Without it a booked ride just sits at "searching".
The `--queue=dispatch,default` part matters: dispatch jobs run on the `dispatch` queue.

```
php artisan schedule:work
```
Only needed to test scheduled rides. It releases them to drivers about 10 minutes before pickup.

Check it works from the PC: open http://localhost:8000/up in a browser.

## 6. Realtime (needed for instant ride updates)

`.env.example` now ships with `BROADCAST_CONNECTION=reverb` and the local keys below. Start the websocket server (below) or the apps will see offers and status changes late.
If an old `.env` still says `BROADCAST_CONNECTION=log`, nothing is pushed live.
Pushes are sent inside the request (no queue), so they arrive in tens of milliseconds. `--sleep=1` on the worker only affects delayed jobs (offer expiry, retries).

In `.env`, change the existing `BROADCAST_CONNECTION=log` line to `reverb` (edit it, do not add a second line), and add:
```
REVERB_APP_ID=local
REVERB_APP_KEY=localkey
REVERB_APP_SECRET=localsecret
REVERB_HOST=YOUR_PC_LAN_IP
REVERB_PORT=8080
REVERB_SCHEME=http
```
Then in a fourth window:
```
php artisan reverb:start --host=0.0.0.0 --port=8080
```
and restart `serve` and `queue:work` after editing `.env`. The Flutter apps use the same key (`localkey`), host and port 8080, over `ws://`.
Server start was checked; a live Flutter connection was not.

## 7. Find your PC's address and point the apps at it

```
ipconfig
```
Look under "Wireless LAN adapter Wi-Fi" for `IPv4 Address`, for example `192.168.1.23`.
The apps' API base URL is then:

```
http://192.168.1.23:8000/api/v1
```
Test it first from the phone's browser: `http://192.168.1.23:8000/up`. If that opens, the apps will connect.
The phone and the PC must be on the same Wi-Fi (not a guest network, not mobile data).
Your IP can change after a router restart. If the apps stop connecting, run `ipconfig` again.

Android blocks plain `http://` by default in release builds. Debug builds usually allow it.
If the app can't connect while the phone browser can, tell the Flutter side to allow cleartext traffic for this address.

## 8. Windows Firewall and WSL

First time you run `php artisan serve`, Windows asks to allow it on the network. Choose **Private networks**.
If you missed it, open PowerShell as Administrator:
```
netsh advfirewall firewall add rule name="Ride API" dir=in action=allow protocol=TCP localport=8000,8080
```
Make sure Wi-Fi is set to a **Private** network (Settings, Network, Wi-Fi, your network, Network profile).
Remove the rule when you are done: `netsh advfirewall firewall delete rule name="Ride API"`.

WSL2: by default the phone cannot reach it. On Windows 11 add this to `C:\Users\YOU\.wslconfig`, then run `wsl --shutdown`:
```
[wsl2]
networkingMode=mirrored
```
Then use the Windows IP from `ipconfig`, as above. Easiest for a beginner is to skip WSL and use Herd.

## 9. Quick test without the apps

```
curl -X POST http://localhost:8000/api/v1/auth/login -H "Accept: application/json" -H "Content-Type: application/json" -d "{\"email\":\"rider@test.com\",\"password\":\"password123\"}"
```
The answer has `data.token`. Send it as `Authorization: Bearer TOKEN`. The full list of endpoints is `docs/openapi.yaml`.

## 10. Start over

Stop the servers, delete `database\database.sqlite`, create the empty file again (section 3), then run migrate and the seeder.

## Limits of this setup
- It is for testing only. Do not expose the port to the internet.
- SOS texts to emergency contacts need Twilio. Locally the SOS alert is stored and shown to admins, and the SMS step records a `notify_error`.
- Payments are cash or InstaPay only. The demo has no real payments.
- Fares use straight-line distance times 1.3 by default (`ROUTING_DRIVER=straight_line`), so no internet or map key is needed. Set `ROUTING_DRIVER=osrm` for road distances.
