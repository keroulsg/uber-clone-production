#!/usr/bin/env bash
# Runs on every codespace start: make sure the API is listening on 0.0.0.0:8000.
set -euo pipefail

cd "$(dirname "$0")/.."

if pgrep -f "artisan serve" >/dev/null 2>&1; then
  echo "[go] already serving"
else
  echo "[go] serving on 0.0.0.0:8000"
  nohup php artisan serve --host=0.0.0.0 --port=8000 > /tmp/go-serve.log 2>&1 &
  sleep 3
fi

curl -s -o /dev/null -w "[go] GET /up -> %{http_code}\n" http://127.0.0.1:8000/up || true
