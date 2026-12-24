#!/bin/bash
# The whole suite, and the update from the last published version, on several
# versions of HumHub: the first one supported, the current one and, to know
# before it is released, the next one.
#
# Usage, from the module root:
#   bash tests/bin/run-compatibility-tests.sh                      # 1.19.0 stable stable-nightly
#   bash tests/bin/run-compatibility-tests.sh 1.19.7               # only these tags of humhub/humhub
#
# Versions run one after the other. The first check to read when something
# fails is HumHubContractTest: it names the table, the column or the class
# that changed. MODULES_DIR: see run-upgrade-tests.sh.
set -uo pipefail

cd "$(dirname "$0")/../.."
[ $# -gt 0 ] || set -- 1.19.0 stable stable-nightly
LAST="$(git tag --list 'v[0-9]*' --sort=-version:refname | head -1)"

failed=()
for tag in "$@"; do
    image="humhub/humhub:$tag"
    echo "=== $image"
    # Tags like "stable" move: the one of today.
    docker pull -q "$image" > /dev/null || { failed+=("$tag: image not found"); continue; }
    HUMHUB_IMAGE="$image" PREFIX="community-insights-compat" bash tests/bin/run-humhub-tests.sh || failed+=("$tag: test suite")
    if [ -n "$LAST" ]; then
        HUMHUB_IMAGE="$image" PREFIX="community-insights-compat-upgrade" bash tests/bin/run-upgrade-tests.sh "$LAST" || failed+=("$tag: update from $LAST")
    fi
done

echo
if [ ${#failed[@]} -gt 0 ]; then printf 'FAILED  %s\n' "${failed[@]}"; exit 1; fi
echo "Everything works on: $*"
