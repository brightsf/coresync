#!/usr/bin/env bash
# Reproducible page-level check of the CoreSync module on a real Okay 4.2.1 storefront and admin.
#
# Starts a throwaway MySQL and a throwaway Okay 4.2.1 web container (the host sources mounted
# read-only, writable cache dirs on tmpfs) on a private --internal docker network: no published
# ports, no copy of any real database. The schema comes from the CREATE TABLE statements of the
# host's own dump (DDL only, no INSERT lines); the data is a handful of synthetic rows
# (okay421-pages/seed*.sql). The module is installed by the host's own Installer, then the pages
# are fetched and their CONTENT is asserted (a product card is present, no "Service not found").
#
#   CORESYNC_OKAY_ROOT        Okay 4.2.1 project, default /Volumes/ex/repo/artaz/artaz.ru (never written)
#   CORESYNC_OKAY_SCHEMA_DUMP gz mysqldump whose CREATE TABLE blocks give the Okay schema
#                             (default $CORESYNC_OKAY_ROOT/docker/sql/artaz-dev-20260913.sql.gz)
#   CORESYNC_MODULE_DIR       module checkout to mount (default: this repository)
#   CORESYNC_PHP_IMAGE        default artazru-web:latest (PHP 7.4 + Apache)
#   CORESYNC_MYSQL_IMAGE      default mysql:5.7
#
# Prints one "CORESYNC-PAGES check=<name> result=PASS|FAIL" line per check and
# "CORESYNC-PAGES summary failed=<n>"; exit 1 when anything failed, 2 when the stand cannot start.
set -uo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo_root="$(cd "$script_dir/../.." && pwd)"
okay_root="${CORESYNC_OKAY_ROOT:-/Volumes/ex/repo/artaz/artaz.ru}"
dump="${CORESYNC_OKAY_SCHEMA_DUMP:-$okay_root/docker/sql/artaz-dev-20260913.sql.gz}"
module_dir="${CORESYNC_MODULE_DIR:-$repo_root}"
php_image="${CORESYNC_PHP_IMAGE:-artazru-web:latest}"
mysql_image="${CORESYNC_MYSQL_IMAGE:-mysql:5.7}"
pages="$script_dir/okay421-pages"

die() { echo "okay421-pages: $*" >&2; exit 2; }

grep -q "public \$version = '4.2.1';" "$okay_root/Okay/Core/Config.php" 2>/dev/null \
  || die "$okay_root is not an Okay 4.2.1 project"
[ -r "$dump" ] || die "schema dump is unreadable: $dump"
[ -d "$module_dir/Okay/Modules/Format/CoreSync" ] || die "module is missing in $module_dir"

name="coresync-pages-$$-$RANDOM"
work="$(mktemp -d)"
password="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20)"
admin_password="Pw-$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 12)"
cleanup() {
  docker stop "$name-web" "$name-db" >/dev/null 2>&1
  for _ in 1 2 3 4 5 6 7 8 9 10; do docker inspect "$name-web" "$name-db" >/dev/null 2>&1 || break; sleep 1; done
  docker network rm "$name" >/dev/null 2>&1
  rm -rf "$work"
}
trap cleanup EXIT

docker network create --internal "$name" >/dev/null || die "cannot create the docker network"
docker run -d --rm --name "$name-db" --network "$name" --tmpfs /var/lib/mysql \
  -e MYSQL_ROOT_PASSWORD="$password" -e MYSQL_DATABASE=okay "$mysql_image" \
  --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci \
  --innodb-flush-log-at-trx-commit=2 --skip-log-bin >/dev/null || die "cannot start mysql"

mysql_exec() { docker exec -i "$name-db" mysql -uroot -p"$password" okay 2>&1 | grep -v 'Using a password'; }

# The image starts a temporary server first: wait until the final one answers a real query.
ready=0
for _ in $(seq 1 60); do
  if docker exec "$name-db" mysql -uroot -p"$password" okay -e 'select 1' >/dev/null 2>&1; then ready=1; break; fi
  sleep 2
done
[ "$ready" = 1 ] || die "mysql did not become ready"

# DDL only: CREATE TABLE blocks of the dump, no INSERT, no AUTO_INCREMENT counters.
zcat "$dump" | awk '/^CREATE TABLE /{p=1} p{print} /^\) ENGINE/{ if(p){print ""; p=0} }' \
  | sed -E 's/ AUTO_INCREMENT=[0-9]+//' > "$work/schema.sql"
[ -s "$work/schema.sql" ] || die "no CREATE TABLE statements in $dump"
mysql_exec < "$work/schema.sql" | grep -i error && die "schema load failed"
mysql_exec < "$pages/seed.sql" | grep -i error && die "seed failed"

cat > "$work/config.local.php" <<CFG
;<? exit(); ?>

[database]
db_server = $name-db
db_user = root
db_password = $password
db_name = okay
debug_mode = true
CFG

