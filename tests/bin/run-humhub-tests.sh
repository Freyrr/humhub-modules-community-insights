#!/bin/bash
# Runs the HumHub-bound tests (unit and functional) in Docker, with the
# official HumHub 1.19 image (which ships Codeception and the core test
# suite) and a database container for the humhub_test database: MariaDB 11
# by default, MySQL 8.4 with DB_ENGINE=mysql — HumHub supports both, and
# they differ (information_schema statistics, reserved words).
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-tests.sh [unit|functional] [--keep]
#   HUMHUB_IMAGE=humhub/humhub:1.19.0 bash tests/bin/run-humhub-tests.sh   # another version
#   SHARD=1/2 PREFIX=ci-a bash tests/bin/run-humhub-tests.sh               # half of it, next to the other half
#   DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit
#
# tests/bin/run-humhub-matrix.sh runs every supported version, both engines
# and the upgrade tests.
#
# --keep leaves the two containers running for faster later runs; they are
# reused when they exist.
set -euo pipefail

SUITE="${1:-}"
KEEP="${2:-}"
[ "$SUITE" = "--keep" ] && { KEEP="--keep"; SUITE=""; }
MODULE_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
ENGINE="${DB_ENGINE:-mariadb}"
# The names carry the id of the module: the sibling modules of the author
# run the same kind of containers, and must never take these.
DB="${PREFIX:-community-insights-test}-db-$ENGINE"
APP="${PREFIX:-community-insights-test}-humhub-$ENGINE"
IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19.6}"
if [ "$ENGINE" = "mysql" ]; then
    DB_IMAGE=mysql:8.4
    DB_ENV="-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=humhub_test"
    DB_CLI=mysql
else
    DB_IMAGE=mariadb:11
    DB_ENV="-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test"
    DB_CLI=mariadb
fi

# Containers left by another run are reused only when they run the version
# of HumHub asked for, serve this folder and their install is complete: a
# run stopped during the setup leaves a half installed database whose tests
# all fail on missing tables.
installed() {
    [ "$(docker inspect -f '{{.Config.Image}}' "$APP" 2>/dev/null)" = "$IMAGE" ] \
        && docker exec "$APP" sh -c 'test -f /opt/humhub/protected/modules/community-insights/tests/bin/run-humhub-tests.sh' > /dev/null 2>&1 \
        && [ "$(docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot humhub_test -N -e "SELECT
            (SELECT COUNT(*) FROM module_enabled WHERE module_id='community-insights') + 0 * (SELECT COUNT(*) FROM live)" 2>/dev/null)" = 1 ]
}
if docker inspect "$DB" > /dev/null 2>&1 && ! installed; then
    echo "Containers $DB/$APP are incomplete or run another HumHub: recreating them." >&2
    docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true
fi

if ! docker inspect "$DB" > /dev/null 2>&1; then
    # A setup that fails leaves nothing behind to be reused.
    trap 'docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true' ERR
    # shellcheck disable=SC2086
    docker run -d --name "$DB" $DB_ENV "$DB_IMAGE" \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
    # The test configuration of HumHub connects to 127.0.0.1: the app
    # container shares the network of the database container.
    MSYS_NO_PATHCONV=1 docker run -d --name "$APP" --network "container:$DB" \
        -e HUMHUB_PATH=/opt/humhub \
        -v "$MODULE_DIR:/opt/humhub/protected/modules/community-insights" \
        --entrypoint sleep "$IMAGE" infinity > /dev/null
    # The first start of the server is on a temporary one, without network.
    until docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 2; done
    # The image entrypoint, replaced here, would initialise /data.
    docker exec "$APP" sh -c '
        set -e
        mkdir -p /data/themes /data/assets /data/uploads /opt/humhub/assets/tests /opt/humhub/uploads/tests
        cd /opt/humhub
        php protected/humhub/tests/codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /dev/null
        php protected/humhub/tests/codeception/bin/yii installer/auto > /dev/null
        cd protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null'
    # The tables of HumHub have the collation of the server
    # (utf8mb4_unicode_ci). The database gets another default collation
    # before the module is enabled: its tables must still take the one of
    # the "user" table (MigrationTest checks it).
    docker exec "$DB" "$DB_CLI" -uroot -proot -e 'ALTER DATABASE humhub_test COLLATE utf8mb4_general_ci'
    # Runs the module migrations and marks it enabled for every suite.
    docker exec "$APP" sh -c 'cd /opt/humhub && php protected/humhub/tests/codeception/bin/yii module/enable community-insights > /dev/null'
    installed || { echo "The setup of the test containers is incomplete." >&2; false; }
    trap - ERR
fi

docker exec "$APP" sh -c "cd /opt/humhub/protected/modules/community-insights/tests \
    && php /opt/humhub/protected/vendor/bin/codecept build > /dev/null \
    && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' /opt/humhub/protected/vendor/bin/codecept run ${SHARD:+--shard $SHARD} $SUITE" || status=$?

if [ "$KEEP" != "--keep" ]; then
    docker rm -f "$APP" "$DB" > /dev/null
fi
exit "${status:-0}"
