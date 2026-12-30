#!/usr/bin/env bash
# Runs StrykerJS through stryker.sh with MateCat's settings. `yarn mutation` calls this file,
# not stryker.sh.
#
# stryker.sh is the mutation script of Test-Guard, copied here unchanged (version 1 of
# https://github.com/Ostico/test-guard/blob/81c0af5a271a714d00c427c17ddb3becb794301b/scripts/mutation/stryker.sh).
# Its header lists the settings. To upgrade, replace the file with the new version of that script.
#
# STRYKER_BASE (default: origin/develop) is the commit or ref the changed lines are counted from.
# Only the lines of public/js added or changed since the merge base are mutated, uncommitted
# changes included; test files are left out, and so are public/js/api/ and index.js files
# (filter-mutate.sh, the Stryker command stryker.sh runs). MUTATION_REPORT must match jsonReporter.fileName in
# stryker.config.mjs. Arguments go to `stryker run` unchanged.
set -euo pipefail

export MUTATION_BASE="${STRYKER_BASE:-origin/develop}"
export MUTATION_SOURCE="public/js"
export MUTATION_REPORT="tmp/stryker/mutation.json"
export STRYKER_REPORTERS="${STRYKER_REPORTERS:-json,html,clear-text,progress}"
# stryker.sh runs it from the root of the repository.
export STRYKER_BIN="dev-tools/stryker/filter-mutate.sh"

exec "$(dirname "${BASH_SOURCE[0]}")/stryker.sh" "$@"