docker run -d --rm --name "$name-web" --network "$name" \
  -v "$okay_root:/var/www/html:ro" \
  -v "$work/config.local.php:/var/www/html/config/config.local.php:ro" \
  -v "$module_dir/Okay/Modules/Format/CoreSync:/var/www/html/Okay/Modules/Format/CoreSync:ro" \
  --tmpfs /var/www/html/compiled:uid=1000,gid=1000,mode=770 \
  --tmpfs /var/www/html/cache:uid=1000,gid=1000,mode=775 \
  --tmpfs /var/www/html/backend/design/compiled:uid=1000,gid=1000,mode=770 \
  --tmpfs /var/www/html/Okay/log:uid=1000,gid=1000,mode=775 \
  "$php_image" >/dev/null || die "cannot start the web container"
sleep 4

in_web() { docker exec -u 1000 "$name-web" "$@"; }
for f in install-module.php add-manager.php; do
  docker exec -i "$name-web" sh -c "cat > /tmp/$f" < "$pages/$f"
done
# The host's patched ProductAdmin needs UniImport (it needs OkayCMS/Feeds); both modules are installed first.
in_web php /tmp/install-module.php OkayCMS/Feeds Format/UniImport Format/CoreSync >"$work/install.log" 2>&1 \
  || { cat "$work/install.log" >&2; die "module install failed"; }
in_web php /tmp/add-manager.php "$admin_password" >"$work/manager.log" 2>&1 || { cat "$work/manager.log" >&2; die "manager failed"; }
mysql_exec < "$pages/seed-after-install.sql" | grep -i error && die "post-install seed failed"

failed=0
report() { # name ok detail
  if [ "$2" = 1 ]; then echo "CORESYNC-PAGES check=$1 result=PASS"
  else echo "CORESYNC-PAGES check=$1 result=FAIL $3"; failed=$((failed + 1)); fi
}

# Fetch a page inside the web container (no ports published); body to $work/page.html.
fetch_front() { # path
  docker exec "$name-web" sh -c "curl -sL -o /tmp/page.html -w '%{http_code}' -H 'Host: localhost' 'http://localhost$1'" > "$work/code" 2>/dev/null
  docker exec "$name-web" cat /tmp/page.html > "$work/page.html"
}
fetch_admin() { # query
  docker exec "$name-web" sh -c "cd /tmp; rm -f j; A='-s -c j -b j -A pagecheck/1 -H Host:localhost'
    curl \$A -o /dev/null 'http://localhost/backend/index.php?controller=AuthAdmin'
    curl \$A -o /dev/null -d 'login=pagecheck&password=$admin_password' 'http://localhost/backend/index.php?controller=AuthAdmin'
    curl \$A -o /tmp/page.html -w '%{http_code}' 'http://localhost/backend/index.php?$1'" > "$work/code" 2>/dev/null
  docker exec "$name-web" cat /tmp/page.html > "$work/page.html"
}
has() { grep -qF -- "$1" "$work/page.html"; }
count() { grep -cF -- "$1" "$work/page.html"; }
healthy() { [ "$(cat "$work/code")" = 200 ] && ! has 'Service not found' && ! has 'Fatal error'; }

for spec in "home:/" "category:/catalog/synthetic-category" "all-products:/all-products" \
            "search:/all-products?keyword=Synthetic" "product:/products/synthetic-product-one"; do
  fetch_front "${spec#*:}"
  if healthy && has 'Synthetic Product One'; then report "front-${spec%%:*}" 1
  else report "front-${spec%%:*}" 0 "http=$(cat "$work/code") service_not_found=$(count 'Service not found') card=$(count 'Synthetic Product One')"; fi
done

fetch_admin 'controller=CategoryAdmin&id=5'
if healthy && has 'Synthetic category' && [ "$(count 'okay_list products_list fn_sort_list')" = 0 ]; then report admin-category-managed 1
else report admin-category-managed 0 "http=$(cat "$work/code") service_not_found=$(count 'Service not found') legacy_table=$(count 'okay_list products_list fn_sort_list')"; fi

fetch_admin 'controller=CategoryAdmin&id=6'
if healthy && has 'Unmanaged category' && [ "$(count 'okay_list products_list fn_sort_list')" -ge 1 ]; then report admin-category-unmanaged 1
else report admin-category-unmanaged 0 "http=$(cat "$work/code") service_not_found=$(count 'Service not found') legacy_table=$(count 'okay_list products_list fn_sort_list')"; fi

fetch_admin 'controller=ProductAdmin&id=1'
ok=1
healthy || ok=0
for text in 'Остатки по поставщикам и складам' 'Supplier Alpha' 'Warehouse One' 'SYN-SUP-1' '12.50 USD' \
            'https://supplier.example.invalid/item/1' '01.12.2026 10:30' 'Supplier Beta' 'Warehouse Two' '02.12.2026 11:45'; do
  has "$text" || ok=0
done
# variants 1 and 3 carry inventory (nine-key and six-key rows), variant 2 has none
[ "$(count 'class="coresync-inventory"')" = 2 ] || ok=0
report admin-product-inventory "$ok" "http=$(cat "$work/code") service_not_found=$(count 'Service not found') blocks=$(count 'class="coresync-inventory"') alpha=$(count 'Supplier Alpha') beta=$(count 'Supplier Beta')"

echo "CORESYNC-PAGES summary failed=$failed module=$module_dir"
[ "$failed" = 0 ]
