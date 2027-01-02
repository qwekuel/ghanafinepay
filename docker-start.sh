#!/bin/sh
# Starts the web server. Online (APP_ENV=hosted) it also prepares the database, because free hosts give no command line.
set -e
if [ "$APP_ENV" = "hosted" ]; then
  tries=0
  until php -r 'require "config/db.php"; db();' 2>/dev/null; do
    tries=$((tries + 1))
    if [ "$tries" -ge 30 ]; then echo "Cannot reach the database. Check the DB_ settings."; break; fi
    sleep 2
  done
  if [ "$RESET_DEMO" = "1" ]; then
    echo "RESET_DEMO=1: erasing and reloading the sample data. Remove this setting afterwards."
    php seed.php --fresh || echo "The sample data was not loaded. See the message above."
  else
    php seed.php || echo "The database is not ready. See the message above."
  fi
fi
# The host chooses the port; 80 everywhere else
sed -ri "s/^Listen .*/Listen ${PORT:-80}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT:-80}>/" /etc/apache2/sites-available/000-default.conf
exec apache2-foreground
