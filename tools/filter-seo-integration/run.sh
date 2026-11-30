#!/usr/bin/env bash
# filter_seo 1.0.0 против настоящего ExchangeApi канонического Format/SeoFilter на MySQL.
#
# Один прогон = своя internal docker-сеть + одноразовый MySQL 8 (tmpfs, без портов наружу) +
# контейнер PHP 7.4 с read-only хостом OkayCMS 4.5.2. Сборка повторяет tools/suite/run.sh
# seofilter-canon: его модуль монтируется поверх копии хоста, его Support (OkayDatabase, DbTestCase)
# и bootstrap берутся оттуда же; CoreSync и его тесты монтируются отдельно (/cs). Всё удаляется
# на выходе. Основной сьют tools/php74-suite этот тест не исполняет (нет БД): имя файла без Test.php.
#
# Тяжёлая команда: на общем dev-сервере запускать через
#   bash /Users/formatiai/b2bCRM/docs/stages/exec/heavy-run.sh planner-N bash tools/filter-seo-integration/run.sh
#
# Аргумент category-feature-settings-store запускает тест поколений CoreSync на той же одноразовой БД.
# Переменные: FILTER_SEO_OKAY_ROOT (хост 4.5.2), FILTER_SEO_SEOFILTER_ROOT (seofilter-canon),
# FILTER_SEO_PHP74_IMAGE, FILTER_SEO_MYSQL_IMAGE.

set -euo pipefail

case "${1:-filter-seo}" in
  filter-seo) test_name=FilterSeoExchangeApiIntegration ;;
  category-feature-settings-store) test_name=CategoryFeatureSettingsStoreIntegration ;;
  main-image-repair) test_name=MainImageRepairIntegration ;;
  *) echo 'usage: run.sh [filter-seo|category-feature-settings-store|main-image-repair]' >&2; exit 2 ;;
esac

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo_root="$(cd "$script_dir/../.." && pwd)"
okay_root="${FILTER_SEO_OKAY_ROOT:-/Volumes/ex/repo/artaz/azs-evrokub.ru}"
seofilter_root="${FILTER_SEO_SEOFILTER_ROOT:-/Users/formatiai/Projects/seofilter-canon}"
php_image="${FILTER_SEO_PHP74_IMAGE:-inua-theme-wave-php74:latest}"
mysql_image="${FILTER_SEO_MYSQL_IMAGE:-mysql:8.0}"

fail() { echo "filter-seo-integration: $*" >&2; exit 2; }

[ -r "$okay_root/vendor/autoload.php" ] || fail "Okay host has no vendor/autoload.php: $okay_root"
grep -q "public string \$version = '4.5.2'" "$okay_root/Okay/Core/Config.php" \
  || fail "Okay host is not 4.5.2: $okay_root"
for dir in Okay/Modules/Format/SeoFilter config Okay/log compiled cache backend/design/compiled; do
  [ -d "$okay_root/$dir" ] || fail "Okay host lacks mount point $dir"
done
[ -r "$seofilter_root/Okay/Modules/Format/SeoFilter/Exchange/ExchangeApi.php" ] \
  || fail "no canonical SeoFilter ExchangeApi at $seofilter_root"
[ -r "$seofilter_root/tools/suite/bootstrap.php" ] || fail "no SeoFilter suite bootstrap at $seofilter_root"
docker image inspect "$php_image" >/dev/null 2>&1 || fail "missing image $php_image"
docker image inspect "$mysql_image" >/dev/null 2>&1 || fail "missing image $mysql_image"

run_id="coresync-fseo-$$-$(date +%s)"
network="$run_id-net"
db="$run_id-db"

cleanup() {
  docker rm -f "$db" >/dev/null 2>&1 || true
  docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

docker network create --internal "$network" >/dev/null
# Сеть, имя базы и пользователь те же, что ждёт okay-config сьюта SeoFilter (OkayDatabase отказывает иначе).
docker run -d --name "$db" --network "$network" --network-alias seofilter-db \
  --tmpfs /var/lib/mysql:rw,size=768m \
  --env MYSQL_RANDOM_ROOT_PASSWORD=yes \
  --env MYSQL_DATABASE=seofilter_suite \
  --env MYSQL_USER=seofilter \
  --env MYSQL_PASSWORD=seofilter-suite \
  "$mysql_image" --default-authentication-plugin=mysql_native_password \
  --skip-log-bin --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

ready=0
for _ in $(seq 1 90); do
  if docker exec "$db" mysql -h127.0.0.1 -useofilter -pseofilter-suite -e 'SELECT 1' seofilter_suite \
      >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 2
done
[ "$ready" -eq 1 ] || { docker logs --tail 30 "$db" >&2 || true; fail "MySQL did not become ready"; }

test_file=/cs/tests/Modules/Format/CoreSync/Integration/$test_name.php
set +e
docker run --rm --network "$network" \
  --env PHPRC=/suite/tools/suite/php.ini \
  --volume "$okay_root:/workspace:ro" \
  --volume "$seofilter_root/Okay/Modules/Format/SeoFilter:/workspace/Okay/Modules/Format/SeoFilter:ro" \
  --volume "$seofilter_root/tools/suite/okay-config:/workspace/config:ro" \
  --tmpfs /workspace/Okay/log:rw \
  --tmpfs /workspace/compiled:rw \
  --tmpfs /workspace/cache:rw \
  --tmpfs /workspace/backend/design/compiled:rw \
  --volume "$seofilter_root/tests:/suite/tests:ro" \
  --volume "$seofilter_root/tools:/suite/tools:ro" \
  --volume "$repo_root/Okay/Modules/Format/CoreSync:/cs/module:ro" \
  --volume "$repo_root/tests:/cs/tests:ro" \
  --volume "$repo_root/tools:/cs/tools:ro" \
  --workdir /workspace \
  "$php_image" \
  php /suite/tools/suite/phpunit.php --no-configuration --do-not-cache-result --colors=never \
    --bootstrap /cs/tools/filter-seo-integration/bootstrap.php "$test_file"
status=$?
set -e
echo "FILTER-SEO-INTEGRATION exit=$status"
exit "$status"
