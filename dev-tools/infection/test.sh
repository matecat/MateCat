#!/usr/bin/env bash
# `composer test`: runs the PHPUnit suite with coverage, then Infection on the lines of lib/
# changed since INFECTION_BASE (default: origin/develop). Infection reuses the coverage of that
# run, so the suite runs only once. When a test fails, Infection does not run.
#
# Tests of the ExternalServices group are left out, as in every local run: they need cloud keys.
# CI runs the same steps in .github/ci/php-tests.sh, with that group included.
#
# Example: INFECTION_BASE=origin/master composer test
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

COVERAGE_DIR="tmp/infection/coverage"
rm -rf "$COVERAGE_DIR"

# PHPUnit picks PCOV when it is loaded; otherwise it needs Xdebug in coverage mode.
XDEBUG_MODE=coverage vendor/bin/phpunit \
    --exclude-group=ExternalServices \
    --coverage-xml="$COVERAGE_DIR/coverage-xml" \
    --log-junit="$COVERAGE_DIR/junit.xml"

dev-tools/infection/infection.sh --coverage="$COVERAGE_DIR" --skip-initial-tests
