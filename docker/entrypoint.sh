#!/bin/sh
set -eu

php /var/www/html/database/migrate.php --wait=30
exec apache2-foreground "$@"
