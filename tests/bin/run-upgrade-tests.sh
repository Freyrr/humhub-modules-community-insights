#!/bin/bash
# Updates the module from every published version to the one in this folder,
# in Docker: the old version records 45 days by itself, then its files are
# replaced, the migrations run, and tests/bin/upgrade.php checks that nothing
# was lost and everything works.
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
#   PREFIX        prefix of the container names (default ci-upgrade)
set -euo pipefail

cd "$(dirname "$0")/../.."
TO="${HUMHUB_IMAGE:-humhub/humhub:1.19.6}"
FROM="${HUMHUB_FROM:-$TO}"
PREFIX="${PREFIX:-ci-upgrade}"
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
    docker exec "$DB" sh -c 'mariadb -uroot -proot -e "DROP DATABASE humhub_test; CREATE DATABASE humhub_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" && mariadb -uroot -proot humhub_test < /tmp/base.sql'
    clear_cache "$OLD"; clear_cache "$NEW"
}

docker run -d --name "$DB" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test mariadb:11 \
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
until docker exec "$DB" mariadb -h127.0.0.1 -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 1; done

quiet yii "$OLD" migrate/up --includeModuleMigrations=1 --interactive=0
quiet yii "$OLD" installer/auto
for module in mail reportcontent; do
    if [ -n "${MODULES_DIR:-}" ] && [ -d "$MODULES_DIR/$module" ]; then quiet yii "$OLD" module/enable "$module"; fi
done
docker exec "$DB" sh -c 'mariadb-dump -uroot -proot humhub_test > /tmp/base.sql'

# The tables of a new installation of the current version.
install_files "$NEW" current
[ "$FROM" = "$TO" ] || quiet yii "$NEW" migrate/up --includeModuleMigrations=1 --interactive=0
quiet yii "$NEW" module/enable community-insights
quiet upgrade "$NEW" /tmp/upgrade/bin/upgrade.php schema /tmp/upgrade/schema.json

status=0
for version in "${VERSIONS[@]}"; do
    echo "$version -> current ($FROM -> $TO)"
    restore
    install_files "$OLD" "$version"
    if quiet yii "$OLD" module/enable community-insights \
        && upgrade "$OLD" /tmp/upgrade/bin/upgrade.php record /tmp/upgrade/recorded.json \
        && docker exec "$OLD" cat /tmp/upgrade/recorded.json | docker exec -i "$NEW" sh -c 'cat > /tmp/upgrade/recorded.json' \
        && quiet yii "$NEW" migrate/up --includeModuleMigrations=1 --interactive=0 \
        && upgrade "$NEW" /tmp/upgrade/bin/upgrade.php check /tmp/upgrade/recorded.json /tmp/upgrade/schema.json; then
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
exit $status
