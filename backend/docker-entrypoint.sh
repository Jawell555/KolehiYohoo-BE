#!/bin/sh
set -e

# Cache configuration, routes, and views for production speed
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Start Apache in the foreground
exec apache2-foreground
