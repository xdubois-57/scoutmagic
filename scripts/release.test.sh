#!/usr/bin/env bash
# Tests for scripts/release.sh's own logic, the way
# scripts/check-sonar-release.test.sh covers the Sonar gate's — mocked,
# no network, no release, nothing published.
#
# Four things are pinned here, and the first two are things that went
# wrong for real rather than things that looked fragile.
#
# 1. THE VERSION ARITHMETIC. `git describe --tags --abbrev=0` returns the
#    newest tag, and this repository carries moving ones the dev channel
#    republishes (`dev-latest`, `dev-build`). Reading one of those as "the
#    current version" produced "dev-latest..1", which was written to
#    VERSION, committed and PUSHED to main before anything checked it —
#    the run only died afterwards, on an invalid tag name.
#
# 2. THE REFUSAL. run_gate() stops the release at the first gate that
#    refuses, and must run its gate function under `set +e`, because
#    several gate functions are written for errexit being off and say so
#    in their own comments — check_sonar_gate's `|| exit 1` only makes
#    sense that way. A gate whose refusal did not stop the script would
#    let the next one commit and tag.
#
# 3. WHAT THIS SCRIPT NO LONGER RUNS. PHPUnit, the browser suite and the
#    dynamic scan moved to the runner (see the script's own header), and
#    the value of that move is entirely in them not being here: a copy
#    left behind would be the untrustworthy verdict again, on one engine,
#    proving nothing the pack can show. So their absence is asserted
#    rather than assumed.
#
# 4. THE RUNNER PATH (--on-runner, --gates-only), which is how a release
#    is cut from somewhere that cannot run this script — a Claude Code
#    cloud session. Its two differences from a person's machine are both
#    about the workflow token: it cannot push VERSION to main, and a tag
#    it pushes starts no workflow. Getting either wrong fails late and
#    badly — every gate green, then a refused push; or a tag pushed and a
#    wait that times out on a workflow that never started.

set -uo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RELEASE_SH="${REPO_ROOT}/scripts/release.sh"
FAILURES=0

ok() {
    local message="$1"
    echo "  ok   — ${message}"
    return 0
}

fail() {
    local message="$1"
    echo "  FAIL — ${message}" >&2
    FAILURES=$((FAILURES + 1))
    return 0
}

# ---------------------------------------------------------------
# 1. Version arithmetic
# ---------------------------------------------------------------
echo "Version arithmetic:"

# The same --match the script uses, applied to a scratch repository whose
# tags deliberately include the moving ones.
scratch="$(mktemp -d)"
(
    cd "${scratch}" || exit 1
    git init -q .
    git -c user.email=t@test.invalid -c user.name=T commit -q --allow-empty -m one
    git tag v1.0.38
    git -c user.email=t@test.invalid -c user.name=T commit -q --allow-empty -m two
    git tag dev-build
    git tag dev-latest
) > /dev/null 2>&1

described="$(cd "${scratch}" && git describe --tags --abbrev=0 --match 'v[0-9]*.[0-9]*.[0-9]*' 2>/dev/null)"
if [[ "${described}" == "v1.0.38" ]]; then
    ok "the moving dev tags are ignored (got ${described})"
else
    fail "expected v1.0.38 from --match, got '${described}'"
fi

unmatched="$(cd "${scratch}" && git describe --tags --abbrev=0 2>/dev/null)"
if [[ "${unmatched}" != "v1.0.38" ]]; then
    ok "and without --match it really would have read '${unmatched}' — the bug this pins"
else
    fail "the scratch repository does not reproduce the original hazard"
fi
rm -rf "${scratch}"

