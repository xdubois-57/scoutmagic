#!/bin/bash
set -euo pipefail

# Usage: ./scripts/check-sonar-release.test.sh
#
# Exercises scripts/check-sonar-release.sh against every scenario from
# AGENTS.md / the SonarQube release gate spec, without ever touching real
# SonarQube Cloud data: a fake `curl` (this script's own directory,
# prepended to PATH) intercepts every request and returns a canned JSON
# fixture chosen from the requested URL, so the gate's actual decision
# logic — not network access — is what gets tested. Run manually
# (`./scripts/check-sonar-release.test.sh`); not wired into CI, since CI's
# own `sonarqube` job already exercises the real API against the real
# project on every push/PR.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
GATE_SCRIPT="${SCRIPT_DIR}/check-sonar-release.sh"
FAKE_BIN_DIR="$(mktemp -d)"
trap 'rm -rf "${FAKE_BIN_DIR}"' EXIT

PASS_COUNT=0
FAIL_COUNT=0

# Builds a fake `curl` that recognizes each SonarQube Web API endpoint by a
# substring of its path and returns the matching fixture body with HTTP 200,
# regardless of query parameters — good enough to drive the gate script's
# logic deterministically. Scenario-specific overrides (auth failure,
# network error, invalid JSON, HTTP 500) replace this default before each
# such test.
write_default_fake_curl() {
    local analysis_revision="$1"
    local quality_gate_status="$2"
    local security_issues_total="$3"
    local hotspots_total="$4"
    # $5/$6 used to be the HIGH and BLOCKER counts, back when the gate had
    # a severity floor. It has none any more (see AGENTS.md § The rule, in
    # one sentence), so they are now the total and the body of the single
    # paged "every unresolved issue" query. Existing call sites pass 0 0,
    # which still means "nothing to report".
    local all_issues_total="$5"
    local all_issues_json="${6:-[]}"
    if [[ "${all_issues_json}" == "0" ]]; then
        all_issues_json="[]"
    fi
    # Optional: a raw JSON array of {"status":..., "metricKey":...} objects,
    # as SonarQube Cloud's project_status response carries per-condition
    # detail — drives the coverage-only carve-out tests below. Defaults to
    # "[]" (no detail), matching every pre-existing call site here that
    # never passed a 7th argument.
    local qg_conditions_json="${7:-[]}"

    cat > "${FAKE_BIN_DIR}/curl" <<EOF
#!/bin/bash
# Parse just enough of the real curl invocation used by check-sonar-release.sh:
# ... -o <file> -w '%{http_code}' -H 'Authorization: ...' '<url>'
out_file=""
url=""
args=("\$@")
for ((i=0; i<\${#args[@]}; i++)); do
    if [[ "\${args[i]}" == "-o" ]]; then
        out_file="\${args[i+1]}"
    fi
done
url="\${args[\${#args[@]}-1]}"

case "\$url" in
    */project_analyses/search*)
        printf '{"analyses":[{"revision":"${analysis_revision}"}]}' > "\${out_file}"
        ;;
    */qualitygates/project_status*)
        printf '{"projectStatus":{"status":"${quality_gate_status}","conditions":${qg_conditions_json}}}' > "\${out_file}"
        ;;
    */hotspots/search*)
        printf '{"paging":{"total":${hotspots_total}},"hotspots":[]}' > "\${out_file}"
        ;;
    */issues/search*impactSoftwareQualities=SECURITY*)
        printf '{"paging":{"total":${security_issues_total}},"issues":[]}' > "\${out_file}"
        ;;
    */issues/search*)
        # The gate's own paging query: every unresolved issue, filtered
        # in the script by the exemption rule. \${all_issues_json} is a
        # raw JSON array of issue objects, so a test can hand the gate
        # findings with real tags and impacts and see which ones it
        # decides are blocking.
        printf '{"paging":{"total":${all_issues_total}},"issues":${all_issues_json}}' > "\${out_file}"
        ;;
    *)
        printf '{}' > "\${out_file}"
        ;;
esac
echo -n "200"
EOF
    chmod +x "${FAKE_BIN_DIR}/curl"
}

write_fake_curl_body() {
    # $1: bash body assigned verbatim as the fake curl script
    cat > "${FAKE_BIN_DIR}/curl" <<EOF
#!/bin/bash
$1
EOF
    chmod +x "${FAKE_BIN_DIR}/curl"
}

