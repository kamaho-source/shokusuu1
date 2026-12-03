#!/bin/bash
set -euo pipefail

CONTAINER_NAME="${1:?コンテナ名を指定してください}"

docker exec "$CONTAINER_NAME" sh -eu -c '
    for dir in /var/www/html/kamaho-shokusu/tmp /var/www/html/kamaho-shokusu/logs; do
      mkdir -p "$dir"
      chown -R www-data:www-data "$dir"
      find "$dir" -type d -exec chmod 2770 {} +
      find "$dir" -type f -exec chmod 0660 {} +
    done
  '