# The guard that stands between the arithmetic and the first side effect.
guard_rejects() {
    local candidate="$1"
    [[ "${candidate}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && return 1
    return 0
}
for bad in "dev-latest..1" "v1.0.39" "1.0" "" "1.0.39-rc1"; do
    if guard_rejects "${bad}"; then
        ok "guard refuses '${bad}'"
    else
        fail "guard accepted '${bad}'"
    fi
done
if guard_rejects "1.0.39"; then
    fail "guard refused a valid version"
else
    ok "guard accepts 1.0.39"
fi

if grep -q "match 'v\[0-9\]\*\.\[0-9\]\*\.\[0-9\]\*'" "${RELEASE_SH}"; then
    ok "release.sh restricts git describe to release tags"
else
    fail "release.sh no longer restricts git describe to release tags"
fi

# ---------------------------------------------------------------
# 2. Gate execution
# ---------------------------------------------------------------
echo "Gate execution:"

GATE_TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${GATE_TMP_DIR}"' EXIT
GATE_KEYS=(); GATE_LABELS=()
# run_gate reads these two; a real run declares them near the top of the script.
GATES_ONLY=0
GATE_REFUSALS=()

# The real function, lifted out of the script under test rather than
# copied into it — a reimplementation here would pin nothing.
eval "$(sed -n '/^run_gate() {/,/^}/p' "${RELEASE_SH}")"

passing_gate() {
    echo "verified" > "${GATE_REPORT_FILE}"
    return 0
}

# `return 1`, not `exit 1`: run_gate runs a gate as `( set +e; "$func"; exit $? )`,
# so the two are the same refusal — and a return is what a real gate does.
refusing_gate() {
    echo "the reason nobody should have to guess" >&2
    return 1
}

# The point of this one: under `set +e` a failing command does NOT end the
# function, so the line after it still runs and the gate still succeeds.
errexit_gate() {
    false
    echo "reached" > "${GATE_REPORT_FILE}"
    return 0
}

if ( run_gate p "Pass" passing_gate ) > /dev/null 2>&1; then
    ok "a passing gate lets the release continue"
else
    fail "a passing gate stopped the release"
fi
if [[ "$(cat "${GATE_TMP_DIR}/p.report" 2>/dev/null)" == "verified" ]]; then
    ok "and its report reaches the release notes"
else
    fail "the passing gate's report was not written"
fi

output="$( ( run_gate f "Refuse" refusing_gate; echo "CONTINUED" ) 2>&1 )"
if grep -q "CONTINUED" <<< "${output}"; then
    fail "a refusing gate did NOT stop the release — the next gate would commit and tag"
else
    ok "a refusing gate stops the release"
fi
if grep -q "blocked by the Refuse gate" <<< "${output}" && grep -q "nobody should have to guess" <<< "${output}"; then
    ok "and it prints the gate's own reason, not just a status"
else
    fail "the refusal did not surface the gate's own output"
fi

# A rehearsal (--gates-only) goes on after a refusal and remembers it, so every
# refusal can be listed together (issue #1768). Not in a subshell: the point is
# what run_gate leaves behind in the shell that called it.
GATES_ONLY=1; GATE_REFUSALS=()
run_gate f1 "First refuser" refusing_gate > /dev/null 2>&1; first_status=$?
run_gate p2 "Passer" passing_gate > /dev/null 2>&1
run_gate f2 "Second refuser" refusing_gate > /dev/null 2>&1; second_status=$?
if [[ "${first_status}" -eq 0 && "${second_status}" -eq 0 && "${#GATE_REFUSALS[@]}" -eq 2 \
    && "${GATE_REFUSALS[0]}" == "First refuser" && "${GATE_REFUSALS[1]}" == "Second refuser" ]]; then
    ok "in a rehearsal a refusing gate does not end the run, and both refusals are remembered by name"
else
    fail "a rehearsal did not collect its refusals (statuses ${first_status}/${second_status}, refusals: ${GATE_REFUSALS[*]:-none})"
fi
output="$( { run_gate f3 "Third refuser" refusing_gate; } 2>&1 )"
if grep -q "nobody should have to guess" <<< "${output}" && grep -q "goes on, and lists every refusal at the end" <<< "${output}"; then
    ok "and the refusing gate's own reason is still printed in the rehearsal"
else
    fail "a rehearsal swallowed the refusing gate's reason: ${output}"
fi
GATES_ONLY=0; GATE_REFUSALS=()

# The end of the gates, lifted out of the script: refusals listed together, exit 1.
end_of_gates="$(sed -n '/^if \[\[ "\${#GATE_REFUSALS\[@\]}" -gt 0 \]\]; then$/,/^fi$/p' "${RELEASE_SH}")"
if [[ -n "${end_of_gates}" ]]; then
    GATE_REFUSALS=("Security" "SonarQube Cloud")
    output="$( ( eval "${end_of_gates}" ) 2>&1 )"; status=$?
    if [[ "${status}" -eq 1 ]] && grep -q "2 gate(s) refused: Security, SonarQube Cloud" <<< "${output}" && grep -q "Nothing was committed" <<< "${output}"; then
        ok "after the last gate, every refusal is listed together and the rehearsal exits 1"
    else
        fail "the closing check did not list both refusals and exit 1 (exit ${status}): ${output}"
    fi
    GATE_REFUSALS=()
    output="$( ( eval "${end_of_gates}"; echo CONTINUED ) 2>&1 )"
    if grep -q "CONTINUED" <<< "${output}"; then
        ok "and with no refusal it lets the run go on"
    else
        fail "the closing check stopped a run with no refusal: ${output}"
    fi
else
    fail "the closing check of the gates was not found in release.sh"
fi

if ( run_gate e "Errexit" errexit_gate ) > /dev/null 2>&1; then
    ok "the gate function runs under set +e, as the script runs it"
else
    fail "errexit is on inside run_gate — gate functions written for set +e will abort early"
fi

# The external sources gate (issue #355) refuses on the checker's exit
# code. The real function is lifted out of the script, and `php` is
# replaced by a function answering what the checker would: 1 on a
# divergence, 0 when everything conforms. No page is fetched.
eval "$(sed -n '/^check_sources_gate() {/,/^}/p' "${RELEASE_SH}")"

php() { echo "[DIVERGENT] federal-fees"; return 1; }
if ( run_gate s1 "External sources" check_sources_gate ) > /dev/null 2>&1; then
    fail "a divergence in the external sources did NOT stop the release"
else
    ok "a divergence in the external sources stops the release"
fi

php() { return 0; }
if ( run_gate s2 "External sources" check_sources_gate ) > /dev/null 2>&1 \
    && grep -q '^vérifié' "${GATE_TMP_DIR}/s2.report" 2>/dev/null; then
    ok "conforming external sources pass, and say so in the release notes"
else
    fail "conforming external sources did not pass the gate, or wrote no report"
fi
# Issue #760: the gate asks a source that did not answer a second time, so
# a host answering one request in three does not stop a release.
php() { printf '%s\n' "$*" > "${GATE_TMP_DIR}/php-args"; return 0; }
( run_gate s3 "External sources" check_sources_gate ) > /dev/null 2>&1
if grep -q -- '--retry-unreachable' "${GATE_TMP_DIR}/php-args" 2>/dev/null; then
    ok "the external sources gate allows a second request to an unanswered source"
else
    fail "the external sources gate does not pass --retry-unreachable to the checker"
fi
unset -f php

# The dependency age gate (issue #841) warns and never refuses on what it
# finds: the checker exits 0 whatever the dates, so a 0 must pass the gate
# and hand the checker a place for the notes' table; only the checker's own
# failure (1 — a lock file it cannot read) stops the release.
eval "$(sed -n '/^check_dependency_age_gate() {/,/^}/p' "${RELEASE_SH}")"

php() { printf '%s\n' "$*" > "${GATE_TMP_DIR}/php-age-args"; return 0; }
if ( run_gate a1 "Dependency age" check_dependency_age_gate ) > /dev/null 2>&1; then
    ok "the dependency age gate passes whatever the dates say (a warning, issue #841)"
else
    fail "the dependency age gate stopped a release on a checker that exited 0"
fi
if grep -q -- "--markdown ${GATE_TMP_DIR}/dependency_age.md" "${GATE_TMP_DIR}/php-age-args" 2>/dev/null; then
    ok "and it asks the checker for the table the notes append"
else
    fail "the dependency age gate does not pass --markdown to the checker — the notes would have no dated table"
fi

php() { echo "check-dependency-age: missing composer.lock" >&2; return 1; }
if ( run_gate a2 "Dependency age" check_dependency_age_gate ) > /dev/null 2>&1; then
    fail "the dependency age gate passed although the checker itself failed"
else
    ok "the checker's own failure (an unreadable lock file) stops the release"
fi
unset -f php

# The deployment gate against a development build (issue #1919). The site
# stops answering « matches » past a few questions an hour, and a silence
# must read neither as « up to date » nor as « behind ».
eval "$(sed -n '/^check_deployment_gate() {/,/^}/p' "${RELEASE_SH}")"
deployment_gate_against() {
    local answer="$1"
    (
        PRODUCTION_URL="https://site.test.invalid"
        CURRENT="1.0.0"
        GATE_REPORT_FILE="${GATE_TMP_DIR}/deployment.report"
        curl() {
            local url="${*: -1}"
            case "${url}" in
                *"?commit="*) echo "${answer}" ;;
                */api/version) echo '{"version":"dev"}' ;;
                *) printf 'accueil\n200' ;;
            esac
            return 0
        }
        check_deployment_gate
    ) 2>&1
    return $?
}
if deployment_gate_against '{"version":"dev","matches":true}' > /dev/null; then
    ok "the deployment gate passes when the site confirms the commit"
