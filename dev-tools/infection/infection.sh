#!/usr/bin/env bash
# test-guard mutation script: infection.sh, version 2
#
# Runs Infection (PHP mutation testing) on the PHP lines a pull request adds, for the
# mutation-report input of Test-Guard (https://github.com/Ostico/test-guard). When the pull
# request adds no PHP line under the source directories, it prints one line and exits 0 without
# a report: set Test-Guard's mutation-paths input, and Layer 0 reads that as SKIP.
#
# Infection also exits 0 without a log when its own filter leaves nothing to mutate: every
# changed file is in the excludes of its configuration, or no test runs a changed line. The
# script then writes an empty report and says so, which Layer 0 reads as SKIP. So that no other
# run can end without a log, the script passes --logger-json with the absolute MUTATION_REPORT
# path last (it wins over infection.json5's logs.json), and stops before Infection runs when
# --logger-json names another path or --log-verbosity turns the log off.
#
# Settings (environment variables; arguments go to Infection unchanged):
#   MUTATION_BASE       the commit or ref the pull request starts from.
#                       Default: origin/$GITHUB_BASE_REF when that is set.
#   MUTATION_SOURCE     source directories, space-separated. Default: src
#   MUTATION_REPORT     where Infection writes its JSON log (the script passes it as
#                       --logger-json), deleted before the run so a stale file never stands in
#                       for one. Default: infection.json
#   INFECTION_BIN       the path of the Infection executable, for example vendor/bin/infection:
#                       one word, no arguments (pass those to this script). When unset, the
#                       PHAR of the release pinned below is downloaded and its SHA-256 checked.
#   INFECTION_PHAR_DIR  where the PHAR is kept. Default: vendor/infection-phar
#
# Paths are relative to the root of the git repository of the working directory.
# Needs git 2.31 or later.
set -euo pipefail

INFECTION_VERSION="0.35.15"
INFECTION_SHA256="3332e52a23bacbd8dccb1311d148d7ff588e41dd59ca1a53d0a251e22812ee18"

die() {
    echo "infection.sh: $*" >&2
    exit 1
}

root="$(git rev-parse --show-toplevel)" || die "git rev-parse failed; run it inside a git repository"
cd "$root"

# A committed or stale report must never stand in for this run, even when the run stops on a
# setting below or nothing is mutated.
report="${MUTATION_REPORT:-infection.json}"
rm -f -- "$report"

base="${MUTATION_BASE:-${GITHUB_BASE_REF:+origin/$GITHUB_BASE_REF}}"
[[ -n "$base" ]] || die "set MUTATION_BASE to the commit or ref the pull request starts from"
# A base that starts with "-" would reach git as an option.
[[ "$base" != -* ]] || die "MUTATION_BASE must not start with '-': $base"

