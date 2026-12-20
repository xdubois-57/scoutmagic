#!/bin/bash
set -euo pipefail

# Usage: ./scripts/fetch-vendored-assets.test.sh
#
# Exercises scripts/fetch-vendored-assets.sh without the network: a fixture
# "registry" is a local directory holding tarballs this test builds, reached
# through FETCH_VENDORED_REGISTRY=file://…, and the script under test is
# copied into a throwaway repository root whose package.json and
# package-lock.json pin those tarballs. What is tested is the script's
# decisions — which pin it trusts, which download it refuses, what it leaves
# behind when it refuses — not whether the npm registry answers.
# Run manually, like scripts/build-artifact.test.sh.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FETCH_SCRIPT="${SCRIPT_DIR}/fetch-vendored-assets.sh"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "${WORK_DIR}"' EXIT

REGISTRY_DIR="${WORK_DIR}/registry"
export FETCH_VENDORED_REGISTRY="file://${REGISTRY_DIR}/"

PASS_COUNT=0
FAIL_COUNT=0
pass() { echo "  ✅ $1"; PASS_COUNT=$((PASS_COUNT + 1)); return 0; }
fail() { echo "  ❌ $1"; FAIL_COUNT=$((FAIL_COUNT + 1)); return 0; }

# A tarball shaped like the npm one: everything under package/.
# $1 = version in its package.json, $2 = 1 to leave the WebAssembly out.
make_tarball() {
    local version="$1" without_wasm="${2:-0}" build="${WORK_DIR}/build-$RANDOM"
    mkdir -p "${build}/package/dist" "${REGISTRY_DIR}/mupdf/-"
    printf '{"name":"mupdf","version":"%s","license":"AGPL-3.0-or-later"}\n' "${version}" > "${build}/package/package.json"
    echo 'AGPL' > "${build}/package/LICENSE"
    echo 'import m from "./mupdf-wasm.js"' > "${build}/package/dist/mupdf.js"
    echo 'export default 1' > "${build}/package/dist/mupdf-wasm.js"
    [[ "${without_wasm}" == "1" ]] || echo "wasm ${version}" > "${build}/package/dist/mupdf-wasm.wasm"
    echo 'types' > "${build}/package/dist/mupdf.d.ts"
    tar -czf "${REGISTRY_DIR}/mupdf/-/mupdf-9.9.9.tgz" -C "${build}" package
    rm -rf "${build}"
}

integrity_of() {
    local file="$1"
    php -r 'echo "sha512-", base64_encode(hash_file("sha512", $argv[1], true));' "${file}"
}

# A repository root with the script and the two npm files. $1 = name,
# $2 = what package.json asks for, $3 = resolved URL, $4 = integrity.
make_root() {
    local root="${WORK_DIR}/$1" wanted="$2" resolved="$3" integrity="$4"
    rm -rf "${root}"
    mkdir -p "${root}/scripts" "${root}/public/assets/vendor"
    cp "${FETCH_SCRIPT}" "${root}/scripts/fetch-vendored-assets.sh"
    printf '{"dependencies":{"mupdf":"%s"}}\n' "${wanted}" > "${root}/package.json"
    printf '{"packages":{"node_modules/mupdf":{"version":"9.9.9","resolved":"%s","integrity":"%s"}}}\n' \
        "${resolved}" "${integrity}" > "${root}/package-lock.json"
    echo "${root}"
}

TARBALL="${REGISTRY_DIR}/mupdf/-/mupdf-9.9.9.tgz"
RESOLVED="${FETCH_VENDORED_REGISTRY}mupdf/-/mupdf-9.9.9.tgz"

echo "── A pinned, matching tarball ──────────────────────────────────────"
make_tarball 9.9.9
ROOT="$(make_root normal 9.9.9 "${RESOLVED}" "$(integrity_of "${TARBALL}")")"
TARGET="${ROOT}/public/assets/vendor/mupdf"
if "${ROOT}/scripts/fetch-vendored-assets.sh" > "${WORK_DIR}/normal.out" 2>&1; then
    pass "a tarball matching the pin is fetched"
else
    fail "a tarball matching the pin is fetched: $(cat "${WORK_DIR}/normal.out")"
fi
for file in mupdf.js mupdf-wasm.js mupdf-wasm.wasm LICENSE package.json; do
    [[ -f "${TARGET}/${file}" ]] && pass "${file} lands in public/assets/vendor/mupdf/" || fail "${file} is missing"
done
[[ ! -e "${TARGET}/mupdf.d.ts" ]] && pass "only the listed files are copied — not the whole tarball" || fail "an unlisted file was copied"
[[ ! -e "${TARGET}.fetching" ]] && pass "no staging directory is left behind" || fail "a staging directory was left behind"

