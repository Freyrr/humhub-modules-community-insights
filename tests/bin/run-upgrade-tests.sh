#!/bin/bash
# Updates the module from every published version to the one in this folder,
# in Docker: the old version records 45 days by itself, then its files are
# replaced, the migrations run, and tests/bin/upgrade.php checks that nothing
# was lost and everything works. Then the update itself logged no error and
# no warning, and the unit and functional suites of the current code pass on
# the database updated from the last version of the list.
#
# Usage, from the module root:
#   bash tests/bin/run-upgrade-tests.sh                 # from every tag vX.Y.Z
#   bash tests/bin/run-upgrade-tests.sh v1.0.2 v1.0.3   # only from these
#
# Environment:
#   HUMHUB_IMAGE  HumHub after the update (default humhub/humhub:1.19.6)
#   HUMHUB_FROM   HumHub before it (default the same): with another one,
#                 HumHub is updated too, with the module enabled
#   MODULES_DIR   folder with the modules "mail" and "reportcontent", to test
#                 the interactions too (they are copied, not changed)
#   DB_ENGINE     mariadb (default) or mysql: MariaDB 11 or MySQL 8.4
#   PREFIX        prefix of the container names (default
#                 community-insights-upgrade-ENGINE: apart from the runs of
#                 run-humhub-tests.sh and of the sibling modules)
#   SUITES=0      without the suites on the updated database
set -euo pipefail

cd "$(dirname "$0")/../.."
TO="${HUMHUB_IMAGE:-humhub/humhub:1.19.6}"
FROM="${HUMHUB_FROM:-$TO}"
ENGINE="${DB_ENGINE:-mariadb}"
PREFIX="${PREFIX:-community-insights-upgrade-$ENGINE}"
if [ "$ENGINE" = "mysql" ]; then
    DB_IMAGE=mysql:8.4 DB_CLI=mysql DB_DUMP=mysqldump
    DB_ENV="-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=humhub_test"
else
    DB_IMAGE=mariadb:11 DB_CLI=mariadb DB_DUMP=mariadb-dump
    DB_ENV="-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test"
fi
DB="$PREFIX-db" OLD="$PREFIX-old" NEW="$PREFIX-new"
MODULE=/opt/humhub/protected/modules/community-insights
# Git Bash on Windows: keep container paths as they are.
export MSYS_NO_PATHCONV=1