else
    fail "the deployment gate refuses a site that confirms the commit"
fi
if said="$(deployment_gate_against '{"version":"dev","matches":false}')"; then
    fail "the deployment gate passed although the site is on another commit"
elif [[ "${said}" == *"not yet on local HEAD"* ]]; then
    ok "it stops when the site is on another commit"
else
    fail "it stops on another commit without saying so: ${said}"
fi
if said="$(deployment_gate_against '{"version":"dev"}')"; then
    fail "the deployment gate passed although the site did not answer"
elif [[ "${said}" == *"questions an hour per address"* ]]; then
    ok "and says the hourly limit apart when the site answers nothing"
else
    fail "a site past its hourly limit reads as one that is behind: ${said}"
fi

# The order is the documented one, and it is the order of the file.
expected_order="deployment ci security dependency dependency_age deprecated_api sonar sources"
# [[:space:]], not \s: BSD grep — the one a macOS releaser runs, and this
# script is written for the same machine scripts/release.sh caffeinates —
# does not know \s in an ERE. It would match nothing, actual_order would be
# empty, and this would report a gate-order failure that is not one.
# [a-z_]+, not [a-z]+: the gate keys are not all single words. `[a-z]+`
# truncated `run_gate deprecated_api` to `deprecated` and reported a gate
# order that no line of release.sh contains — a failure message naming the
# wrong defect, which is worse than none.
actual_order="$(grep -oE '^[[:space:]]*run_gate [a-z_]+' "${RELEASE_SH}" | awk '{print $2}' | tr '\n' ' ' | sed 's/ $//')"
if [[ "${actual_order}" == "${expected_order}" ]]; then
    ok "the eight gates run in the documented order (${actual_order})"
else
    fail "gate order is '${actual_order}', expected '${expected_order}'"
fi

# ---------------------------------------------------------------
# 3. The long gates are gone, and stay gone
# ---------------------------------------------------------------
echo "What the script no longer runs:"

# Comments stripped first: the script's header explains at length what it
# used to run and why that moved, and a grep that could not tell the
# explanation from a call would forbid writing the explanation down.
CODE_ONLY="$(mktemp)"
grep -v '^[[:space:]]*#' "${RELEASE_SH}" > "${CODE_ONLY}"

for forbidden in "vendor/bin/phpunit" "npm run e2e" "npm run test:coverage" "scripts/dast.sh" "vendor/bin/phpstan"; do
    if grep -qF -- "${forbidden}" "${CODE_ONLY}"; then
        fail "release.sh runs '${forbidden}' again — that verdict belongs on the runner, where both engines and the evidence pack are"
    else
        ok "does not run '${forbidden}' itself"
    fi
done

rm -f "${CODE_ONLY}"

# What replaces them: the verdict GitHub reached on the released commit.
if grep -q 'check-runs?check_name=' "${RELEASE_SH}" && grep -q 'CI_VERDICT_CHECK' "${RELEASE_SH}"; then
    ok "reads the CI verdict for the commit being released instead"
else
    fail "nothing reads the CI verdict — a release could be cut on a commit nothing has judged"
fi

if grep -q 'git status --porcelain' "${RELEASE_SH}"; then
    ok "and refuses a dirty tree, which that verdict would not describe"
else
    fail "a dirty working tree is no longer refused — the artifact would ship untested files"
fi

# ---------------------------------------------------------------
# 4. On a runner, and gates only
# ---------------------------------------------------------------
echo "On a runner (--on-runner) and rehearsals (--gates-only):"

# The REAL script, run in a scratch repository with a bare remote beside
# it and a `gh` that only records what it was asked. Every gate is
# skipped: each one is covered above or in its own test, and what is
# pinned here is what happens AROUND them — before the first, and after
# the last.
ALL_SKIPS=(--skip-deployment-check --skip-ci-gate --skip-security-gate
    --skip-dependency-check --skip-dependency-age-gate
    --skip-deprecated-api-gate --skip-sonar-gate --skip-sources-gate)

runner_scratch="$(mktemp -d)"
mkdir -p "${runner_scratch}/bin" "${runner_scratch}/repo"
git init -q --bare "${runner_scratch}/remote.git"
cat > "${runner_scratch}/bin/gh" <<'GH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${GH_CALLS}"
# The dispatch is refused on purpose: the script must then stop, and
# stopping there is what keeps this test from building an artifact.
[[ "$1 $2" == "workflow run" ]] && exit 1
exit 0
GH
chmod +x "${runner_scratch}/bin/gh"
# No caffeinate on this PATH's front: the script re-executes itself under
# it on macOS, which changes nothing here but is not what is being tested.
export SCOUTMAGIC_RELEASE_AWAKE=1
export GH_CALLS="${runner_scratch}/gh-calls"
: > "${GH_CALLS}"
(
    cd "${runner_scratch}/repo" || exit 1
    git init -q .
    git config user.email t@test.invalid
    git config user.name T
    git remote add origin "${runner_scratch}/remote.git"
    echo "1.0.38" > VERSION
    git add VERSION
    git commit -q -m one
    git tag v1.0.38
) > /dev/null 2>&1

run_release() {
    ( cd "${runner_scratch}/repo" && PATH="${runner_scratch}/bin:${PATH}" "${RELEASE_SH}" "$@" ) 2>&1
    return $?
}

# VERSION still reads the previous release: on a runner the bump cannot be
# pushed, so the refusal must come before any gate has run.
output="$(run_release --on-runner)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "VERSION reads '1.0.38'" <<< "${output}" && grep -q "release 1.0.39" <<< "${output}"; then
    ok "on a runner, a VERSION that was not bumped by a pull request refuses the release"
else
    fail "on a runner, an unbumped VERSION was not refused (exit ${status}): ${output}"
fi
if grep -q -- "── " <<< "${output}" || grep -q "skip-" <<< "${output}"; then
    fail "the unbumped VERSION was only noticed after a gate had started"
else
    ok "and it is refused before the first gate, not at a push an hour later"
fi

# --gates-only commits nothing, so it is not asked for a bumped VERSION —
# and it must leave nothing behind, on either side.
output="$(run_release --on-runner --gates-only "${ALL_SKIPS[@]}")"; status=$?
if [[ "${status}" -eq 0 ]] && grep -q "## Vérifications effectuées pour cette release" <<< "${output}" && grep -q -- "--gates-only: stopping here" <<< "${output}"; then
    ok "--gates-only prints the gates' report and stops with success"
