#!/usr/bin/env bash
# filter_seo 1.0.0 против настоящего ExchangeApi канонического Format/SeoFilter на MySQL.
#
# Один прогон = своя internal docker-сеть + одноразовый MySQL 8 (tmpfs, без портов наружу) +
# контейнер PHP 7.4 с read-only хостом OkayCMS 4.5.2. Сборка повторяет tools/suite/run.sh
# seofilter-canon: модуль монтируется поверх копии хоста, Support (OkayDatabase, DbTestCase)
# и bootstrap берутся оттуда же; CoreSync и его тесты монтируются отдельно (/cs). Всё удаляется
# на выходе. Основной сьют tools/php74-suite этот тест не исполняет (нет БД): имя файла без Test.php.
#
# Тяжёлая команда: на общем dev-сервере запускать через
#   bash /Users/formatiai/b2bCRM/docs/stages/exec/heavy-run.sh planner-N bash tools/filter-seo-integration/run.sh
#
# Аргумент category-feature-settings-store запускает тест поколений CoreSync на той же одноразовой БД.
# landing-guard проверяет защиту посадочных на Okay 4.5.2 / SeoFilter 0.1.0.
# Для Okay 4.2.1 / SeoFilter 0.0.1 указать FILTER_SEO_OKAY_ROOT с хостом 4.2.1.
# В landing-guard можно задать каталог модуля через FILTER_SEO_SITE_MODULE.
# По умолчанию для 4.2.1 берётся SeoFilter хоста, для 4.5.2 — из seofilter-canon.
# Переменные: FILTER_SEO_OKAY_ROOT, FILTER_SEO_SEOFILTER_ROOT (seofilter-canon),
# FILTER_SEO_PHP74_IMAGE, FILTER_SEO_MYSQL_IMAGE.

set -euo pipefail

case "${1:-filter-seo}" in
  filter-seo) test_name=FilterSeoExchangeApiIntegration ;;
  category-feature-settings-store) test_name=CategoryFeatureSettingsStoreIntegration ;;
  category-feature-values) test_name=CategoryFeatureValuesIntegration ;;
  feature-value-translit) test_name=FeatureValueTranslitIntegration ;;
  feature-option-aliases) test_name=FeatureOptionAliasesIntegration ;;
  lookup-indexes) test_name=LookupIndexesIntegration ;;
  category-feature-meta-sitemap) test_name=CategoryFeatureMetaSitemapIntegration ;;
  main-image-repair) test_name=MainImageRepairIntegration ;;
  landing-guard) test_name=FilterSeoLandingGuardIntegration ;;
  *) echo 'usage: run.sh [filter-seo|category-feature-settings-store|category-feature-values|category-feature-meta-sitemap|feature-value-translit|feature-option-aliases|lookup-indexes|main-image-repair|landing-guard]' >&2; exit 2 ;;
esac

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo_root="$(cd "$script_dir/../.." && pwd)"
okay_root="${FILTER_SEO_OKAY_ROOT:-/Volumes/ex/repo/artaz/azs-evrokub.ru}"
seofilter_root="${FILTER_SEO_SEOFILTER_ROOT:-/Users/formatiai/Projects/seofilter-canon}"
seofilter_module="$seofilter_root/Okay/Modules/Format/SeoFilter"
php_image="${FILTER_SEO_PHP74_IMAGE:-inua-theme-wave-php74:latest}"
mysql_image="${FILTER_SEO_MYSQL_IMAGE:-mysql:8.0}"

fail() { echo "filter-seo-integration: $*" >&2; exit 2; }

[ -r "$okay_root/vendor/autoload.php" ] || fail "Okay host has no vendor/autoload.php: $okay_root"
host_config="$okay_root/Okay/Core/Config.php"
if [[ "$test_name" == FilterSeoLandingGuardIntegration ]] && grep -Fq "\$version = '4.2.1';" "$host_config"; then
  seofilter_module="$okay_root/Okay/Modules/Format/SeoFilter"
else
  grep -Fq "public string \$version = '4.5.2'" "$host_config" || fail "Okay host is not 4.5.2: $okay_root"
fi
for dir in Okay/Modules/Format/SeoFilter config Okay/log compiled cache backend/design/compiled; do
  [ -d "$okay_root/$dir" ] || fail "Okay host lacks mount point $dir"
done
if [[ "$test_name" == FilterSeoLandingGuardIntegration ]]; then
  seofilter_module="${FILTER_SEO_SITE_MODULE:-$seofilter_module}"
  [ -r "$seofilter_module/Init/Init.php" ] && [ -r "$seofilter_module/Init/module.json" ] \
    || fail "no SeoFilter module at $seofilter_module"
else
  [ -r "$seofilter_module/Exchange/ExchangeApi.php" ] || fail "no canonical SeoFilter ExchangeApi at $seofilter_module"
fi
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
  --volume "$seofilter_module:/workspace/Okay/Modules/Format/SeoFilter:ro" \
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
