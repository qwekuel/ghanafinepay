#!/usr/bin/env bash
# One command demo: SQLite + fake Paystack checkout. No MySQL, no keys, no Composer.
set -e
cd "$(dirname "$0")"
PORT="${PORT:-8000}"
export DB_DRIVER=sqlite DEMO_MODE=1 ANPR_API_KEY=demo-key APP_URL="http://localhost:$PORT"
php demo.php
echo "Open http://localhost:$PORT  (Ctrl+C to stop)"
php -S "0.0.0.0:$PORT" -t public public/router.php
