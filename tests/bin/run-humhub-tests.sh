#!/bin/bash
# Runs the HumHub-bound tests (unit and functional) in Docker, with the
# official HumHub 1.19 image (which ships Codeception and the core test
# suite) and a MariaDB container for the humhub_test database.
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-tests.sh [unit|functional] [--keep]
#   HUMHUB_IMAGE=humhub/humhub:1.19.0 bash tests/bin/run-humhub-tests.sh   # another version
#   SHARD=1/2 PREFIX=ci-a bash tests/bin/run-humhub-tests.sh               # half of it, next to the other half
#
# --keep leaves the two containers running for faster later runs; they are
# reused when they exist.
set -euo pipefail

SUITE="${1:-}"
KEEP="${2:-}"
[ "$SUITE" = "--keep" ] && { KEEP="--keep"; SUITE=""; }
MODULE_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
DB="${PREFIX:-ci-test}-db"
APP="${PREFIX:-ci-test}-humhub"
IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19.6}"

if ! docker inspect "$DB" > /dev/null 2>&1; then
    docker run -d --name "$DB" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test mariadb:11 \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
    # The test configuration of HumHub connects to 127.0.0.1: the app
    # container shares the network of the database container.
    MSYS_NO_PATHCONV=1 docker run -d --name "$APP" --network "container:$DB" \
        -e HUMHUB_PATH=/opt/humhub \
        -v "$MODULE_DIR:/opt/humhub/protected/modules/community-insights" \
        --entrypoint sleep "$IMAGE" infinity > /dev/null
    # The first start of the server is on a temporary one, without network.
    until docker exec "$DB" mariadb -h127.0.0.1 -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 2; done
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
    docker exec "$DB" mariadb -uroot -proot -e 'ALTER DATABASE humhub_test COLLATE utf8mb4_general_ci'
    # Runs the module migrations and marks it enabled for every suite.
    docker exec "$APP" sh -c 'cd /opt/humhub && php protected/humhub/tests/codeception/bin/yii module/enable community-insights > /dev/null'
fi

docker exec "$APP" sh -c "cd /opt/humhub/protected/modules/community-insights/tests \
    && php /opt/humhub/protected/vendor/bin/codecept build > /dev/null \
    && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' /opt/humhub/protected/vendor/bin/codecept run ${SHARD:+--shard $SHARD} $SUITE" || status=$?

if [ "$KEEP" != "--keep" ]; then
    docker rm -f "$APP" "$DB" > /dev/null
fi
exit "${status:-0}"
