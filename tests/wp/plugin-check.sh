#!/usr/bin/env bash
# WordPress.org's Plugin Check against the plugin as it will ship: the files .distignore keeps, in a folder
# named after the wp.org slug (the text domain must match it). Exits 1 on any error. Always tears down.
set -uo pipefail
cd "$(dirname "$0")/../.."

export HOOLAHA_WP_PORT="${HOOLAHA_WP_PORT:-8089}"
SLUG=hoolaha
dc() { docker compose -f tests/wp/docker-compose.yml "$@"; }
wp() { dc exec -T cli wp "$@" </dev/null; }
trap 'dc down -v --remove-orphans >/dev/null 2>&1' EXIT

dc down -v --remove-orphans >/dev/null 2>&1
dc up -d --quiet-pull --wait --wait-timeout 180 >/dev/null 2>&1 || { dc logs --tail 50; exit 1; }
for _ in $(seq 60); do dc exec -T cli test -f wp-config.php && break; sleep 1; done
wp core install --url="http://localhost:${HOOLAHA_WP_PORT}" --title='Plugin Check' --admin_user=admin --admin_password=admin-pass --admin_email=admin@example.test --skip-email >/dev/null || exit 1
echo "WordPress $(wp core version)"
dc exec -T -u root web sh -c 'P=/var/www/html/wp-content/plugins; mkdir "$P/'"$SLUG"'" && tar -C "$P/hoolaha-wordpress" --exclude-from="$P/hoolaha-wordpress/.distignore" -cf - . | tar -C "$P/'"$SLUG"'" -xf - && chown -R 33:33 "$P/'"$SLUG"'"' </dev/null || exit 1
wp plugin install plugin-check --activate >/dev/null || exit 1
out=$(wp plugin check "$SLUG" --format=csv --require=./wp-content/plugins/plugin-check/cli.php 2>&1 || true)
printf '%s\n' "$out"
if grep -q ',ERROR,' <<<"$out"; then echo 'plugin-check: FAILED'; exit 1; fi
echo 'plugin-check: no errors'