else
    fail "--gates-only did not end on the gates' report (exit ${status}): ${output}"
fi
if grep -q "Sources externes" <<< "${output}" && grep -q "Déploiement" <<< "${output}"; then
    ok "and the report carries a line per gate, first to last"
else
    fail "the --gates-only report is missing gates: ${output}"
fi
left_behind="$(cd "${runner_scratch}/repo" && git tag --list 'v1.0.39'; git -C "${runner_scratch}/remote.git" tag --list; cd "${runner_scratch}/repo" && git status --porcelain; ls release-*.zip 2>/dev/null)"
if [[ -z "${left_behind}" && "$(cat "${runner_scratch}/repo/VERSION")" == "1.0.38" && ! -s "${GH_CALLS}" ]]; then
    ok "--gates-only leaves no tag, no VERSION change, no artifact, and asks GitHub for nothing"
else
    fail "--gates-only left something behind: '${left_behind}' VERSION=$(cat "${runner_scratch}/repo/VERSION") gh=$(cat "${GH_CALLS}")"
fi

# The bump merged, as a pull request would have: the release goes ahead,
# pushes the tag, and — because that push starts nothing under a workflow
# token — dispatches the Release workflow on it.
(
    cd "${runner_scratch}/repo" || exit 1
    echo "1.0.39" > VERSION
    git commit -q -am bump
) > /dev/null 2>&1
output="$(run_release --on-runner "${ALL_SKIPS[@]}")"; status=$?
if [[ -n "$(git -C "${runner_scratch}/remote.git" tag --list 'v1.0.39')" ]]; then
    ok "with VERSION already bumped, the tag is pushed"
else
    fail "the tag never reached the remote (exit ${status}): ${output}"
fi
if grep -qx "workflow run release.yml --ref v1.0.39" "${GH_CALLS}"; then
    ok "and the Release workflow is dispatched on that tag — a tag pushed by a workflow token starts nothing"
else
    fail "on a runner the Release workflow was not dispatched on the tag; gh was asked: $(cat "${GH_CALLS}")"
fi
if [[ "${status}" -ne 0 ]] && grep -q "could not start the Release workflow on v1.0.39" <<< "${output}"; then
    ok "a refused dispatch stops the release and says the tag points at nothing"
else
    fail "a refused dispatch did not stop the release (exit ${status}): ${output}"
fi
if [[ "$(git -C "${runner_scratch}/repo" rev-list --count HEAD)" == "2" ]]; then
    ok "and no VERSION commit was made by the script itself"
else
    fail "the script committed on a runner, where it cannot push to main"
fi

# Without --on-runner nothing is dispatched: a person's tag push starts the
# workflow by itself, and a second run for the same tag would be refused
# by release.yml as a Release that already exists.
if [[ "$(grep -c 'gh workflow run' "${RELEASE_SH}")" == "1" ]] \
    && awk '/^if \[\[ "\$\{ON_RUNNER\}" -eq 1 \]\]; then$/{inside=1} inside && /gh workflow run release.yml --ref "\$\{TAG\}"/{found=1} /^fi$/{inside=0} END{exit !found}' "${RELEASE_SH}"; then
    ok "the dispatch exists once, and only under --on-runner"
else
    fail "release.sh dispatches the Release workflow outside --on-runner — a local release would start it twice"
fi

unset SCOUTMAGIC_RELEASE_AWAKE GH_CALLS
rm -rf "${runner_scratch}"

# ---------------------------------------------------------------
# 5. The two things a release no longer waits for
# ---------------------------------------------------------------
# (a) A newer dependency published less than DEPENDENCY_GRACE_HOURS ago does
#     not refuse the freshness gate; an older one, one with no readable date,
#     and a smaller window all do.
# (b) The CI gate reads the PARENT's verdict when the commit being released
#     changes VERSION and nothing else, and HEAD's own otherwise.
# Both are the real functions lifted out of the script; composer, gh and the
# network are replaced.
echo ""
echo "Freshness grace window and the VERSION-only commit:"

grace_scratch="$(mktemp -d)"
trap 'rm -rf "${GATE_TMP_DIR}" "${grace_scratch}"' EXIT

# The variables as the script declares them, not a copy: the default window
# and the list the gate fills.
eval "$(grep -E '^(DEPENDENCY_GRACE_HOURS=|TOLERATED_UPDATES=)' "${RELEASE_SH}")"
eval "$(sed -n '/^release_age_seconds() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^release_is_within_grace() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^release_age_label() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^only_young_versions_above() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^check_vendored_asset_freshness() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^check_fetched_asset_freshness() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^npm_document_versions() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^check_dependency_freshness_gate() {/,/^}/p' "${RELEASE_SH}")"
eval "$(sed -n '/^check_ci_gate() {/,/^}/p' "${RELEASE_SH}")"

if [[ "$(sed -n 's/^DEPENDENCY_GRACE_HOURS="\${DEPENDENCY_GRACE_HOURS:-\([0-9]*\)}"$/\1/p' "${RELEASE_SH}")" == "24" ]]; then
    ok "the window is 24 hours by default"
else
    fail "release.sh does not default DEPENDENCY_GRACE_HOURS to 24"
fi

iso_hours_ago() { local hours="$1"; php -r 'echo gmdate("c", time() - (int) round((float) $argv[1] * 3600));' "${hours}"; }

# Vendored libraries: five files with a banner, so the gate reads real ones.
vendor_dir="${grace_scratch}/vendor-tree"
mkdir -p "${vendor_dir}/public/assets/vendor"/{bootstrap/js,bootstrap-icons,chartjs,leaflet,html5-qrcode}
echo "/*! Bootstrap v5.3.0 */"      > "${vendor_dir}/public/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"
echo "/*! Bootstrap Icons v1.0.0 */" > "${vendor_dir}/public/assets/vendor/bootstrap-icons/bootstrap-icons.min.css"
echo "/*! Chart.js v4.0.0 */"        > "${vendor_dir}/public/assets/vendor/chartjs/chart.umd.min.js"
echo "/*! Leaflet 1.0.0 */"          > "${vendor_dir}/public/assets/vendor/leaflet/leaflet.js"
echo "/*! html5-qrcode v2.0.0 */"    > "${vendor_dir}/public/assets/vendor/html5-qrcode/html5-qrcode.min.js"
# MuPDF.js is downloaded, not committed: the gate reads its pin from the
# two npm files and its upstream from the registry document below.
MUPDF_INTEGRITY="sha512-pinned"
write_mupdf_pin() {
    # $1 = what package.json asks for, $2 = resolved URL, $3 = integrity
    printf '{"dependencies":{"mupdf":"%s"}}\n' "$1" > "${vendor_dir}/package.json"
    printf '{"packages":{"node_modules/mupdf":{"version":"1.28.6","resolved":"%s","integrity":"%s"}}}\n' "$2" "$3" \
        > "${vendor_dir}/package-lock.json"
}
write_mupdf_pin 1.28.6 "https://registry.npmjs.org/mupdf/-/mupdf-1.28.6.tgz" "${MUPDF_INTEGRITY}"
# $1 = latest, $2 = its date, $3 = the integrity the registry lists for 1.28.6,
# $4 = an extra "version": "date" pair or nothing.
# The publication date of a version old enough for every grace period.
MUPDF_LONG_AGO="2020-01-01T00:00:00Z"

