#!/bin/sh
set -eu

php-fpm -D
exec nginx -c /etc/nginx/nginx.prod.conf -g "daemon off;"
