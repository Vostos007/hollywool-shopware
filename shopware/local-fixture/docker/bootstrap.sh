#!/usr/bin/env bash
# One-shot install + seed inside the web container.
set -euo pipefail

cd /var/www/html
export COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER_HOME=/tmp/composer-home
mkdir -p "${COMPOSER_HOME}"
# Pinned shopware/production:6.7.12.1 — ignore only advisories that block fixture install (see README).
# Package rules keep advisories visible in audit unless an existing ignore-id matches.
# They unblock the pinned Shopware packages and Twig, whose upgrade shopware/conflicts blocks.
# Composer applies each rule by package name, so drop these rules when the pin above changes.
cat > "${COMPOSER_HOME}/config.json" <<'EOF'
{
  "config": {
    "policy": {
      "advisories": {
        "ignore-id": [
          "PKSA-gh7h-hhy4-byg7",
          "PKSA-6r8f-nxsb-67bq",
          "PKSA-cv56-2228-pzr6",
          "PKSA-mwt3-h9tv-kx78",
          "PKSA-mckv-s5hg-868k",
          "PKSA-hp6n-n4kz-21wk",
          "PKSA-p9gd-j6gr-6f9t",
          "PKSA-tfq6-ydd8-dhbf",
          "PKSA-v6ry-d7gg-9dnc",
          "PKSA-dq27-x2jc-ksbp",
          "PKSA-szz8-81wy-3x8z",
          "PKSA-hs2m-ms65-2zgg",
          "PKSA-2xyw-sdzb-ywxg",
          "PKSA-k9x8-rxqp-rkb4",
          "PKSA-hjpc-r7p2-zyfx"
        ],
        "ignore": {
          "shopware/core": {"on-audit": false, "reason": "local sf-01 stand only: composer ignores this by package name, remove it when the pinned version changes"},
          "shopware/administration": {"on-audit": false, "reason": "local sf-01 stand only: composer ignores this by package name, remove it when the pinned version changes"},
          "shopware/storefront": {"on-audit": false, "reason": "local sf-01 stand only: composer ignores this by package name, remove it when the pinned version changes"},
          "twig/twig": {"on-audit": false, "reason": "local sf-01 stand only: shopware/conflicts blocks the patched Twig versions, remove it when the pinned version changes"}
        }
      }
    }
  }
}
EOF

if [[ ! -x bin/console ]]; then
  echo "[sf-01] composer create-project shopware/production:6.7.12.1..."
  composer create-project "shopware/production:6.7.12.1" /tmp/sf01-scaffold --no-interaction
  cp -r /tmp/sf01-scaffold/. .
  echo "[sf-01] bump twig/twig to a patched release (Shopware allows ^3.26)..."
  if ! composer require "twig/twig:^3.31" --no-interaction --with-all-dependencies; then
    echo "[sf-01] twig upgrade failed; continuing on scaffold default" >&2
  fi
fi

mkdir -p config/packages config/packages/dev src
cp /opt/hollywool/config/services.yaml config/services.yaml
cp -r /opt/hollywool/config/packages/. config/packages/
if [[ -f config/bundles.php ]]; then
  grep -v Elasticsearch config/bundles.php > config/bundles.php.sf01
  mv config/bundles.php.sf01 config/bundles.php
fi
cp -r /opt/hollywool/src/. src/
# The V109 seed command autowires HollywoolProjects services, which do not exist before the
# plugins are installed: with it in src/ system:install cannot build the container. bin/up
# copies it back after the plugin install (backlog f3b24c67).
rm -f src/Command/Sf01SeedV109DemoCommand.php
composer dump-autoload --no-interaction

if [[ ! -f install.lock ]]; then
  echo "[sf-01] running system:install..."
  bin/console system:install --basic-setup --shop-name "Hollywool Fixture" --shop-email fixture@example.test --shop-locale en-GB --shop-currency EUR --force
fi

echo "[sf-01] bootstrap done (plugins + seed run after web starts)"