# Infection resolves a relative log path from the directory of its configuration file, so the
# path it gets is absolute.
case "$report" in
    /*) log_path="$report" ;;
    *) log_path="$root/$report" ;;
esac

# Infection must write its JSON log where Test-Guard reads it, or the empty report below would
# stand in for every run. An option takes its value after "=" or as the next argument.
check_logger_json() {
    [[ "$1" == "$report" || "$1" == "$log_path" ]] \
        || die "--logger-json '$1' and MUTATION_REPORT '$report' name different files;" \
            "set MUTATION_REPORT to the --logger-json path"
}
# Infection reads "3", "03" or "3x" as none too, so only the values that keep the log pass.
check_log_verbosity() {
    case "$1" in
        all | default | 1 | 2) ;;
        *) die "--log-verbosity '$1' may write no JSON report, and Test-Guard needs one;" \
            "use all or default" ;;
    esac
}
option=""
for arg in "$@"; do
    case "$option" in
        --logger-json) check_logger_json "$arg" ;;
        --log-verbosity) check_log_verbosity "$arg" ;;
    esac
    option=""
    case "$arg" in
        --logger-json=*) check_logger_json "${arg#*=}" ;;
        --log-verbosity=*) check_log_verbosity "${arg#*=}" ;;
        --logger-json | --log-verbosity) option="$arg" ;;
    esac
done
[[ -z "$option" ]] || die "$option needs a value"

# GIT_CONFIG_COUNT, used below, needs git 2.31; older git ignores it without a word.
# "git version 2.39.3 (Apple Git-146)" gives major 2, minor 39.
git_version="$(git --version)"
read -r _ _ version _ <<< "$git_version"
IFS=. read -r major minor _ <<< "$version"
if [[ ! "$major" =~ ^[0-9]+$ || ! "$minor" =~ ^[0-9]+$ ]] \
    || ((10#$major < 2 || (10#$major == 2 && 10#$minor < 31))); then
    die "git 2.31 or later is needed, found: $git_version"
fi

# Split on spaces, tabs and newlines (a YAML block gives one name per line); read never
# expands a name such as "*".
source_list="${MUTATION_SOURCE:-src}"
read -r -a sources <<< "${source_list//$'\n'/ }"
((${#sources[@]} > 0)) || die "MUTATION_SOURCE names no directory"
pathspecs=()
for dir in "${sources[@]}"; do
    pathspecs+=("${dir%/}/*.php")
done

# Git reports a moved file that also changed as renamed, and Infection mutates only added and
# modified files, so it would skip that file. With rename detection off, the moved file is
# added and mutated, and Test-Guard, which sees it as changed, gets its mutants. The entry is
# appended after any the caller set, so it wins over them.
config_count="${GIT_CONFIG_COUNT:-0}"
[[ "$config_count" =~ ^[0-9]+$ ]] || die "GIT_CONFIG_COUNT is not a number: $config_count"
export "GIT_CONFIG_KEY_$config_count=diff.renames" "GIT_CONFIG_VALUE_$config_count=false"
export GIT_CONFIG_COUNT=$((config_count + 1))

# The merge base Infection computes too: the base itself when there is none.
merge_base="$(git merge-base "$base" HEAD 2> /dev/null || echo "$base")"
# A failing diff (unknown base, broken checkout) is an error, never "nothing to mutate".
numstat="$(git diff --no-renames --numstat "$merge_base" -- "${pathspecs[@]}")" \
    || die "git diff against $base failed"
# The first column counts the added lines ("-" for a binary file).
if ! awk '$1 ~ /^[1-9]/ { found = 1 } END { exit !found }' <<< "$numstat"; then
    echo "No PHP line added under ${sources[*]} since $base: nothing to mutate."
    exit 0
fi

# --only-covering-test-cases runs, for each mutant, only the tests that cover its line.
args=(--git-diff-lines "--git-diff-base=$base" --only-covering-test-cases)

sha256_of() {
    "${hasher[@]}" < "$1" | cut -d ' ' -f 1
}

download_phar() {
    if command -v sha256sum > /dev/null 2>&1; then
        hasher=(sha256sum)
    elif command -v shasum > /dev/null 2>&1; then
        hasher=(shasum -a 256)
    else
        die "sha256sum or shasum is needed to check the Infection PHAR"
    fi

    phar_dir="${INFECTION_PHAR_DIR:-vendor/infection-phar}"
    phar="$phar_dir/infection-$INFECTION_VERSION.phar"
    if [[ ! -f "$phar" || "$(sha256_of "$phar")" != "$INFECTION_SHA256" ]]; then
        # A PHAR that fails the check never stays on disk, even when the download below fails.
        rm -f -- "$phar"
        mkdir -p -- "$phar_dir"
        echo "Downloading Infection $INFECTION_VERSION"
        # A file of its own per run, so two runs sharing the directory never check or move a file
        # the other is still writing.
        download="$(mktemp "$phar_dir/infection.phar.XXXXXX")"
        trap 'rm -f -- "$download"' EXIT
        curl -fsSL -o "$download" \
            "https://github.com/infection/infection/releases/download/$INFECTION_VERSION/infection.phar"
        if [[ "$(sha256_of "$download")" != "$INFECTION_SHA256" ]]; then
            die "the Infection $INFECTION_VERSION PHAR does not match the pinned SHA-256; not running it"
        fi
        mv -f -- "$download" "$phar"
        trap - EXIT
    fi
}

if [[ -n "${INFECTION_BIN:-}" ]]; then
    infection=("$INFECTION_BIN")
else
    download_phar
    infection=(php "$phar")
fi
status=0
# The last --logger-json wins, so the path Test-Guard reads beats one from the configuration.
"${infection[@]}" "${args[@]}" "$@" "--logger-json=$log_path" || status=$?

# With the log path forced above, Infection exits 0 without a log only when its filter leaves
# nothing to mutate. Test-Guard reads a missing report as a failed run, so an empty one says
# there was nothing to judge.
if ((status == 0)) && [[ ! -e "$report" ]]; then
    mkdir -p -- "$(dirname -- "$report")"
    empty='{"schemaVersion": "2", "thresholds": {"high": 80, "low": 60}, "files": {}}'
    printf '%s\n' "$empty" > "$report"
    echo "Infection wrote no report (nothing left to mutate after its filter):" \
        "wrote an empty $report, which Layer 0 reads as SKIP."
fi
exit "$status"
