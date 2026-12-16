#!/bin/sh
set -e

# Pastikan volume dapat ditulis oleh PHP (volume baru kadang dimiliki root).
chown -R www-data:www-data /var/www/storage/files /var/lib/php/sessions
chmod 750 /var/www/storage/files

# Terapkan migrasi database & buat super admin pertama (aman dijalankan berulang).
php /var/www/backend/bin/migrate.php

exec "$@"
