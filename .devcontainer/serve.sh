#!/usr/bin/env bash
# Runs on every codespace start: make sure the API and the apps are listening
# on 0.0.0.0:8000, then print the public URL to open.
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

if [ -n "${CODESPACE_NAME:-}" ] && [ -n "${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN:-}" ]; then
  echo ""
  echo "=============================================================="
  echo "  افتح اللينك ده:"
  echo "  https://${CODESPACE_NAME}-8000.${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN}/"
  echo ""
  echo "  الراكب:  .../rider/"
  echo "  الكابتن: .../driver/"
  echo "  الدخول:  rider@test.com / password123"
  echo "=============================================================="
  echo ""
fi
