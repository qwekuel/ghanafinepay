#!/bin/sh
# Starts the web server. Online (APP_ENV=hosted) it also prepares the database, because free hosts give no command line.
set -e

# Runs beside the web server and waits as long as needed, so the database may start later than the site
prepare_database() {
  tries=0
  until reason=$(php -r 'require "config/db.php"; try { db(); } catch (Throwable $e) { echo $e->getMessage(); exit(1); }' 2>&1); do
    if [ $((tries % 15)) -eq 0 ]; then echo "Waiting for the database at ${DB_HOST:-localhost}:${DB_PORT:-3306}. $reason"; fi
    tries=$((tries + 1))
    sleep 2
  done
  if [ "$RESET_DEMO" = "1" ]; then
    echo "RESET_DEMO=1: erasing and reloading the sample data. Remove this setting afterwards."
    set -- --fresh
  fi
  if php seed.php "$@"; then echo "Database ready."; else echo "The sample data was not loaded. See the message above."; fi
}
if [ "$APP_ENV" = "hosted" ]; then prepare_database & fi

# The host chooses the port; 80 everywhere else
sed -ri "s/^Listen .*/Listen ${PORT:-80}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT:-80}>/" /etc/apache2/sites-available/000-default.conf
exec apache2-foreground
