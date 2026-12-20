#!/bin/bash
set -euo pipefail

# Usage: ./scripts/fetch-vendored-assets.sh [--force]
#
# Downloads the vendored front-end libraries that are NOT committed to this
# repository into public/assets/vendor/<dir>/, each one at exactly the
# version and tarball integrity package-lock.json records for it.
#
# Why a library is downloaded rather than committed: MuPDF.js (issue #1947)
# is a 10 MB WebAssembly engine, and the maintainer chose to keep it out of
# git history — every update would add another 10 MB to every clone. The
# five committed libraries (Bootstrap, Bootstrap Icons, Chart.js, Leaflet,
# html5-qrcode) are a few hundred KB each and stay committed.
#
# Where it runs:
#   - scripts/build-artifact.sh, with --force, before zipping — so both the
#     release and the development channel ship the files, and a stale or
#     edited local copy can never be what gets zipped;
#   - a development checkout or a CI job that serves the page using the
#     library (the e2e run), without --force: an existing copy at the
#     pinned version is kept.
#
# Trust: the npm registry is the library's official publication channel
# (Artifex publishes MuPDF.js there, and only there). The pin is the one
# npm itself wrote into package-lock.json — `version`, `resolved` and the
# tarball's `integrity` (SRI sha512). This script refuses a `resolved` URL
# that is not the registry's own tarball for that name and version, refuses
# a download whose sha512 differs from `integrity`, and refuses a tarball
# whose package.json names another package or version. The JavaScript and
# the WebAssembly are copied out of that ONE verified tarball, so they
# cannot come from two different versions. Updating the library is
# `npm install --save-exact <name>@<version>` — which rewrites the pin — and
# nothing else; scripts/release.sh's dependency freshness gate checks the
# pin against the registry at every release.
#
# Production needs none of this: no Node, no npm, nothing run on the host.
# The builder needs bash, curl, tar and php — all already required by
# build-artifact.sh. Portable to BSD/macOS userland (no GNU-only flags), as
# build-artifact.sh must be.
#
# Environment:
#   FETCH_VENDORED_REGISTRY  The registry the pins must point at
#                            (default https://registry.npmjs.org/).
#                            scripts/fetch-vendored-assets.test.sh points it
#                            at a local file:// directory; nothing else
#                            should set it.

FORCE=0
if [[ "${1:-}" == "--force" ]]; then
    FORCE=1
elif [[ "$#" -gt 0 ]]; then
    echo "Usage: $0 [--force]" >&2
    exit 1
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REGISTRY="${FETCH_VENDORED_REGISTRY:-https://registry.npmjs.org/}"

# One line per downloaded library: npm package | directory under
# public/assets/vendor/ | files copied from the tarball's package/ folder.
# Each file lands in the directory by its basename. Keep this list and
# INVENTORY_VENDORED_LIBRARIES (scripts/dependency-inventory.php, entries
# with 'fetched' => true) in step: tests/Core/System/DependencyInventoryTest
# fails when they differ.
FETCHED_ASSETS=(
    "mupdf|mupdf|dist/mupdf.js dist/mupdf-wasm.js dist/mupdf-wasm.wasm LICENSE package.json"
)

for command in curl tar php; do
    command -v "${command}" &> /dev/null || { echo "ERROR: ${command} is required to fetch the vendored libraries." >&2; exit 1; }
done

# "version<TAB>resolved<TAB>integrity" of one package as package-lock.json
# pins it, after checking package.json asks for exactly that version — a
# range would let `npm install` move the pin without anyone choosing to.
read_pin() {
    local package="$1"
    php -r '
        [$root, $package] = [$argv[1], $argv[2]];
        $manifest = json_decode((string) @file_get_contents($root . "/package.json"), true);
        $lock = json_decode((string) @file_get_contents($root . "/package-lock.json"), true);
        if (!is_array($manifest) || !is_array($lock)) {
            fwrite(STDERR, "package.json or package-lock.json is unreadable\n");
            exit(1);
        }
        $wanted = $manifest["dependencies"][$package] ?? null;
        $entry = $lock["packages"]["node_modules/" . $package] ?? null;
        if (!is_array($entry) || !isset($entry["version"], $entry["resolved"], $entry["integrity"])) {
            fwrite(STDERR, "package-lock.json does not pin " . $package . " (version, resolved, integrity)\n");
            exit(1);
        }
        if ($wanted !== $entry["version"]) {
            fwrite(STDERR, "package.json must ask for exactly " . $package . " " . $entry["version"]
                . " under dependencies (found " . var_export($wanted, true) . ")\n");
            exit(1);
        }
        echo $entry["version"], "\t", $entry["resolved"], "\t", $entry["integrity"], "\n";
    ' "${ROOT}" "${package}"
}

