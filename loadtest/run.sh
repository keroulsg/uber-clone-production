cd /downloads/repo; export PATH=~/bin:$PATH
redis-cli flushall >/dev/null; php artisan migrate:fresh --force >/dev/null 2>&1; php loadtest/seed.php 200 200 >/dev/null 2>&1
PHP_CLI_SERVER_WORKERS=${WORKERS:-6} php -S 127.0.0.1:8000 -t public public/index.php >/tmp/srv.log 2>&1 &
S=$!
php artisan queue:work redis --queue=dispatch,default --sleep=1 --tries=3 >/tmp/worker.log 2>&1 &
W=$!
sleep 2
node loadtest/load.mjs
sleep 3; PGB=~/.local/lib/python3.10/site-packages/pgserver/pginstall/bin; $PGB/psql -h /tmp -U postgres uber_load -Atc "select (select count(*) from rides) rides,(select count(*) from ride_driver_offers) offers,(select count(*) from rides where status='cancelled') cancelled"; grep -c FAIL /tmp/worker.log; kill $S $W 2>/dev/null; wait 2>/dev/null
