#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
printf 'New administrator password (12–72 bytes): '
IFS= read -rs password
printf '\nRepeat password: '
IFS= read -rs confirmation
printf '\n'
if [[ "$password" != "$confirmation" ]]; then
  unset password confirmation
  echo 'Passwords do not match.' >&2
  exit 1
fi
printf '%s\n' "$password" | docker compose --env-file .env.local -f compose.local.yaml exec -T web php /var/www/html/vipv-reset-admin.php
unset password confirmation
