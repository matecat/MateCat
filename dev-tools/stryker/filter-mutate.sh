#!/usr/bin/env bash
# The Stryker command run.sh hands to stryker.sh (STRYKER_BIN). stryker.sh stays a copy of
# Test-Guard's script, so the files the Jest coverage leaves out or holds to a lower floor are
# taken out here, from the --mutate list it builds, before StrykerJS starts:
#   public/js/api/   the coverage floor of api/ is 15%, not 80% (coverageThreshold in jest.config.js)
#   index.js         left out of the coverage (collectCoverageFrom); nearly all are re-exports
#   e2e/             Playwright tests and their harness, which Jest never runs: every mutant there
#                    would count as not covered
# STRYKER_SHARD=i/N (CI only) then keeps the ranges whose path and text hash to shard i, so N jobs
# share one change. Ranges, not files: one large file must not land in one shard. The text, not the
# position: a range a new push leaves alone stays in its shard, whose incremental report then still
# applies to it. A new file is one range, so ranges are first cut into pieces of 40 lines: StrykerJS
# mutates only what lies inside a range, so the few mutants that cross a cut (about 2.5% on a large
# change, nearly all BlockStatement) are not tested in CI. Runs without STRYKER_SHARD are not cut.
# Arguments are those of `stryker run`; only the value of --mutate changes.
set -euo pipefail

stryker="$(dirname "${BASH_SOURCE[0]}")/../../node_modules/.bin/stryker"

# The incremental report this run reads: incrementalFile of stryker.config.mjs, unless the
# arguments of `stryker run` set another one.
incremental_file="$(dirname "${BASH_SOURCE[0]}")/../../tmp/stryker/incremental.json"
previous=""
for arg in "$@"; do
    case "$arg" in
        --incrementalFile=*) incremental_file="${arg#*=}" ;;
        *) if [[ "$previous" == --incrementalFile ]]; then incremental_file="$arg"; fi ;;
    esac
    previous="$arg"
done

shard_index=1
shard_count=1
if [[ -n "${STRYKER_SHARD:-}" ]]; then
    if [[ ! "$STRYKER_SHARD" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ ]] \
        || ((BASH_REMATCH[1] > BASH_REMATCH[2])); then
        echo "filter-mutate.sh: STRYKER_SHARD must be i/N with 1 <= i <= N: $STRYKER_SHARD" >&2
        exit 1
    fi
    shard_index="${BASH_REMATCH[1]}"
    shard_count="${BASH_REMATCH[2]}"
fi

# A mutation range is path:start-end; stryker.sh puts each glob character of the path in a
# class of its own, which neither pattern below contains.
excluded() {
    local path="${1%:*}"
    path="${path#./}"
    [[ "$path" == public/js/api/* || "$path" == index.js || "$path" == */index.js || "$path" == */e2e/* ]]
}

# The shard, from 1, of a range path:start-end. stryker.sh wrote each glob character of the path
# as a class of its own ([*]) and a leading "!" as "./!": undo that to read the file.
shard_of() {
    local path="${1%:*}" lines="${1##*:}" file="" i=0
    while ((i < ${#path})); do
        if [[ "${path:i:1}" == '[' && "${path:i+2:1}" == ']' ]]; then
            file+="${path:i+1:1}"
            i=$((i + 3))
        else
            file+="${path:i:1}"
            i=$((i + 1))
        fi
    done
    local text hash
    text="$(sed -n "${lines%-*},${lines#*-}p" "$file" 2> /dev/null || true)"
    hash="$(printf '%s\n%s' "$file" "$text" | cksum)"
    echo $((${hash%% *} % shard_count + 1))
}

# Pieces of at most this many lines, when sharding.
piece_lines=40

# Prints path:start-end as pieces of at most piece_lines lines, one per line.
pieces_of() {
    local path="${1%:*}" lines="${1##*:}"
    local start="${lines%-*}" end="${lines#*-}"
    while ((end - start + 1 > piece_lines)); do
        echo "$path:$start-$((start + piece_lines - 1))"
        start=$((start + piece_lines))
    done
    echo "$path:$start-$end"
}

args=()
while (($# > 0)); do
    if [[ "$1" == --mutate ]]; then
        kept=""
        position=0
        IFS=',' read -r -a ranges <<< "$2"
        for range in "${ranges[@]}"; do
            excluded "$range" && continue
            if ((shard_count == 1)); then
                position=$((position + 1))
                kept="${kept:+$kept,}$range"
                continue
            fi
            while IFS= read -r piece; do
                position=$((position + 1))
                if (($(shard_of "$piece") == shard_index)); then
                    kept="${kept:+$kept,}$piece"
                fi
            done < <(pieces_of "$range")
        done
        # With no --mutate value StrykerJS would mutate the whole frontend: stop instead.
        if [[ -z "$kept" ]]; then
            if ((position == 0)); then
                echo "Only public/js/api/, index.js or e2e/ lines changed, which mutation testing leaves out: nothing to mutate."
            else
                echo "Shard $shard_index/$shard_count got none of the $position pieces of the changed lines: nothing to mutate."
            fi
            exit 0
        fi
        # StrykerJS would report the out-of-scope mutants of the incremental report as tested.
        node "$(dirname "${BASH_SOURCE[0]}")/prune-incremental.mjs" "$incremental_file" "$kept"
        args+=(--mutate "$kept")
        shift 2
        continue
    fi
    args+=("$1")
    shift
done

exec "$stryker" "${args[@]}"