# The version a package.json file declares for the given name, or nothing.
manifest_version_of() {
    local file="$1" package="$2"
    php -r '
        $m = json_decode((string) @file_get_contents($argv[1]), true);
        if (is_array($m) && ($m["name"] ?? null) === $argv[2] && is_string($m["version"] ?? null)) {
            echo $m["version"];
        }
    ' "${file}" "${package}"
}

# The SRI sha512 of a file, as package-lock.json spells integrity.
sri_sha512() {
    local file="$1"
    php -r 'echo "sha512-", base64_encode(hash_file("sha512", $argv[1], true));' "${file}"
}

SCRATCH="$(mktemp -d)"
trap 'rm -rf "${SCRATCH}"' EXIT

for spec in "${FETCHED_ASSETS[@]}"; do
    IFS='|' read -r package directory files <<< "${spec}"
    target="${ROOT}/public/assets/vendor/${directory}"

    pin="$(read_pin "${package}")" || { echo "ERROR: cannot read the pin of ${package}." >&2; exit 1; }
    IFS=$'\t' read -r version resolved integrity <<< "${pin}"

    # The registry's own tarball URL for this exact name and version. A
    # scoped name (@scope/name) keeps its scope in the path and drops it
    # from the file name, as the registry does.
    expected="${REGISTRY}${package}/-/${package##*/}-${version}.tgz"
    if [[ "${resolved}" != "${expected}" ]]; then
        echo "ERROR: package-lock.json resolves ${package} to ${resolved}, not the registry's tarball ${expected}." >&2
        exit 1
    fi

    if [[ "${FORCE}" -eq 0 && -f "${target}/package.json" \
        && "$(manifest_version_of "${target}/package.json" "${package}")" == "${version}" ]]; then
        present=1
        for file in ${files}; do
            [[ -f "${target}/$(basename "${file}")" ]] || present=0
        done
        if [[ "${present}" -eq 1 ]]; then
            echo "${package} ${version} already in public/assets/vendor/${directory}/."
            continue
        fi
    fi

    echo "Fetching ${package} ${version} from the npm registry..."
    tarball="${SCRATCH}/${directory}.tgz"
    curl -fsSL --max-time 300 --retry 3 -o "${tarball}" "${resolved}" \
        || { echo "ERROR: cannot download ${resolved}." >&2; exit 1; }

    actual="$(sri_sha512 "${tarball}")"
    if [[ "${actual}" != "${integrity}" ]]; then
        echo "ERROR: ${package} ${version}: the downloaded tarball's sha512 does not match package-lock.json's integrity — refusing it." >&2
        exit 1
    fi

    extracted="${SCRATCH}/${directory}-extracted"
    mkdir -p "${extracted}"
    tar -xzf "${tarball}" -C "${extracted}" \
        || { echo "ERROR: cannot extract ${package} ${version}." >&2; exit 1; }

    if [[ "$(manifest_version_of "${extracted}/package/package.json" "${package}")" != "${version}" ]]; then
        echo "ERROR: the ${package} tarball's package.json does not declare ${package} ${version}." >&2
        exit 1
    fi

    # Built next to the target and swapped in whole, so an interrupted run
    # leaves the previous copy or the new one — never half of each.
    staging="${target}.fetching"
    rm -rf "${staging}"
    mkdir -p "${staging}"
    for file in ${files}; do
        member="${extracted}/package/${file}"
        if [[ ! -f "${member}" || -L "${member}" ]]; then
            echo "ERROR: ${package} ${version} has no regular file ${file}." >&2
            rm -rf "${staging}"
            exit 1
        fi
        cp "${member}" "${staging}/$(basename "${file}")"
    done
    rm -rf "${target}"
    mv "${staging}" "${target}"
    echo "${package} ${version} written to public/assets/vendor/${directory}/."
done