if [ $# -gt 0 ]; then VERSIONS=("$@"); else mapfile -t VERSIONS < <(git tag --list 'v[0-9]*' --sort=version:refname); fi
[ ${#VERSIONS[@]} -gt 0 ] || { echo "No version to update from: fetch the tags (git fetch --tags)." >&2; exit 1; }

cleanup() { docker rm -f "$NEW" "$OLD" "$DB" > /dev/null 2>&1 || true; }
trap cleanup EXIT
cleanup

yii() { local app="$1"; shift; docker exec "$app" php -d 'error_reporting=E_ALL & ~E_DEPRECATED' /opt/humhub/protected/humhub/tests/codeception/bin/yii "$@"; }
# Quiet unless it fails.
quiet() { local out; out="$("$@" 2>&1)" || { echo "$out" | tail -30 >&2; echo "Failed: $*" >&2; return 1; }; }
upgrade() { local app="$1"; shift; docker exec "$app" php -d 'error_reporting=E_ALL & ~E_DEPRECATED' "$@"; }
install_files() { # container, git version or "current"
    docker exec "$1" sh -c "rm -rf $MODULE && mkdir -p $MODULE"
    if [ "$2" = current ]; then
        git ls-files -co --exclude-standard | grep -v '^resources/screenshots' | while read -r f; do [ -e "$f" ] && echo "$f"; done | tar cf - -T -
    else
        git archive "$2"
    fi | docker exec -i "$1" tar xf - -C "$MODULE"
}
clear_cache() { docker exec "$1" sh -c 'rm -rf /opt/humhub/protected/runtime/tests/cache'; }
restore() {
    docker exec "$DB" sh -c "$DB_CLI -uroot -proot -e 'DROP DATABASE humhub_test; CREATE DATABASE humhub_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' && $DB_CLI -uroot -proot humhub_test < /tmp/base.sql"
    clear_cache "$OLD"; clear_cache "$NEW"
}

# shellcheck disable=SC2086
docker run -d --name "$DB" $DB_ENV "$DB_IMAGE" \
    --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
docker run -d --name "$OLD" --network "container:$DB" -e HUMHUB_PATH=/opt/humhub --entrypoint sleep "$FROM" infinity > /dev/null
docker run -d --name "$NEW" --network "container:$DB" -e HUMHUB_PATH=/opt/humhub --entrypoint sleep "$TO" infinity > /dev/null
for app in "$OLD" "$NEW"; do
    # The image entrypoint, replaced here, would initialise /data.
    docker exec "$app" mkdir -p /data/themes /data/assets /data/uploads /opt/humhub/assets/tests /opt/humhub/uploads/tests /tmp/upgrade/bin /tmp/upgrade/codeception/_support
    docker exec -i "$app" sh -c 'cat > /tmp/upgrade/bin/upgrade.php' < tests/bin/upgrade.php
    docker exec -i "$app" sh -c 'cat > /tmp/upgrade/codeception/_support/LogRecorder.php' < tests/codeception/_support/LogRecorder.php
    for module in mail reportcontent; do
        if [ -n "${MODULES_DIR:-}" ] && [ -d "$MODULES_DIR/$module" ]; then
            tar cf - -C "$MODULES_DIR" "$module" | docker exec -i "$app" tar xf - -C /opt/humhub/protected/modules
        fi
    done
done
# The first start of the server is on a temporary one, without network.
until docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 1; done

quiet yii "$OLD" migrate/up --includeModuleMigrations=1 --interactive=0
quiet yii "$OLD" installer/auto
for module in mail reportcontent; do
    if [ -n "${MODULES_DIR:-}" ] && [ -d "$MODULES_DIR/$module" ]; then quiet yii "$OLD" module/enable "$module"; fi
done
docker exec "$DB" sh -c "$DB_DUMP -uroot -proot humhub_test > /tmp/base.sql"

# The tables of a new installation of the current version.
install_files "$NEW" current
[ "$FROM" = "$TO" ] || quiet yii "$NEW" migrate/up --includeModuleMigrations=1 --interactive=0
quiet yii "$NEW" module/enable community-insights
quiet upgrade "$NEW" /tmp/upgrade/bin/upgrade.php schema /tmp/upgrade/schema.json

sql() { docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot humhub_test -N -e "$1"; }

status=0
for version in "${VERSIONS[@]}"; do
    echo "$version -> current ($FROM -> $TO, $ENGINE)"
    restore
    install_files "$OLD" "$version"
    if quiet yii "$OLD" module/enable community-insights \
        && upgrade "$OLD" /tmp/upgrade/bin/upgrade.php record /tmp/upgrade/recorded.json \
        && docker exec "$OLD" cat /tmp/upgrade/recorded.json | docker exec -i "$NEW" sh -c 'cat > /tmp/upgrade/recorded.json' \
        && log_before="$(sql 'SELECT IFNULL(MAX(id), 0) FROM log')" \
        && quiet yii "$NEW" migrate/up --includeModuleMigrations=1 --interactive=0 \
        && upgrade "$NEW" /tmp/upgrade/bin/upgrade.php check /tmp/upgrade/recorded.json /tmp/upgrade/schema.json; then
        # The update of HumHub and of the module, as written in the log of
        # HumHub (the DbTarget of the core keeps errors and warnings). The
        # core writes the start and the end of a rebuild of the search index
        # as warnings ("search-indexing"): no failure, left out.
        logged="$(sql "SELECT CONCAT(category, ': ', LEFT(message, 300)) FROM log WHERE id > $log_before AND level <= 2
            AND category <> 'search-indexing'")"
        if [ -z "$logged" ]; then
            echo "  ok    no error or warning logged by the update"
        else
            echo "  FAIL  logged by the update:"; echo "$logged" | sed 's/^/          /'; status=1
        fi
        # Once more: nothing is left to do.
        if yii "$NEW" migrate/up --includeModuleMigrations=1 --interactive=0 | grep -q 'No new migrations'; then
            echo "  ok    nothing left to migrate"
        else
            echo "  FAIL  the migrations run again"; status=1
        fi
    else
        echo "  FAIL  update from $version"; status=1
    fi
done

# The suites of the current code, on the database updated from the last
# version of the list: the fixtures of the core load on top of it, the
# tables of the module are the updated ones.
if [ "${SUITES:-1}" != 0 ] && [ "$status" = 0 ]; then
    # The suites test the module alone: without "mail" and "reportcontent",
    # as in run-humhub-tests.sh (only the copies in the container go).
    for module in mail reportcontent; do
        if [ -n "${MODULES_DIR:-}" ] && [ -d "$MODULES_DIR/$module" ]; then
            quiet yii "$NEW" module/disable "$module" --interactive=0
            docker exec "$NEW" rm -rf "/opt/humhub/protected/modules/$module"
        fi
    done
    clear_cache "$NEW"
    docker exec "$NEW" sh -c 'cd /opt/humhub/protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null 2>&1'
    docker exec "$NEW" sh -c "mkdir -p $MODULE/tests/codeception/_output && chmod -R a+rwX $MODULE/tests"
    for suite in unit functional; do
        if out="$(docker exec "$NEW" sh -c "cd $MODULE/tests && php /opt/humhub/protected/vendor/bin/codecept build > /dev/null \
            && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' /opt/humhub/protected/vendor/bin/codecept run $suite --no-colors" 2>&1)"; then
            echo "  ok    $suite suite on the updated database ($(echo "$out" | grep -aE '^(OK \(|Tests:)' | tail -1))"
        else
            echo "$out" | grep -aE '^(Tests:|FAILURES|There w|[0-9]+\) )' | sed 's/^/          /'
            echo "  FAIL  $suite suite on the updated database"; status=1
        fi
    done
fi
exit $status
