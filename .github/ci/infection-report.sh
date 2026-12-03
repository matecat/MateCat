#!/bin/bash
# Prints, as markdown, the result of the Infection run of the PHP tests job: a table of counts,
# the verdict, and every escaped mutant with its file, line and diff. The "Mutation testing
# gate" job of .github/workflows/_ci-cd.yml shows it in its log, in the run summary and in a
# comment on the pull request.
#
# The folder holds the infection-report artifact: exit-code always, summary.json and
# infection.json when Infection ran.
#
# REPORT_SHA, when set, is the commit the report belongs to; it is printed below the heading,
# so a reader can tell a report from an older push.
#
# Example: REPORT_SHA=106162fa5c .github/ci/infection-report.sh ./infection-report > report.md
set -euo pipefail

DIR="${1:?usage: infection-report.sh <folder of the infection-report artifact>}"
# The comment on the pull request must stay well below GitHub's 65536 characters: the listing
# stops at MAX_LISTED mutants, or earlier, before the next diff would take it past
# LISTING_BUDGET characters (one changed line can be thousands of characters long).
MAX_LISTED=30
LISTING_BUDGET=50000

status="$(cat "$DIR/exit-code")"

# Hidden marker: the gate job finds its own comment by it, to update it on the next push.
echo "<!-- infection-report -->"
echo "### Mutation testing (Infection)"
echo
if [[ -n "${REPORT_SHA:-}" ]]; then
    echo "Commit \`${REPORT_SHA:0:10}\`."
    echo
fi

if [[ ! -f "$DIR/summary.json" ]]; then
    if [[ "$status" == 0 ]]; then
        echo "No PHP line under \`lib/\` added or changed: nothing to mutate."
    else
        echo "**Failed**: Infection stopped with exit code $status before it wrote a report. See the log of the PHP tests job."
    fi
    exit 0
fi

jq -r '.stats |
    "| Mutants | Killed | Escaped | Not covered | Timed out | Covered MSI |",
    "|---:|---:|---:|---:|---:|---:|",
    "| \(.totalMutantsCount) | \(.killedCount) | \(.escapedCount) | \(.notCoveredCount) | \(.timeOutCount) | \(.coveredCodeMsi)% |"' \
    "$DIR/summary.json"
echo

if [[ "$status" == 0 ]]; then
    echo "**Passed.**"
else
    echo "**Failed**: the covered MSI is below the threshold in \`infection.json5\`, or the run broke (exit code $status)."
fi

if [[ ! -f "$DIR/infection.json" ]] || [[ "$(jq '.escaped | length' "$DIR/infection.json")" == 0 ]]; then
    exit 0
fi

echo
echo "#### Escaped mutants"
echo
echo "No test failed when Infection made these changes: add or tighten an assertion that catches each one. A change no test can tell apart from the original (an equivalent mutant) can be skipped with an \`@infection-ignore\` annotation."
echo
# Each escaped mutant becomes one block; the reduce keeps blocks in order until the first one
# that would break a limit, then lists no more and counts the rest.
jq -r --argjson max "$MAX_LISTED" --argjson budget "$LISTING_BUDGET" '
    [.escaped[] |
        "<details><summary><code>\(.mutator.originalFilePath | sub("^.*?/lib/"; "lib/")):\(.mutator.originalStartLine)</code> \(.mutator.mutatorName)</summary>\n\n```diff\n\(.diff | rtrimstr("\n"))\n```\n</details>\n"
    ] as $blocks |
    reduce $blocks[] as $block ({listing: "", listed: 0, full: false};
        if .full or .listed >= $max or (.listing | length) + ($block | length) > $budget
        then .full = true
        else .listing += $block + "\n" | .listed += 1
        end
    ) |
    .listing,
    if .listed < ($blocks | length)
    then "... and \(($blocks | length) - .listed) more: see the infection-report artifact of the run, which holds every diff."
    else empty
    end' \
    "$DIR/infection.json"
