#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
# Re-execute the updated script from the beginning; bash may otherwise
# continue reading an old or partially replaced script after git pull.
if [ "${1:-}" != "--after-pull" ]; then
  git pull --ff-only
  exec bash "$0" --after-pull
fi
compose=(docker compose --env-file .env.local -f compose.local.yaml)
"${compose[@]}" up -d --no-build --no-deps web
"${compose[@]}" exec -T -u root web sh -ec '
  d=/var/lib/vipv-secrets
  test -d "$d"
  grep -q " $d " /proc/self/mountinfo || { echo "Missing persistent secrets volume" >&2; exit 1; }
  if [ ! -e "$d/master.key" ]; then
    umask 077
    t=$(mktemp "$d/.master.XXXXXX")
    head -c 32 /dev/urandom > "$t"
    test "$(wc -c < "$t")" -eq 32
    ln "$t" "$d/master.key" 2>/dev/null || test -f "$d/master.key"
    rm -f "$t"
  fi
  test "$(wc -c < "$d/master.key")" -eq 32
  chown www-data:www-data "$d/master.key"
  chmod 400 "$d/master.key"
'
"${compose[@]}" exec -T -u www-data web php -r 'require "lib/vipv/rw-secrets.php"; vipvSecretKey(); echo "Encryption key readable", PHP_EOL;'
"${compose[@]}" exec -T web sh -ec '
  php -l portal.php
  php -l design/defaulttheme/tpl/lhuser/login.tpl.php
  php -l vipv-icon.php
  php -l vipv-reset-admin.php
  php -l lib/vipv/accounts.php
  php -l lib/vipv/remnawave.php
  php -l lib/vipv/rw-secrets.php
  php -l lib/vipv/support.php
  php -l lib/vipv/rw-events.php
  php -l lib/vipv/rw-history.php
  php -l lib/vipv/rw-collector.php
  php -l modules/lhuser/portalinfrastructure.php
  php -l modules/lhuser/portalsettings.php
  php -l modules/lhuser/portalprofile.php; php -l modules/lhuser/portalaccounts.php
  php -l modules/lhuser/module.php
  php -l modules/lhchat/module.php
  php -l modules/lhchat/portalinbox.php
  php -l modules/lhfile/downloadfile.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/sidemenu/sidemenu.tpl.php
  php -l design/defaulttheme/tpl/pagelayouts/main.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/page_head_css.tpl.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/top_menu.tpl.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/page_head_logo_back_office.tpl.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/path.tpl.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/page_head.tpl.php
  find cache/compiledtemplates -maxdepth 1 -type f -name "*.php" -delete
'
"${compose[@]}" up -d --no-build --no-deps metrics-collector
"${compose[@]}" restart metrics-collector
"${compose[@]}" ps metrics-collector
echo "Update complete. Refresh the browser."
