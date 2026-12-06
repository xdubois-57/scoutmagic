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

echo ""
if [[ "${FAILURES}" -eq 0 ]]; then
    echo "release.sh self-tests: all passed."
    exit 0
fi
echo "release.sh self-tests: ${FAILURES} failure(s)." >&2
exit 1
