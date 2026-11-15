#!/bin/sh
set -e

# Cache configuration, routes, and views for production speed
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Configure Apache port dynamically from Render's $PORT (default to 80)
PORT="${PORT:-80}"
sed -i "s/Listen [0-9]*/Listen $PORT/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost \*:$PORT>/" /etc/apache2/sites-available/*.conf

# Run the queue worker in the background
php artisan queue:work --tries=3 --sleep=3 --timeout=90 &

# Run the scheduler worker in the background
php artisan schedule:work &

# Start Apache in the foreground
exec apache2-foreground