mupdf_registry() {
    NPM_DOCUMENT_MUPDF="{\"dist-tags\":{\"latest\":\"$1\"},\"versions\":{\"1.28.6\":{\"dist\":{\"integrity\":\"$3\"}}},\"time\":{\"created\":\"${MUPDF_LONG_AGO}\",\"modified\":\"$2\",\"1.28.6\":\"${MUPDF_LONG_AGO}\",${4:+$4,}\"$1\":\"$2\"}}"
}
mupdf_registry 1.28.6 "${MUPDF_LONG_AGO}" "${MUPDF_INTEGRITY}"
ADVISORIES_MUPDF="0"

COMPOSER_ANSWER='{"installed":[]}'
VENDOR_LATEST_BOOTSTRAP="v5.3.0"
VENDOR_PUBLISHED_BOOTSTRAP="2020-01-01T00:00:00Z"
# The three network reads the gate makes beyond `composer outdated` and the
# latest release: the full release lists and the advisory count. Replaced here,
# the real only_young_versions_above judges what they return.
PACKAGIST_ANSWER=""
GH_RELEASES_BOOTSTRAP=""
ADVISORIES_BOOTSTRAP="0"
composer() { printf '%s\n' "${COMPOSER_ANSWER}"; }
packagist_versions() { printf '%b' "${PACKAGIST_ANSWER}"; }
github_release_versions() { local repo="$1"; if [[ "${repo}" == "twbs/bootstrap" ]]; then printf '%b' "${GH_RELEASES_BOOTSTRAP}"; fi; }
vendored_advisory_count() {
    local package="$1"
    case "${package}" in
        bootstrap) echo "${ADVISORIES_BOOTSTRAP}" ;;
        mupdf) echo "${ADVISORIES_MUPDF}" ;;
        *) echo 0 ;;
    esac
}
npm_registry_document() { local package="$1"; [[ "${package}" == "mupdf" ]] && printf '%s' "${NPM_DOCUMENT_MUPDF}"; }
gh() {
    local endpoint="$2"
    case "${endpoint}" in
        repos/twbs/bootstrap/releases/latest) printf '%s\t%s\n' "${VENDOR_LATEST_BOOTSTRAP}" "${VENDOR_PUBLISHED_BOOTSTRAP}" ;;
        repos/twbs/icons/releases/latest) printf 'v1.0.0\t2020-01-01T00:00:00Z\n' ;;
        repos/chartjs/Chart.js/releases/latest) printf 'v4.0.0\t2020-01-01T00:00:00Z\n' ;;
        repos/Leaflet/Leaflet/releases/latest) printf 'v1.0.0\t2020-01-01T00:00:00Z\n' ;;
        repos/mebjas/html5-qrcode/releases/latest) printf 'v2.0.0\t2020-01-01T00:00:00Z\n' ;;
        *) return 1 ;;
    esac
}

freshness() {
    # Runs the gate the way run_gate does: its own subshell, errexit off.
    ( cd "${vendor_dir}" && export GATE_REPORT_FILE="${grace_scratch}/fresh.report" && : > "${GATE_REPORT_FILE}" \
        && set +e && check_dependency_freshness_gate ) 2>&1
    return $?
}
composer_with() {
    # $1 = hours ago, $2 = date key present? (1/0)
    local hours_ago="$1" with_date="${2:-1}" when
    when="$(iso_hours_ago "${hours_ago}")"
    PACKAGIST_ANSWER="3.413.0\t${when}\n3.412.1\t2020-01-01T00:00:00Z\n"
    if [[ "${with_date}" == "1" ]]; then
        COMPOSER_ANSWER="{\"installed\":[{\"name\":\"aws/aws-sdk-php\",\"version\":\"3.412.1\",\"latest\":\"3.413.0\",\"latest-release-date\":\"${when}\"}]}"
    else
        COMPOSER_ANSWER='{"installed":[{"name":"aws/aws-sdk-php","version":"3.412.1","latest":"3.413.0"}]}'
    fi
}

COMPOSER_ANSWER='{"installed":[]}'
output="$(freshness)"; status=$?
if [[ "${status}" -eq 0 ]] && ! grep -q "sauf des versions" "${grace_scratch}/fresh.report"; then
    ok "nothing outdated passes, and the notes carry no mention of a tolerated version"
else
    fail "an up-to-date tree was not a plain pass (exit ${status}): ${output}"
fi

composer_with 5
output="$(freshness)"; status=$?
if [[ "${status}" -eq 0 ]] && grep -q "aws/aws-sdk-php 3.412.1 → 3.413.0" "${grace_scratch}/fresh.report" \
    && grep -q "moins de 24 h" "${grace_scratch}/fresh.report" && grep -q "il y a 5 h" "${grace_scratch}/fresh.report"; then
    ok "a newer Composer version published 5 hours ago does not refuse, and the notes name it with its age"
else
    fail "a 5-hour-old version was not tolerated and reported (exit ${status}): ${output} / $(cat "${grace_scratch}/fresh.report")"
fi

composer_with 30
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "Outdated direct Composer dependencies" <<< "${output}" && grep -q "aws/aws-sdk-php" <<< "${output}"; then
    ok "one published 30 hours ago refuses"
else
    fail "a 30-hour-old version did not refuse (exit ${status}): ${output}"
fi

composer_with 5 0
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]]; then
    ok "one with no release date refuses — unknown is not recent"
else
    fail "a version with no date was tolerated: ${output}"
fi

COMPOSER_ANSWER='{"installed":[{"name":"aws/aws-sdk-php","version":"3.412.1","latest":"3.413.0","latest-release-date":"not a date"}]}'
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]]; then
    ok "and so does one whose date cannot be read"
else
    fail "an unreadable date was tolerated: ${output}"
fi

