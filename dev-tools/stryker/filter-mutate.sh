#!/usr/bin/env bash
# The Stryker command run.sh hands to stryker.sh (STRYKER_BIN). stryker.sh stays a copy of
# Test-Guard's script, so the files the Jest coverage leaves out or holds to a lower floor are
# taken out here, from the --mutate list it builds, before StrykerJS starts:
#   public/js/api/   the coverage floor of api/ is 15%, not 80% (coverageThreshold in jest.config.js)
#   index.js         left out of the coverage (collectCoverageFrom); nearly all are re-exports
# Arguments are those of `stryker run`; only the value of --mutate changes.
set -euo pipefail

stryker="$(dirname "${BASH_SOURCE[0]}")/../../node_modules/.bin/stryker"

# A mutation range is path:start-end; stryker.sh puts each glob character of the path in a
# class of its own, which neither pattern below contains.
excluded() {
    local path="${1%:*}"
    path="${path#./}"
    [[ "$path" == public/js/api/* || "$path" == index.js || "$path" == */index.js ]]
}

args=()
while (($# > 0)); do
    if [[ "$1" == --mutate ]]; then
        kept=""
        IFS=',' read -r -a ranges <<< "$2"
        for range in "${ranges[@]}"; do
            excluded "$range" || kept="${kept:+$kept,}$range"
        done
        # With no --mutate value StrykerJS would mutate the whole frontend: stop instead.
        if [[ -z "$kept" ]]; then
            echo "Only public/js/api/ or index.js lines changed, which mutation testing leaves out: nothing to mutate."
            exit 0
        fi
        args+=(--mutate "$kept")
        shift 2
        continue
    fi
    args+=("$1")
    shift
done

exec "$stryker" "${args[@]}"
