#!/usr/bin/env bash
# Build a clean WordPress.org Plugin Directory release ZIP (apiclay-<version>.zip).
# Excludes tests/, developer scripts, dotfiles, and existing archives.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SLUG="apiclay"

PHP_VERSION="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([0-9]+\.[0-9]+\.[0-9]+).*/\1/p' "${SCRIPT_DIR}/apiclay.php" | head -n 1)"
README_VERSION="$(sed -nE 's/^Stable tag:[[:space:]]*([0-9]+\.[0-9]+\.[0-9]+).*/\1/p' "${SCRIPT_DIR}/readme.txt" | head -n 1)"

if [[ -z "${PHP_VERSION}" || -z "${README_VERSION}" ]]; then
  echo "Error: Could not read Version from apiclay.php or Stable tag from readme.txt." >&2
  exit 1
fi

if [[ "${PHP_VERSION}" != "${README_VERSION}" ]]; then
  echo "Error: Version mismatch: apiclay.php (${PHP_VERSION}) != readme.txt (${README_VERSION})." >&2
  exit 1
fi

OUT_PATH="${1:-${SCRIPT_DIR}/${SLUG}-${PHP_VERSION}.zip}"
OUT_DIR="$(cd "$(dirname "${OUT_PATH}")" && pwd)"
OUT_FILE="${OUT_DIR}/$(basename "${OUT_PATH}")"

STAGE_DIR="$(mktemp -d)"
trap 'rm -rf "${STAGE_DIR}"' EXIT

DEST="${STAGE_DIR}/${SLUG}"
mkdir -p "${DEST}"

cp "${SCRIPT_DIR}/apiclay.php" "${DEST}/"
cp "${SCRIPT_DIR}/uninstall.php" "${DEST}/"
cp "${SCRIPT_DIR}/readme.txt" "${DEST}/"
cp "${SCRIPT_DIR}/LICENSE" "${DEST}/"
cp "${SCRIPT_DIR}/PRIVACY.md" "${DEST}/"
cp -R "${SCRIPT_DIR}/includes" "${DEST}/includes"
cp -R "${SCRIPT_DIR}/blocks" "${DEST}/blocks"
cp -R "${SCRIPT_DIR}/assets" "${DEST}/assets"

# Remove macOS / editor metadata files if present.
find "${DEST}" -name '.DS_Store' -delete

rm -f "${OUT_FILE}"
(
  cd "${STAGE_DIR}"
  zip -rq "${OUT_FILE}" "${SLUG}"
)

echo "Created WordPress.org release archive: ${OUT_FILE}"
