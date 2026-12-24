#!/usr/bin/env bash
set -euo pipefail

# Offline test for scripts/triage-project-gate.sh (issue #2045): gh is a
# fixture that serves the timeline page by page, no token and no network.
# Run by tests/Security/BacklogProjectScriptsTest.php.
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
cat > "$tmp/gh" <<'MOCK'
#!/usr/bin/env bash
if [[ -n "${GH_TEST_FAIL:-}" ]]; then echo "boom" >&2; exit 1; fi
page="$(sed -n 's/.*[?&]page=\([0-9]*\).*/\1/p' <<<"$*")"
file="${GH_TEST_DIR}/page${page}.json"
if [[ -f "${file}" ]]; then cat "${file}"; else echo '[]'; fi
MOCK
chmod +x "$tmp/gh"
export PATH="$tmp:$PATH" GITHUB_REPOSITORY=owner/repo GH_TEST_DIR="$tmp/pages"
fail() { echo "FAIL: $*" >&2; exit 1; }

event() { local name="$1" actor="$2"; jq -nc --arg e "${name}" --arg a "${actor}" '{event:$e,actor:{login:$a}}'; }
filler() { local count="$1"; for _ in $(seq 1 "${count}"); do event commented someone; done; }
pages() { # pages <page 1 events…> [-- <page 2 events…>] — one JSON array per page
  rm -rf "$GH_TEST_DIR"; mkdir -p "$GH_TEST_DIR"
  local n=1 items=()
  for arg in "$@"; do
    if [[ "${arg}" == -- ]]; then
      printf '%s\n' "${items[@]}" | jq -sc '.' > "$GH_TEST_DIR/page${n}.json"; n=$((n + 1)); items=()
    else
      items+=("${arg}")
    fi
  done
  if [[ "${#items[@]}" -gt 0 ]]; then printf '%s\n' "${items[@]}" | jq -sc '.' > "$GH_TEST_DIR/page${n}.json"; fi
}
expect() {
  local want="$1" got
  got="$(bash "${root}/scripts/triage-project-gate.sh" 42)" || fail "exit $? where [${want}] was expected"
  [[ "${got}" == "${want}" ]] || fail "expected [${want}], got [${got}]"
}

added="$(event added_to_project_v2 github-project-automation[bot])"
filed="$(event project_v2_item_status_changed github-project-automation[bot])"
moved="$(event project_v2_item_status_changed xdubois-57)"
judged="$(jq -nc '{event:"labeled",actor:{login:"github-actions[bot]"},label:{name:"triage:done"}}')"
forged="$(jq -nc '{event:"labeled",actor:{login:"reporter"},label:{name:"triage:done"}}')"

# Filed by the Project's automation only, already judged: never moved by the
# maintainer, so a reporter's answer is triaged again.
pages "${added}" "${filed}" "${judged}" "$(event commented reporter)"
expect run
# The scenario of the audit: judged, moved to Ready by the maintainer, then
# the reporter commented, closed and reopened. No second verdict.
pages "${added}" "${filed}" "${judged}" "${moved}" \
  "$(event commented reporter)" "$(event closed reporter)" "$(event reopened reporter)"
expect skip
# The first verdict of a ticket the maintainer moved while it was being
# written (#2063, #2065, #2045): it is published (the reviewer of #2070).
pages "${added}" "${filed}" "${moved}"
expect run
# A triage:done added by someone else is not a verdict.
pages "${added}" "${moved}" "${forged}"
expect run
# A move and a verdict found on later pages count as much as on the first.
mapfile -t first < <(filler 100)
pages "${added}" "${judged}" "${first[@]}" -- "${moved}"
expect skip
mapfile -t first < <(filler 100)
pages "${added}" "${moved}" "${first[@]}" -- "${judged}"
expect skip
mapfile -t first < <(filler 100)
pages "${added}" "${judged}" "${first[@]}" -- "$(event commented reporter)"
expect run

# Blind: no Project event at all. A ticket with a verdict is not triaged
# again, and the run says why; one with no verdict yet still runs, silently.
pages "${judged}" "$(event commented reporter)"
expect skip
err="$(bash "${root}/scripts/triage-project-gate.sh" 42 2>&1 >/dev/null)"
[[ "${err}" == *"::warning title=Project not visible::"* ]] \
  || fail "an invisible Project must be warned about, got [${err}]"
pages "$(event commented reporter)"
expect run
err="$(bash "${root}/scripts/triage-project-gate.sh" 42 2>&1 >/dev/null)"
[[ -z "${err}" ]] || fail "a first triage must not be warned about, got [${err}]"
pages "${added}" "${judged}" "$(event commented reporter)"
err="$(bash "${root}/scripts/triage-project-gate.sh" 42 2>&1 >/dev/null)"
[[ -z "${err}" ]] || fail "a visible Project must not be warned about, got [${err}]"

# A gate that cannot see does not open.
code=0; out="$(GH_TEST_FAIL=1 bash "${root}/scripts/triage-project-gate.sh" 42 2>/dev/null)" || code=$?
[[ "${code}" -eq 1 && -z "${out}" ]] || fail "a failed timeline read must refuse, got exit ${code} [${out}]"
rm -rf "$GH_TEST_DIR"; mkdir -p "$GH_TEST_DIR"; echo '{"message":"Not Found"}' > "$GH_TEST_DIR/page1.json"
code=0; out="$(bash "${root}/scripts/triage-project-gate.sh" 42 2>/dev/null)" || code=$?
[[ "${code}" -eq 1 && -z "${out}" ]] || fail "a timeline that is not a list must refuse, got exit ${code} [${out}]"
rm -rf "$GH_TEST_DIR"; mkdir -p "$GH_TEST_DIR"
for p in $(seq 1 31); do filler 100 | jq -sc '.' > "$GH_TEST_DIR/page${p}.json"; done
code=0; out="$(bash "${root}/scripts/triage-project-gate.sh" 42 2>/dev/null)" || code=$?
[[ "${code}" -eq 1 && -z "${out}" ]] || fail "an endless timeline must refuse, got exit ${code} [${out}]"
code=0; bash "${root}/scripts/triage-project-gate.sh" abc >/dev/null 2>&1 || code=$?
[[ "${code}" -eq 2 ]] || fail "a bad issue number must be a usage error, got exit ${code}"

echo "triage-project-gate: OK"