composer_with 5
output="$(DEPENDENCY_GRACE_HOURS=1 freshness)"; status=$?
if [[ "${status}" -ne 0 ]]; then
    ok "the window is the variable's value, not a constant buried in the gate"
else
    fail "DEPENDENCY_GRACE_HOURS=1 still tolerated a 5-hour-old version: ${output}"
fi

# A young latest version does not excuse a package that also missed an older
# release: 3.412.2 is 40 hours old and was skipped.
composer_with 5
PACKAGIST_ANSWER="3.413.0\t$(iso_hours_ago 5)\n3.412.2\t$(iso_hours_ago 40)\n3.412.1\t2020-01-01T00:00:00Z\n"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "aws/aws-sdk-php" <<< "${output}"; then
    ok "a young release does not excuse a package that also missed an older one"
else
    fail "a package two releases behind, one of them old, was tolerated (exit ${status}): ${output}"
fi
PACKAGIST_ANSWER=""
composer_with 5
PACKAGIST_ANSWER=""
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]]; then
    ok "an unreadable release list refuses the tolerance — unknown is not recent"
else
    fail "an empty release list was tolerated: ${output}"
fi

# One tolerated package must not excuse another that is not.
PACKAGIST_ANSWER="1.0.1\t$(iso_hours_ago 2)\n1.0.0\t2020-01-01T00:00:00Z\n"
COMPOSER_ANSWER="{\"installed\":[{\"name\":\"a/young\",\"version\":\"1.0.0\",\"latest\":\"1.0.1\",\"latest-release-date\":\"$(iso_hours_ago 2)\"},{\"name\":\"b/old\",\"version\":\"1.0.0\",\"latest\":\"1.0.1\",\"latest-release-date\":\"$(iso_hours_ago 90)\"}]}"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "b/old" <<< "${output}" && grep -q "a/young" <<< "${output}"; then
    ok "a young version does not excuse an old one beside it, and both are said"
else
    fail "a young version excused an old one (exit ${status}): ${output}"
fi

COMPOSER_ANSWER='{"installed":[]}'
VENDOR_LATEST_BOOTSTRAP="v5.3.9"; VENDOR_PUBLISHED_BOOTSTRAP="$(iso_hours_ago 2)"
GH_RELEASES_BOOTSTRAP="v5.3.9\t$(iso_hours_ago 2)\nv5.3.0\t2020-01-01T00:00:00Z\n"
output="$(freshness)"; status=$?
if [[ "${status}" -eq 0 ]] && grep -q "Bootstrap 5.3.0 → 5.3.9" "${grace_scratch}/fresh.report"; then
    ok "a vendored library's newer release from 2 hours ago is tolerated the same way, and named"
else
    fail "a young vendored release was not tolerated (exit ${status}): ${output}"
fi
# Bootstrap 5.3.0 → 5.3.9 with 5.3.1 to 5.3.8 old: the missed ones count.
GH_RELEASES_BOOTSTRAP="v5.3.9\t$(iso_hours_ago 2)\nv5.3.8\t$(iso_hours_ago 90)\nv5.3.0\t2020-01-01T00:00:00Z\n"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "Outdated vendored dependency: Bootstrap" <<< "${output}"; then
    ok "a vendored library that also missed an older release is refused"
else
    fail "a vendored library several releases behind was tolerated (exit ${status}): ${output}"
fi
# A published advisory against the vendored version: no manifest audit sees it.
GH_RELEASES_BOOTSTRAP="v5.3.9\t$(iso_hours_ago 2)\nv5.3.0\t2020-01-01T00:00:00Z\n"
ADVISORIES_BOOTSTRAP="1"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "Outdated vendored dependency: Bootstrap" <<< "${output}"; then
    ok "a vendored version with a published advisory is refused inside the window"
else
    fail "a vendored version with an advisory was tolerated (exit ${status}): ${output}"
fi
ADVISORIES_BOOTSTRAP="0"
VENDOR_PUBLISHED_BOOTSTRAP="$(iso_hours_ago 40)"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "Outdated vendored dependency: Bootstrap" <<< "${output}"; then
    ok "and refuses once that release is 40 hours old"
else
    fail "a 40-hour-old vendored release did not refuse (exit ${status}): ${output}"
fi
VENDOR_PUBLISHED_BOOTSTRAP=""
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]]; then
    ok "and refuses when GitHub gives no publication date"
else
    fail "a vendored release with no date was tolerated: ${output}"
fi
VENDOR_PUBLISHED_BOOTSTRAP="2020-01-01T00:00:00Z"; VENDOR_LATEST_BOOTSTRAP="v5.3.0"; GH_RELEASES_BOOTSTRAP=""

# MuPDF.js: downloaded at build time, so its pin is package-lock.json and
# its upstream the npm registry — checked by the same rules, no exception.
output="$(freshness)"; status=$?
if [[ "${status}" -eq 0 ]] && grep -q "MuPDF.js" "${grace_scratch}/fresh.report"; then
    ok "MuPDF.js at the registry's latest passes, and the notes name it"
else
    fail "an up-to-date MuPDF.js pin did not pass (exit ${status}): ${output}"
fi
mupdf_registry 1.28.7 "$(iso_hours_ago 3)" "${MUPDF_INTEGRITY}"
output="$(freshness)"; status=$?
if [[ "${status}" -eq 0 ]] && grep -q "MuPDF.js 1.28.6 → 1.28.7" "${grace_scratch}/fresh.report"; then
    ok "a MuPDF.js release from 3 hours ago is tolerated and named, like any other"
else
    fail "a young MuPDF.js release was not tolerated (exit ${status}): ${output}"
fi
ADVISORIES_MUPDF="1"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "Outdated vendored dependency: MuPDF.js" <<< "${output}"; then
    ok "a MuPDF.js version with a published advisory is refused inside the window"
else
    fail "a MuPDF.js version with an advisory was tolerated (exit ${status}): ${output}"
fi
ADVISORIES_MUPDF="0"
mupdf_registry 1.28.8 "$(iso_hours_ago 3)" "${MUPDF_INTEGRITY}" "\"1.28.7\":\"$(iso_hours_ago 50)\""
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "MuPDF.js 1.28.6 → 1.28.8" <<< "${output}"; then
    ok "a MuPDF.js pin that also missed an older release is refused"
else
    fail "a MuPDF.js pin two releases behind was tolerated (exit ${status}): ${output}"
fi
mupdf_registry 1.28.7 "$(iso_hours_ago 40)" "${MUPDF_INTEGRITY}"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "Outdated vendored dependency: MuPDF.js" <<< "${output}"; then
    ok "and refuses once that release is 40 hours old"