# Kept: the copy is at the pinned version. Proven by taking the tarball
# away — a second download would fail.
mv "${TARBALL}" "${TARBALL}.away"
if "${ROOT}/scripts/fetch-vendored-assets.sh" > "${WORK_DIR}/again.out" 2>&1 && grep -q "already in" "${WORK_DIR}/again.out"; then
    pass "a copy already at the pinned version is kept without a download"
else
    fail "an up-to-date copy was downloaded again: $(cat "${WORK_DIR}/again.out")"
fi
# With --force the same run must try the (now absent) tarball and fail.
if ! "${ROOT}/scripts/fetch-vendored-assets.sh" --force > "${WORK_DIR}/force.out" 2>&1 \
    && grep -q "cannot download" "${WORK_DIR}/force.out"; then
    pass "--force downloads even when a copy is present"
else
    fail "--force kept the existing copy: $(cat "${WORK_DIR}/force.out")"
fi
mv "${TARBALL}.away" "${TARBALL}"

echo "── A tarball that is not the one pinned ────────────────────────────"
ROOT="$(make_root mismatch 9.9.9 "${RESOLVED}" "sha512-AAAA")"
TARGET="${ROOT}/public/assets/vendor/mupdf"
mkdir -p "${TARGET}"; echo 'previous' > "${TARGET}/mupdf.js"
if "${ROOT}/scripts/fetch-vendored-assets.sh" --force > "${WORK_DIR}/mismatch.out" 2>&1; then
    fail "a download whose sha512 differs from the lock's integrity is refused"
else
    pass "a download whose sha512 differs from the lock's integrity is refused"
fi
grep -q "sha512" "${WORK_DIR}/mismatch.out" && pass "and the refusal names the hash" || fail "the refusal does not say why"
[[ "$(cat "${TARGET}/mupdf.js")" == "previous" ]] && pass "the previous copy is left untouched" || fail "the previous copy was replaced"

echo "── A pin pointing elsewhere than the registry ──────────────────────"
ROOT="$(make_root elsewhere 9.9.9 "https://evil.example/mupdf-9.9.9.tgz" "$(integrity_of "${TARBALL}")")"
if "${ROOT}/scripts/fetch-vendored-assets.sh" > "${WORK_DIR}/elsewhere.out" 2>&1; then
    fail "a resolved URL outside the registry is refused"
else
    pass "a resolved URL outside the registry is refused"
fi
grep -q "not the registry's tarball" "${WORK_DIR}/elsewhere.out" && pass "and the refusal says so" || fail "the refusal does not say why"

echo "── A version range in package.json ─────────────────────────────────"
ROOT="$(make_root range "^9.9.9" "${RESOLVED}" "$(integrity_of "${TARBALL}")")"
if "${ROOT}/scripts/fetch-vendored-assets.sh" > "${WORK_DIR}/range.out" 2>&1; then
    fail "a range instead of an exact version is refused"
else
    pass "a range instead of an exact version is refused — no floating version"
fi

echo "── A tarball declaring another version ─────────────────────────────"
make_tarball 9.9.8
ROOT="$(make_root otherversion 9.9.9 "${RESOLVED}" "$(integrity_of "${TARBALL}")")"
if "${ROOT}/scripts/fetch-vendored-assets.sh" > "${WORK_DIR}/otherversion.out" 2>&1; then
    fail "a tarball whose package.json declares another version is refused"
else
    pass "a tarball whose package.json declares another version is refused"
fi

echo "── A tarball missing one of the files ──────────────────────────────"
make_tarball 9.9.9 1
ROOT="$(make_root nowasm 9.9.9 "${RESOLVED}" "$(integrity_of "${TARBALL}")")"
TARGET="${ROOT}/public/assets/vendor/mupdf"
if "${ROOT}/scripts/fetch-vendored-assets.sh" > "${WORK_DIR}/nowasm.out" 2>&1; then
    fail "a tarball without the WebAssembly is refused"
else
    pass "a tarball without the WebAssembly is refused — JavaScript alone is never installed"
fi
[[ ! -e "${TARGET}" && ! -e "${TARGET}.fetching" ]] && pass "and nothing is left half-written" || fail "a partial copy was left behind"

echo "── Usage ───────────────────────────────────────────────────────────"
if "${FETCH_SCRIPT}" --bogus > /dev/null 2>&1; then
    fail "an unknown argument is refused"
else
    pass "an unknown argument is refused"
fi

echo ""
echo "===================================================================="
echo "Passed: ${PASS_COUNT}    Failed: ${FAIL_COUNT}"
echo "===================================================================="
[[ "${FAIL_COUNT}" -eq 0 ]]
