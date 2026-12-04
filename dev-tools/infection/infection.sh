#!/usr/bin/env bash
# Runs Infection (PHP mutation testing) on the lines of lib/ added or changed since the merge
# base with INFECTION_BASE (default: origin/develop). Uncommitted changes count too.
#
# Infection is not a composer dependency: it needs symfony/console 6.4 or later, and MateCat
# locks 5.x. This script downloads the PHAR of a pinned release and checks its SHA-256 before
# it runs it. To upgrade, change INFECTION_VERSION and INFECTION_SHA256 together.
#
# Arguments go to Infection unchanged. Examples:
#   dev-tools/infection/infection.sh
#       Infection runs the test suite itself first, to collect coverage.
#   dev-tools/infection/infection.sh --coverage=tmp/infection/coverage --skip-initial-tests
#       Reuses the coverage of a PHPUnit run, as `composer test` does.
#   INFECTION_BASE=HEAD~3 dev-tools/infection/infection.sh
#       Mutates what the last three commits changed.
#
# INFECTION_PHAR_DIR sets where the PHAR is kept (default: vendor/infection-phar).
set -euo pipefail

INFECTION_VERSION="0.35.15"
INFECTION_SHA256="3332e52a23bacbd8dccb1311d148d7ff588e41dd59ca1a53d0a251e22812ee18"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

BASE="${INFECTION_BASE:-origin/develop}"
PHAR_DIR="${INFECTION_PHAR_DIR:-$ROOT/vendor/infection-phar}"
PHAR="$PHAR_DIR/infection-$INFECTION_VERSION.phar"

sha256_of() {
    if command -v sha256sum > /dev/null; then
        sha256sum "$1" | cut -d ' ' -f 1
    else
        shasum -a 256 "$1" | cut -d ' ' -f 1
    fi
}

if [[ ! -f "$PHAR" || "$(sha256_of "$PHAR")" != "$INFECTION_SHA256" ]]; then
    mkdir -p "$PHAR_DIR"
    echo "Downloading Infection $INFECTION_VERSION"
    curl -fsSL -o "$PHAR.download" \
        "https://github.com/infection/infection/releases/download/$INFECTION_VERSION/infection.phar"
    if [[ "$(sha256_of "$PHAR.download")" != "$INFECTION_SHA256" ]]; then
        rm -f "$PHAR.download"
        echo "The Infection $INFECTION_VERSION PHAR does not match the pinned SHA-256; not running it." >&2
        exit 1
    fi
    mv "$PHAR.download" "$PHAR"
fi

# Git reports a moved file that also changed as renamed (R), and Infection mutates only added
# (A) and modified (M) files, so it would skip that file. With rename detection off, git
# reports it as added, and Infection mutates the whole file. This applies to every git command
# below and to the ones Infection runs.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=diff.renames GIT_CONFIG_VALUE_0=false

# Infection stops with an error when the diff adds no line to a source file. A change that adds
# no PHP line under lib/ has nothing to mutate, so it ends here, as a success. The merge base
# is the one Infection computes too: the base itself when there is none, as in a shallow clone.
merge_base="$(git merge-base "$BASE" HEAD 2> /dev/null || echo "$BASE")"
# The diff is stored first, so a failing git diff (a base that does not exist, a broken
# checkout) stops the script with an error instead of reading as a change with nothing to
# mutate. grep then reads it from a string, not a pipe: with pipefail, grep -q quitting at the
# first match could fail the command that writes to it.
diff="$(git diff --unified=0 --no-color --diff-filter=AM "$merge_base" -- 'lib/*.php')"
if ! grep -q '^+[^+]' <<< "$diff"; then
    echo "No PHP line under lib/ added or changed since $BASE: nothing to mutate."
    exit 0
fi

# --only-covering-test-cases runs, for each mutant, only the test methods that cover its line,
# not their whole test classes: many classes hold slow DB tests.
exec php "$PHAR" --git-diff-lines --git-diff-base="$BASE" --only-covering-test-cases "$@"