else
    fail "a 40-hour-old MuPDF.js release did not refuse (exit ${status}): ${output}"
fi
mupdf_registry 1.28.6 "${MUPDF_LONG_AGO}" "sha512-something-else"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "is not the one the npm registry publishes" <<< "${output}"; then
    ok "a pinned integrity the registry does not publish is a hard error — JS and WASM come from that one tarball"
else
    fail "a pin with a foreign integrity passed (exit ${status}): ${output}"
fi
mupdf_registry 1.28.6 "${MUPDF_LONG_AGO}" "${MUPDF_INTEGRITY}"
write_mupdf_pin "^1.28.6" "https://registry.npmjs.org/mupdf/-/mupdf-1.28.6.tgz" "${MUPDF_INTEGRITY}"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "does not ask for exactly" <<< "${output}"; then
    ok "a version range in package.json is refused — no floating version"
else
    fail "a range was accepted (exit ${status}): ${output}"
fi
write_mupdf_pin 1.28.6 "https://mirror.example/mupdf-1.28.6.tgz" "${MUPDF_INTEGRITY}"
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "resolves mupdf to https://mirror.example" <<< "${output}"; then
    ok "a pin resolved anywhere but the registry is refused"
else
    fail "a pin resolved to a mirror passed (exit ${status}): ${output}"
fi
write_mupdf_pin 1.28.6 "https://registry.npmjs.org/mupdf/-/mupdf-1.28.6.tgz" "${MUPDF_INTEGRITY}"
NPM_DOCUMENT_MUPDF=""
output="$(freshness)"; status=$?
if [[ "${status}" -ne 0 ]]; then
    ok "a registry that does not answer refuses — the check could not run"
else
    fail "an empty registry answer passed: ${output}"
fi
mupdf_registry 1.28.6 "${MUPDF_LONG_AGO}" "${MUPDF_INTEGRITY}"
unset -f composer gh packagist_versions github_release_versions vendored_advisory_count npm_registry_document

# (b) CI gate on a scratch repository: commit A changes code, B changes
# VERSION alone, C changes VERSION and a file, plus a root commit.
ci_repo="${grace_scratch}/ci-repo"
mkdir -p "${ci_repo}"
(
    cd "${ci_repo}" || exit 1
    git init -q .
    git config user.email t@test.invalid
    git config user.name T
    echo "1.0.0" > VERSION; echo a > code.txt
    git add . && git commit -q -m root
    echo b >> code.txt && git commit -q -am code
    echo "1.0.1" > VERSION && git commit -q -am bump
) > /dev/null 2>&1
bump_sha="$(git -C "${ci_repo}" rev-parse HEAD)"
parent_sha="$(git -C "${ci_repo}" rev-parse HEAD^)"

