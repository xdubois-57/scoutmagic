#!/bin/bash
set -euo pipefail

# ScoutMagic — put the parts of a split end-to-end run back together.
#
# Usage: ./scripts/e2e-merge-parts.sh <directory>
#
# CI splits the browser suite over several jobs (issue #2096,
# .github/workflows/checks.yml's e2e-tests), each with its own database and
# its own server. Every part leaves in <directory>:
#   - <part>.cov   its coverage, one folded fragment (scripts/e2e.sh,
#                  E2E_COVERAGE_PART_FILE);
#   - <part>.zip   its Playwright `blob` report, on an evidence run only
#                  (tests/e2e/playwright.config.js).
#
# What this writes is what an unsplit run writes, at the same places:
#   - coverage-e2e.xml, the Clover report SonarQube Cloud reads;
#   - tests/e2e/playwright-report/, one HTML report of every test, when
#     there are blob reports.
#
# Nothing here is best-effort, unlike the coverage step of scripts/e2e.sh:
# a report made of some of the parts reads exactly like a complete one, so a
# missing part fails.

PARTS_DIR="${1:-}"
if [[ -z "${PARTS_DIR}" || ! -d "${PARTS_DIR}" ]]; then
    echo "Usage: ./scripts/e2e-merge-parts.sh <directory holding the parts>" >&2
    exit 1
fi
PARTS_DIR="$(cd "${PARTS_DIR}" && pwd)"

cd "$(dirname "${BASH_SOURCE[0]}")/.."

php scripts/e2e-support.php merge-coverage "${PARTS_DIR}" coverage-e2e.xml

shopt -s nullglob
reports=("${PARTS_DIR}"/*.zip)
if [[ "${#reports[@]}" -eq 0 ]]; then
    exit 0
fi

# A part whose coverage could not be folded is green (scripts/e2e.sh: a
# reporting problem never changes a test verdict), and would be missing from
# the report without a word.
fragments=("${PARTS_DIR}"/*.cov)
if [[ "${#fragments[@]}" -ne "${#reports[@]}" ]]; then
    echo "ERROR: ${#reports[@]} part(s) left a Playwright report and ${#fragments[@]} left their coverage." >&2
    exit 1
fi

export PLAYWRIGHT_HTML_OUTPUT_DIR="${PWD}/tests/e2e/playwright-report"
export PLAYWRIGHT_HTML_OPEN=never
export PLAYWRIGHT_JSON_OUTPUT_FILE="${PARTS_DIR}/merged.json"
npm exec --no -- playwright merge-reports --reporter=html,json "${PARTS_DIR}"

# The report must hold the whole suite: a part left out of the matrix, or a
# shard count changed in one place only, is a run where every job is green
# and some tests never ran. The configuration refuses to load without an
# address; listing the tests opens none.
export PLAYWRIGHT_JSON_OUTPUT_FILE="${PARTS_DIR}/suite.json"
E2E_BASE_URL="http://localhost" npm exec --no -- playwright test --config=tests/e2e/playwright.config.js --list --reporter=json > /dev/null

node -e '
    const { readFileSync } = require("node:fs");
    const count = (suite) => (suite.suites ?? []).reduce((sum, child) => sum + count(child), 0)
        + (suite.specs ?? []).reduce((sum, spec) => sum + spec.tests.length, 0);
    const [ran, expected] = process.argv.slice(1).map((file) => count(JSON.parse(readFileSync(file, "utf8"))));
    if (ran !== expected || ran === 0) {
        console.error(`ERROR: the parts ran ${ran} test(s) and the suite has ${expected}.`);
        process.exit(1);
    }
    console.log(`E2E: one report of the ${ran} tests of the suite.`);
' "${PARTS_DIR}/merged.json" "${PARTS_DIR}/suite.json"