run_case() {
    local name="$1" expected_exit="$2"
    local actual_exit=0
    local output

    # SONAR_TOKEN_FILE points at a path inside the disposable FAKE_BIN_DIR
    # (never created unless a test explicitly wants the "token loaded from
    # local file" path) so no test can ever read or write a real
    # developer's <repo>/.sonar-token. Stdin is explicitly /dev/null so the
    # gate script's interactive-prompt branch (`-t 0`) never triggers here,
    # regardless of whether this test suite itself is run from a terminal.
    output="$(PATH="${FAKE_BIN_DIR}:${PATH}" SONAR_TOKEN="fake-token-for-tests" SONAR_TOKEN_FILE="${FAKE_BIN_DIR}/.sonar-token-unused" "${GATE_SCRIPT}" < /dev/null 2>&1)" || actual_exit=$?

    if [[ "${actual_exit}" -eq "${expected_exit}" ]]; then
        echo "PASS: ${name} (exit ${actual_exit})"
        PASS_COUNT=$((PASS_COUNT + 1))
    else
        echo "FAIL: ${name} (expected exit ${expected_exit}, got ${actual_exit})"
        echo "--- output ---"
        echo "${output}"
        echo "--------------"
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
}

HEAD_SHA="$(git -C "${SCRIPT_DIR}/.." rev-parse HEAD)"

echo "1. No blocking finding -> PASS"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 0 0
run_case "no findings" 0

echo "2. Active security finding -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 1 0 0 0
run_case "active security issue" 1

echo "2b. Unreviewed security hotspot -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 1 0 0
run_case "unreviewed hotspot" 1

# ---------------------------------------------------------------
# The exemption rule, which is the whole point of this gate.
#
# AGENTS.md § The rule, in one sentence: 100% of findings must be fixed,
# EXCEPT those that are MAINTAINABILITY *and* LOW *and* tagged
# `convention` — all three at once. Each case below removes exactly one
# of the three conditions and asserts the finding blocks, because "two
# out of three" is the mistake this rule invites.
# ---------------------------------------------------------------
issue_json() {
    local tags="$1"
    local impacts="$2"
    printf '[{"key":"AY-1","rule":"php:S103","tags":%s,"impacts":%s}]' "${tags}" "${impacts}"
}
MAINT_LOW='[{"softwareQuality":"MAINTAINABILITY","severity":"LOW"}]'
CONVENTION='["convention"]'

echo "3. The exempt finding: MAINTAINABILITY + LOW + convention -> PASS"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 "$(issue_json "${CONVENTION}" "${MAINT_LOW}")"
run_case "maintainability/low/convention is exempt" 0

echo "3a. Same finding without the convention tag -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 "$(issue_json '["design"]' "${MAINT_LOW}")"
run_case "maintainability/low, no convention tag" 1

echo "3b. Same finding with no tags at all -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 "$(issue_json '[]' "${MAINT_LOW}")"
run_case "maintainability/low, untagged" 1

echo "3c. convention + MAINTAINABILITY but MEDIUM -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 \
    "$(issue_json "${CONVENTION}" '[{"softwareQuality":"MAINTAINABILITY","severity":"MEDIUM"}]')"
run_case "convention nit at MEDIUM" 1

echo "3d. convention + LOW but RELIABILITY -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 \
    "$(issue_json "${CONVENTION}" '[{"softwareQuality":"RELIABILITY","severity":"LOW"}]')"
run_case "convention nit impacting reliability" 1

echo "3e. MIXED impacts: maintainability/LOW *and* reliability/MEDIUM -> BLOCK"
# The case a count subtraction would get wrong. This finding satisfies the
# exemption on one of its impacts and not on the other; one impact outside
# the exemption is enough to block.
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 \
    "$(issue_json "${CONVENTION}" '[{"softwareQuality":"MAINTAINABILITY","severity":"LOW"},{"softwareQuality":"RELIABILITY","severity":"MEDIUM"}]')"
run_case "mixed impacts, one outside the exemption" 1

echo "3f. convention-tagged finding carrying NO impacts -> BLOCK"
# Absence of evidence is not an exemption.
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 "$(issue_json "${CONVENTION}" '[]')"
run_case "convention nit with no impacts declared" 1

