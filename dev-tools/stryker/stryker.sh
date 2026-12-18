#!/usr/bin/env bash
# test-guard mutation script: stryker.sh, version 1
#
# Runs StrykerJS (JavaScript and TypeScript mutation testing) on the lines a pull request adds,
# for the mutation-report input of Test-Guard (https://github.com/Ostico/test-guard). When the
# pull request adds no JavaScript or TypeScript line under the source directories, it prints one
# line and exits 0 without a report: set Test-Guard's mutation-paths input, and Layer 0 reads
# that as SKIP.
#
# Settings (environment variables; arguments go to `stryker run` unchanged, after the script's):
#   MUTATION_BASE       the commit or ref the pull request starts from.
#                       Default: origin/$GITHUB_BASE_REF when that is set.
#   MUTATION_SOURCE     source directories, separated by spaces, tabs or newlines. Default: src
#   MUTATION_REPORT     the JSON report path set in the Stryker config (jsonReporter.fileName),
#                       deleted before the run so a stale file never stands in for one.
#                       Default: reports/mutation/mutation.json
#   STRYKER_BIN         the Stryker command. Default: node_modules/.bin/stryker (the
#                       @stryker-mutator/core dev dependency). Never npx, which can download a
#                       package at run time.
#   STRYKER_REPORTERS   passed as --reporters, which replaces the reporters of the config file.
#                       Default: json,clear-text
#
# Files: the extensions StrykerJS mutates by default except .html (listed below), minus its
# default test files (a name ending in .spec or .test before the extension, first letter in
# either case, or a file under a __tests__ directory): an explicit --mutate replaces StrykerJS's
# default, so the script applies it itself. Only the added lines are mutated, as one mutation
# range file:start-end per hunk.
# Linux limits one argument to 128 KiB, so a pull request with some thousands of hunks makes
# the exec fail with "Argument list too long".
#
# Paths are relative to the root of the git repository of the working directory.
set -euo pipefail

die() {
    echo "stryker.sh: $*" >&2
    exit 1
}

root="$(git rev-parse --show-toplevel)" || die "git rev-parse failed; run it inside a git repository"
cd "$root"

# A committed or stale report must never stand in for this run, even when the run stops on a
# setting below or nothing is mutated.
report="${MUTATION_REPORT:-reports/mutation/mutation.json}"
rm -f -- "$report"

base="${MUTATION_BASE:-${GITHUB_BASE_REF:+origin/$GITHUB_BASE_REF}}"
[[ -n "$base" ]] || die "set MUTATION_BASE to the commit or ref the pull request starts from"
# A base that starts with "-" would reach git as an option.
[[ "$base" != -* ]] || die "MUTATION_BASE must not start with '-': $base"

# read -a splits on blanks and never expands a glob in the value.
source_list="${MUTATION_SOURCE:-src}"
read -r -a sources <<< "${source_list//$'\n'/ }"
((${#sources[@]} > 0)) || die "MUTATION_SOURCE names no directory"
pathspecs=()
# git reads "src//*.js" as "src/*.js", so a trailing "/" in a directory needs no care.
for dir in "${sources[@]}"; do
    for ext in js cjs mjs jsx ts cts mts tsx vue svelte; do
        pathspecs+=("$dir/*.$ext")
    done
done

# StrykerJS's default test files. The extension always sits in the file name, so ".spec" or
# ".test" before it can only end the file name too.
is_test_file() {
    [[ "/$1" != */__tests__/* ]] || return 0
    local stem="${1%.*}"
    [[ "$stem" == *.[sS]pec || "$stem" == *.[tT]est ]]
}

# StrykerJS reads the path of a range as a minimatch glob, and refuses a range on a path that
# holds a glob: each glob character goes in a class of its own, so app/[id]/page.tsx is sent as
# app/[[]id[]]/page.tsx and matches only itself. A leading "!" would make the range an
# exclusion, so the path goes behind "./".
glob_literal() {
    local c i
    literal=""
    for ((i = 0; i < ${#1}; i++)); do
        c="${1:i:1}"
        if [[ '*?[]{}()' == *"$c"* ]]; then literal+="[$c]"; else literal+="$c"; fi
    done
    [[ "$literal" != '!'* ]] || literal="./$literal"
}

# Rename detection is off, as in Test-Guard's view of a moved and edited file. A failing diff
# (unknown base, broken checkout) is an error, never "nothing to mutate".
merge_base="$(git merge-base "$base" HEAD 2> /dev/null || echo "$base")"
names="$(git diff --no-renames -z --name-only "$merge_base" -- "${pathspecs[@]}" | tr '\0' '\n')" \
    || die "git diff against $base failed"

# A StrykerJS mutation range is file:startLine-endLine, lines from 1, end included. With no
# context lines, each hunk header "@@ -a,b +start,count @@" gives the added lines; count is 1
# when it is left out and 0 for a hunk that only deletes.
hunk='^@@ -[0-9]+(,[0-9]+)? \+([0-9]+)(,([0-9]+))? @@'
mutate=""
while IFS= read -r path; do
    [[ -n "$path" ]] || continue
    ! is_test_file "$path" || continue
    # No context, no merged hunks, no color, no external diff, no textconv filter, whatever the
    # user's git config or .gitattributes; the pathspec is literal, so a name such as
    # src/[ab].js matches only itself. The diff of the names above already reached git and the
    # base, so a failure here is left to set -e.
    patch="$(git diff --no-renames --no-color --no-ext-diff --no-textconv -U0 \
        --inter-hunk-context=0 "$merge_base" -- ":(literal)$path")"
    glob_literal "$path"
    while IFS= read -r line; do
        [[ "$line" =~ $hunk ]] || continue
        start="${BASH_REMATCH[2]}"
        count="${BASH_REMATCH[4]:-1}"
        ((count > 0)) || continue
        [[ "$path" != *,* ]] || die "a changed path holds a comma, which --mutate splits on: $path"
        [[ "$path" != *\\* ]] \
            || die "a changed path holds a backslash, which StrykerJS reads as /: $path"
        mutate="${mutate:+$mutate,}$literal:$start-$((start + count - 1))"
    done <<< "$patch"
done <<< "$names"

if [[ -z "$mutate" ]]; then
    echo "No JavaScript or TypeScript line added under ${sources[*]} since $base: nothing to mutate."
    exit 0
fi

bin="${STRYKER_BIN:-node_modules/.bin/stryker}"
command -v -- "$bin" > /dev/null 2>&1 \
    || die "Stryker not found at $bin; install @stryker-mutator/core or set STRYKER_BIN"

exec "$bin" run --mutate "$mutate" --reporters "${STRYKER_REPORTERS:-json,clear-text}" "$@"
