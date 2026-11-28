#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
git pull --ff-only
compose=(docker compose --env-file .env.local -f compose.local.yaml)
"${compose[@]}" exec -T web sh -ec '
  php -l portal.php
  php -l lib/vipv/accounts.php
  php -l modules/lhuser/portalaccounts.php
  php -l modules/lhuser/module.php
  php -l modules/lhchat/module.php
  php -l modules/lhchat/portalinbox.php
  php -l design/defaulttheme/tpl/pagelayouts/parts/sidemenu/sidemenu.tpl.php
  find cache/compiledtemplates -maxdepth 1 -type f -name "*.php" -delete
'
echo "Update complete. Refresh the browser."