echo "3g. An exempt finding alongside a blocking one -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 2 \
    '[{"key":"AY-1","tags":["convention"],"impacts":'"${MAINT_LOW}"'},{"key":"AY-2","tags":["convention"],"impacts":[{"softwareQuality":"MAINTAINABILITY","severity":"HIGH"}]}]'
run_case "the exempt one does not hide the other" 1

echo "3h. Two exempt findings and nothing else -> PASS"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 2 \
    '[{"key":"AY-1","tags":["convention"],"impacts":'"${MAINT_LOW}"'},{"key":"AY-2","tags":["convention","brain-overload"],"impacts":'"${MAINT_LOW}"'}]'
run_case "several exempt findings still pass" 0

echo "5. Only non-blocking findings (Quality Gate OK, no security/HIGH/BLOCKER) -> PASS"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 0 0
run_case "non-blocking findings only" 0

echo "5b. Quality gate refused, with no per-condition detail -> BLOCK (fail closed)"
write_default_fake_curl "${HEAD_SHA}" "ERROR" 0 0 0 0
run_case "quality gate error" 1

echo "5c. Quality gate refused on coverage alone -> BLOCK (no carve-out)"
write_default_fake_curl "${HEAD_SHA}" "ERROR" 0 0 0 0 '[{"status":"ERROR","metricKey":"new_coverage"}]'
run_case "quality gate coverage-only error" 1

echo "5d. Quality gate refused on coverage and something else -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "ERROR" 0 0 0 0 '[{"status":"ERROR","metricKey":"new_coverage"},{"status":"ERROR","metricKey":"new_reliability_rating"}]'
run_case "quality gate mixed error" 1

echo "5e. Quality gate refused on something other than coverage -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "ERROR" 0 0 0 0 '[{"status":"ERROR","metricKey":"new_reliability_rating"}]'
run_case "quality gate non-coverage error" 1

echo "6. SonarQube Cloud unreachable -> BLOCK"
write_fake_curl_body 'exit 7'
run_case "network unreachable" 1

echo "7. SONAR_TOKEN absent (no env, no local file, no terminal) -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 0 0
actual_exit=0
output="$(PATH="${FAKE_BIN_DIR}:${PATH}" SONAR_TOKEN_FILE="${FAKE_BIN_DIR}/.sonar-token-missing" env -u SONAR_TOKEN "${GATE_SCRIPT}" < /dev/null 2>&1)" || actual_exit=$?
if [[ "${actual_exit}" -eq 1 ]]; then
    echo "PASS: missing SONAR_TOKEN (exit 1)"
    PASS_COUNT=$((PASS_COUNT + 1))
else
    echo "FAIL: missing SONAR_TOKEN (expected exit 1, got ${actual_exit})"
    FAIL_COUNT=$((FAIL_COUNT + 1))
fi

echo "7b. SONAR_TOKEN absent from env but present in local .sonar-token file -> PASS"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 0 0
TOKEN_FILE_FOR_TEST="${FAKE_BIN_DIR}/.sonar-token-present"
printf 'fake-token-from-local-file\n' > "${TOKEN_FILE_FOR_TEST}"
actual_exit=0
output="$(PATH="${FAKE_BIN_DIR}:${PATH}" SONAR_TOKEN_FILE="${TOKEN_FILE_FOR_TEST}" env -u SONAR_TOKEN "${GATE_SCRIPT}" < /dev/null 2>&1)" || actual_exit=$?
if [[ "${actual_exit}" -eq 0 ]]; then
    echo "PASS: token loaded from local file (exit 0)"
    PASS_COUNT=$((PASS_COUNT + 1))
else
    echo "FAIL: token loaded from local file (expected exit 0, got ${actual_exit})"
    echo "--- output ---"; echo "${output}"; echo "--------------"
    FAIL_COUNT=$((FAIL_COUNT + 1))
fi
rm -f "${TOKEN_FILE_FOR_TEST}"

# The interactive prompt-and-save path (no env token, no local file, but a
# real terminal attached) is deliberately NOT exercised here — it needs an
# actual TTY to drive `read -s`, which this non-interactive test harness
# doesn't have. Verify it manually: `mv .sonar-token /tmp/ 2>/dev/null;
# unset SONAR_TOKEN; ./scripts/check-sonar-release.sh` from a real
# terminal, confirm it prompts, writes .sonar-token (mode 600), and that a
# second run reuses it silently.