# One "sha<TAB>answer" line per commit in a file, not an associative array:
# declare -A is Bash 4, and the releaser's macOS ships 3.2.
CI_ANSWERS="${grace_scratch}/ci-answers"
CI_CALLS="${grace_scratch}/ci-calls"
gh() {
    local sha answer command="$1" endpoint="$2"
    # Only the verdict reads count: the refusal message also asks `gh repo view`.
    [[ "${command}" == "api" ]] || return 1
    sha="$(sed -E 's#^repos/\{owner\}/\{repo\}/commits/([0-9a-f]+)/.*#\1#' <<< "${endpoint}")"
    echo "${sha}" >> "${CI_CALLS}"
    answer="$(awk -F '\t' -v k="${sha}" '$1 == k { print substr($0, length(k) + 2) }' "${CI_ANSWERS}" 2>/dev/null | head -1)"
    printf '%b\n' "${answer:-\t\t}"
}
ci_answers() {
    # ci_answers sha answer [sha answer ...]; no argument empties the table.
    : > "${CI_ANSWERS}"
    while [[ $# -ge 2 ]]; do printf '%s\t%s\n' "$1" "$2" >> "${CI_ANSWERS}"; shift 2; done
}
ci_gate() {
    : > "${CI_CALLS}"
    ( cd "${ci_repo}" && export GATE_REPORT_FILE="${grace_scratch}/ci.report" && : > "${GATE_REPORT_FILE}" \
        && CI_WAIT_ATTEMPTS=1 CI_WAIT_SECONDS=1 check_ci_gate ) 2>&1
    return $?
}

ci_answers "${parent_sha}" "completed\tsuccess\thttps://example.test/parent"
output="$(ci_gate)"; status=$?
if [[ "${status}" -eq 0 ]] && [[ "$(sort -u "${CI_CALLS}")" == "${parent_sha}" ]]; then
    ok "a commit that changes VERSION alone is judged on its parent's verdict, and only that one is read"
else
    fail "the VERSION-only commit was not judged on its parent (exit ${status}, asked: $(sort -u "${CI_CALLS}" | tr '\n' ' ')): ${output}"
fi
if grep -q "ne diffère de son parent que par VERSION" "${grace_scratch}/ci.report" && grep -q "${parent_sha:0:7}" "${grace_scratch}/ci.report" && grep -q "${bump_sha:0:7}" "${grace_scratch}/ci.report"; then
    ok "and the notes say whose verdict it was, with both commits named"
else
    fail "the report does not say the verdict was the parent's: $(cat "${grace_scratch}/ci.report")"
fi

ci_answers "${parent_sha}" "completed\tfailure\thttps://example.test/parent" "${bump_sha}" "completed\tsuccess\thttps://example.test/head"
output="$(ci_gate)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "concluded 'failure'" <<< "${output}"; then
    ok "a red parent refuses, even though HEAD's own run is green"
else
    fail "a red parent did not refuse (exit ${status}): ${output}"
fi

ci_answers
output="$(ci_gate)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "absent" <<< "${output}"; then
    ok "a parent with no verdict refuses — it waits, then says so, like any commit"
else
    fail "a parent with no verdict did not refuse (exit ${status}): ${output}"
fi

# VERSION plus another file: judged on HEAD, as before.
(
    cd "${ci_repo}" || exit 1
    echo "1.0.2" > VERSION; echo c >> code.txt && git commit -q -am "bump and code"
) > /dev/null 2>&1
mixed_sha="$(git -C "${ci_repo}" rev-parse HEAD)"
ci_answers "$(git -C "${ci_repo}" rev-parse HEAD^)" "completed\tsuccess\thttps://example.test/parent"
output="$(ci_gate)"; status=$?
if [[ "${status}" -ne 0 ]] && [[ "$(sort -u "${CI_CALLS}")" == "${mixed_sha}" ]]; then
    ok "VERSION plus another file is judged on HEAD itself, whatever the parent's verdict"
else
    fail "a commit touching VERSION and a second file borrowed its parent's verdict (exit ${status}): ${output}"
fi

# A root commit has no parent: judged on itself, without an error from git.
root_repo="${grace_scratch}/root-repo"
mkdir -p "${root_repo}"
( cd "${root_repo}" && git init -q . && git config user.email t@test.invalid && git config user.name T && echo 1.0.0 > VERSION && git add VERSION && git commit -q -m root ) > /dev/null 2>&1
root_sha="$(git -C "${root_repo}" rev-parse HEAD)"
ci_answers "${root_sha}" "completed\tsuccess\thttps://example.test/root"
: > "${CI_CALLS}"
output="$( ( cd "${root_repo}" && export GATE_REPORT_FILE="${grace_scratch}/root.report" && : > "${GATE_REPORT_FILE}" && CI_WAIT_ATTEMPTS=1 CI_WAIT_SECONDS=1 check_ci_gate ) 2>&1 )"; status=$?
if [[ "${status}" -eq 0 ]] && [[ "$(sort -u "${CI_CALLS}")" == "${root_sha}" ]]; then
    ok "a root commit is judged on itself"
else
    fail "a root commit was not judged on itself (exit ${status}): ${output}"
fi
unset -f gh

# ---------------------------------------------------------------
# 6. The verdict of the Release workflow survives a GitHub 504
# ---------------------------------------------------------------
echo ""
echo "Release workflow verdict:"

eval "$(sed -n '/^release_run_conclusion() {/,/^}/p' "${RELEASE_SH}")"
VERDICT_CALLS="${grace_scratch}/verdict-calls"
VERDICT_ANSWERS="${grace_scratch}/verdict-answers"
gh() {
    # Each call pops the next line of VERDICT_ANSWERS; "ERR" is a failed call (HTTP 504).
    local n answer
    n=$(($(wc -l < "${VERDICT_CALLS}") + 1))
    echo x >> "${VERDICT_CALLS}"
    answer="$(sed -n "${n}p" "${VERDICT_ANSWERS}")"
    [[ "${answer}" == "ERR" ]] && return 1
    printf '%b\n' "${answer}"
}
verdict() {
    : > "${VERDICT_CALLS}"
    printf '%b' "$1" > "${VERDICT_ANSWERS}"
    RELEASE_VERDICT_ATTEMPTS=4 RELEASE_VERDICT_SECONDS=0 release_run_conclusion run
}

result="$(verdict 'ERR\nin_progress\t\ncompleted\t\ncompleted\tsuccess\n')"
if [[ "${result}" == "success" ]] && [[ "$(wc -l < "${VERDICT_CALLS}")" -eq 4 ]]; then
    ok "a failed call, an unfinished run and a completed one with no conclusion yet are asked again, never read as a verdict"
else
    fail "the verdict was not retried through a 504 or an empty conclusion (got '${result}' after $(wc -l < "${VERDICT_CALLS}") calls)"
fi

result="$(verdict 'completed\tfailure\n')"
if [[ "${result}" == "failure" ]]; then
    ok "a run that really failed reports failure"
else
    fail "a red run was not reported as failure (got '${result}')"
fi

result="$(verdict 'ERR\nERR\nERR\nERR\n')"
if [[ -z "${result}" ]] && [[ "$(wc -l < "${VERDICT_CALLS}")" -eq 4 ]]; then
    ok "a run that stays unreadable gives no verdict after the whole budget, so nothing is published"
else
    fail "an unreadable run gave '${result}' after $(wc -l < "${VERDICT_CALLS}") calls"
fi
unset -f gh

# ---------------------------------------------------------------
# The MuPDF engine's advisories in the security gate (issue #1955). The
# script's own decisions — affected, fixed, settled by the register, a
# source that did not answer — are tested with simulated advisories by
# tests/Core/System/NativeAdvisoryCheckTest.php; what is pinned here is
# what the gate does with its three exits: only 0 lets the release on, and
# the sentence it printed is what the notes report.
# ---------------------------------------------------------------
echo ""
echo "MuPDF engine advisories in the security gate:"
eval "$(sed -n '/^check_security_gate() {/,/^}/p' "${RELEASE_SH}")"
security_scratch="$(mktemp -d)"
mkdir -p "${security_scratch}/node_modules"
composer() { return 0; }
npm() { return 0; }
gh() { return 0; }
NATIVE_EXIT=0
native_engine_advisories() {
    case "${NATIVE_EXIT}" in
        0) echo "moteur natif MuPDF 1.28.6 de MuPDF.js : 3 CVE examinées (NVD et suivi de sécurité Debian), aucune applicable." ;;
        1) echo "  CVE-2099-0001 — la NVD inclut cette version" >&2; return 1 ;;
        *) echo "check-native-advisories: NOT VERIFIED — the NVD did not answer" >&2; return 2 ;;
    esac
}
security() {
    ( cd "${security_scratch}" && export GATE_REPORT_FILE="${security_scratch}/security.report" && : > "${GATE_REPORT_FILE}" \
        && set +e && check_security_gate ) 2>&1
}

NATIVE_EXIT=0
output="$(security)"; status=$?
if [[ "${status}" -eq 0 ]] && grep -q "moteur natif MuPDF 1.28.6 de MuPDF.js : 3 CVE examinées" "${security_scratch}/security.report"; then
    ok "no CVE needing a decision lets the gate pass, and the notes say which engine was checked and against what"
else
    fail "a clean engine did not pass the gate or was not reported (status ${status}): ${output}"
fi

NATIVE_EXIT=1
output="$(security)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "CVE-2099-0001" <<< "${output}" && grep -q "needs a decision" <<< "${output}"; then
    ok "a CVE of the engine with no decision refuses the release and is named"
else
    fail "an applicable engine CVE did not refuse the release (status ${status}): ${output}"
fi

NATIVE_EXIT=2
output="$(security)"; status=$?
if [[ "${status}" -ne 0 ]] && grep -q "could not be checked" <<< "${output}" && grep -q "NOT VERIFIED" <<< "${output}"; then
    ok "a source that did not answer refuses the release: not verified is not clean"
else
    fail "an unverified engine check let the release through (status ${status}): ${output}"
fi
unset -f composer npm gh native_engine_advisories
rm -rf "${security_scratch}"

echo ""
if [[ "${FAILURES}" -eq 0 ]]; then
    echo "release.sh self-tests: all passed."
    exit 0
fi
echo "release.sh self-tests: ${FAILURES} failure(s)." >&2
exit 1
