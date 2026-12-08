#!/usr/bin/env bash
# Runs Infection through infection.sh with MateCat's settings. composer, test.sh and the CI job
# call this file, not infection.sh.
#
# infection.sh is the mutation script of Test-Guard, copied here unchanged (version 2 of
# https://github.com/Ostico/test-guard/blob/40f4031dcc4ea6ee8063dd806689716d593509cc/scripts/mutation/infection.sh).
# Its header lists the settings. To upgrade, replace the file with the new version of that script.
#
# INFECTION_BASE (default: origin/develop) is the commit or ref the changed lines are counted
# from. MUTATION_REPORT is where Infection writes its JSON log (default: tmp/infection/
# infection.json, beside the other Infection files); infection.sh passes it to Infection as
# --logger-json, so do not pass that option here. Arguments go to Infection unchanged.
set -euo pipefail

export MUTATION_BASE="${INFECTION_BASE:-origin/develop}"
export MUTATION_SOURCE="lib"
export MUTATION_REPORT="${MUTATION_REPORT:-tmp/infection/infection.json}"

exec "$(dirname "${BASH_SOURCE[0]}")/infection.sh" "$@"