echo "8. Invalid authentication -> BLOCK"
write_fake_curl_body '
out_file=""
args=("$@")
for ((i=0; i<${#args[@]}; i++)); do
    if [[ "${args[i]}" == "-o" ]]; then out_file="${args[i+1]}"; fi
done
printf "{}" > "${out_file}"
echo -n "401"
'
run_case "invalid authentication" 1

echo "9. Invalid JSON response -> BLOCK"
write_fake_curl_body '
out_file=""
args=("$@")
for ((i=0; i<${#args[@]}; i++)); do
    if [[ "${args[i]}" == "-o" ]]; then out_file="${args[i+1]}"; fi
done
printf "not json" > "${out_file}"
echo -n "200"
'
run_case "invalid JSON" 1

echo "10. No analysis found for this exact commit -> BLOCK"
write_default_fake_curl "0000000000000000000000000000000000dead" "OK" 0 0 0 0
run_case "analysis commit mismatch" 1

# ---------------------------------------------------------------
# Pull request mode (issue #1768): the same questions, asked of a pull
# request's own analysis. The point is that a pull request is refused for what
# a release would refuse it for, not only for the Quality Gate.
# ---------------------------------------------------------------
export SONAR_PULL_REQUEST=1760

echo "11. Pull request mode, nothing found, analysis is for another commit -> PASS"
# A pull request is analysed at its head and CI checks out a merge commit, so
# the revision cannot be compared with HEAD.
write_default_fake_curl "0000000000000000000000000000000000dead" "OK" 0 0 0 0
run_case "pull request: no revision check" 0

echo "11b. Pull request mode, a blocking finding -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 "$(issue_json '[]' "${MAINT_LOW}")"
run_case "pull request: blocking issue" 1

echo "11c. Pull request mode, the exempt finding -> PASS"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 1 "$(issue_json "${CONVENTION}" "${MAINT_LOW}")"
run_case "pull request: exempt issue" 0

echo "11d. Pull request mode, an unreviewed hotspot -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 1 0 0
run_case "pull request: unreviewed hotspot" 1

echo "11e. Pull request mode, a failing Quality Gate -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "ERROR" 0 0 0 0
run_case "pull request: quality gate" 1

echo "11f. Pull request mode asks about the pull request, never the branch"
URL_LOG="${FAKE_BIN_DIR}/urls.log"
: > "${URL_LOG}"
write_fake_curl_body '
out_file=""
args=("$@")
for ((i=0; i<${#args[@]}; i++)); do [[ "${args[i]}" == "-o" ]] && out_file="${args[i+1]}"; done
echo "${args[${#args[@]}-1]}" >> "'"${URL_LOG}"'"
case "${args[${#args[@]}-1]}" in
    */qualitygates/project_status*) printf "{\"projectStatus\":{\"status\":\"OK\"}}" > "${out_file}" ;;
    */hotspots/search*) printf "{\"paging\":{\"total\":0},\"hotspots\":[]}" > "${out_file}" ;;
    *) printf "{\"paging\":{\"total\":0},\"issues\":[]}" > "${out_file}" ;;
esac
echo -n "200"
'
run_case "pull request: queries recorded" 0
if [[ "$(wc -l < "${URL_LOG}")" -ge 4 ]] && ! grep -q "branch=" "${URL_LOG}" && [[ "$(grep -c "pullRequest=1760" "${URL_LOG}")" -eq "$(wc -l < "${URL_LOG}")" ]]; then
    echo "PASS: every query names pullRequest=1760 and none names a branch"
    PASS_COUNT=$((PASS_COUNT + 1))
else
    echo "FAIL: a query was not scoped to the pull request:"
    cat "${URL_LOG}"
    FAIL_COUNT=$((FAIL_COUNT + 1))
fi

echo "11g. A pull request number that is not a number -> BLOCK"
write_default_fake_curl "${HEAD_SHA}" "OK" 0 0 0 0
SONAR_PULL_REQUEST="1760;rm" run_case "pull request: not a number" 1

unset SONAR_PULL_REQUEST

echo "12. Back on a branch, the pull request variable gone -> the commit is checked again"
write_default_fake_curl "0000000000000000000000000000000000dead" "OK" 0 0 0 0
run_case "branch mode still compares the commit" 1

echo
echo "Results: ${PASS_COUNT} passed, ${FAIL_COUNT} failed."
[[ "${FAIL_COUNT}" -eq 0 ]]
