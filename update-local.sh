#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
git pull --ff-only
compose=(docker compose --env-file .env.local -f compose.local.yaml)
"${compose[@]}" up -d --no-build --no-deps web
"${compose[@]}" exec -T -u root web sh -ec '
  d=/var/lib/vipv-secrets
  test -d "$d"
  if [ ! -e "$d/master.key" ]; then
    umask 077
    php -r "if(file_put_contents(\x27/var/lib/vipv-secrets/master.key\x27,random_bytes(32))!==32)exit(1);"
  fi
  test "$(wc -c < "$d/master.key")" -eq 32
  chown www-data:www-data "$d/master.key"
  chmod 400 "$d/master.key"
'
"${compose[@]}" exec -T web sh -ec '
  php -l portal.php
  php -l design/defaulttheme/tpl/lhuser/login.tpl.php
  php -l vipv-icon.php
  php -l vipv-reset-admin.php
  php -l lib/vipv/accounts.php
  php -l lib/vipv/remnawave.php
  php -l lib/vipv/rw-secrets.php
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
echo "Update complete. Refresh the browser."
