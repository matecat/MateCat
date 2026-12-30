#!/bin/bash
# Runs the PHPUnit suite inside the test-node container. Called by the "PHP tests" job of
# .github/workflows/_ci-cd.yml, which mounts /ci-out (reports) and /ci-cache (composer cache).
#
# Example: docker compose -f docker/docker-compose-ci.yml run --rm test-node \
#          /var/www/matecat/.github/ci/php-tests.sh
set -euo pipefail
cd /var/www/matecat

until mysql -h mysql -u root -e "status" > /dev/null 2>&1; do
    echo "=> Waiting for MySQL"
    sleep 2
done

mysql -u root -h mysql -e "SET @@GLOBAL.sql_mode='NO_ENGINE_SUBSTITUTION';"
mysql -u root -h mysql -e "SET @@GLOBAL.explicit_defaults_for_timestamp='ON';"
mysql -u root -h mysql -e "SET @@GLOBAL.character_set_server='utf8';"

php -r "readfile('https://getcomposer.org/installer');" | php
php composer.phar -n install
rm composer.phar

# INFECTION_BASE is set on pull requests only, to the commit the pull request merges into. Then
# the run also writes the XML coverage and the JUnit log Infection needs, and Infection mutates
# the lib/ lines the pull request changes, reusing that coverage instead of running the suite
# again. Its thresholds are in infection.json5.
if [[ -z "${INFECTION_BASE:-}" ]]; then
    ./vendor/bin/phpunit --configuration ./phpunit.xml --coverage-clover=/ci-out/php-coverage.xml
    exit 0
fi

mkdir -p /ci-out/infection
./vendor/bin/phpunit --configuration ./phpunit.xml --coverage-clover=/ci-out/php-coverage.xml \
    --coverage-xml=/ci-out/infection/coverage-xml --log-junit=/ci-out/infection/junit.xml

# The .git folder is mounted from the runner, so its owner differs from the container user.
git config --global --add safe.directory /var/www/matecat

# A score below the thresholds must not fail this job: test-guard needs its coverage report.
# The test-guard job judges infection.json (Layer 0) and fails the pull request below the
# threshold. run.sh passes --logger-json=$MUTATION_REPORT to Infection itself, and writes an
# empty report there when Infection logs nothing (every changed file excluded, or no test runs
# a changed line), which Layer 0 reads as SKIP. A report still missing (no PHP line added under
# lib/, or a crash) is judged by Test-Guard's mutation-paths input. The group folds Infection's
# output in the job log, below the PHPUnit run.
echo "::group::Mutation testing (Infection)"
INFECTION_PHAR_DIR=/ci-cache/infection MUTATION_REPORT=/ci-out/infection/infection.json \
    dev-tools/infection/run.sh \
    --coverage=/ci-out/infection --skip-initial-tests --no-progress \
    --logger-github=true \
    --logger-text=/ci-out/infection/infection.log \
    --logger-html=/ci-out/infection/infection.html \
    --logger-summary-json=/ci-out/infection/summary.json || true
echo "::endgroup::"
