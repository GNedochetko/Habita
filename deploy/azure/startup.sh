#!/bin/sh
set -eu
HABITA_ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$HABITA_ROOT"
# Apply the public-directory and photo restrictions even if database preparation fails.
cp deploy/azure/nginx.conf /etc/nginx/sites-available/default
nginx -t
service nginx reload
php scripts/cloud-prepare.php
