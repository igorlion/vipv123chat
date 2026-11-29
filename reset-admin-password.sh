#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
printf 'Новый пароль администратора (от 8 символов): '
IFS= read -rs password
printf '\nПовтори пароль: '
IFS= read -rs confirmation
printf '\n'
if [[ "$password" != "$confirmation" ]]; then
  unset password confirmation
  echo 'Пароли не совпадают.' >&2
  exit 1
fi
printf '%s\n' "$password" | docker compose --env-file .env.local -f compose.local.yaml exec -T web php /var/www/html/vipv-reset-admin.php
unset password confirmation
