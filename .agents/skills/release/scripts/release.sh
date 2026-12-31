#!/usr/bin/env bash
# Prepares a package release: behavior gates, root composer.json version pin
# bump, CHANGELOG [Unreleased] promotion. Never tags or pushes.
#
# Usage:
#   bash release.sh <package> <version> [--dry-run] [--no-gates]
#
# Examples:
#   bash release.sh core 1.0.0-alpha.2
#   bash release.sh cli 2.0.0-beta.1 --dry-run
#
# The package version lives as a `repositories[*].options.versions` pin in the
# root `composer.json` (packages/$PKG/composer.json carries no static
# "version" key, per #518). This script bumps that pin.

set -euo pipefail

fail() {
  echo "error: $*" >&2
  exit 2
}

ROOT="${ARAZZO_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)}"

PKG=""
VERSION=""
DRY_RUN=0
NO_GATES=0

for arg in "$@"; do
  case "$arg" in
    --dry-run)  DRY_RUN=1 ;;
    --no-gates) NO_GATES=1 ;;
    *) if [ -z "$PKG" ]; then PKG="$arg"; else VERSION="$arg"; fi ;;
  esac
done

VALID_PACKAGES="cli contracts core document engine expression protocol-http protocol-rpc protocol-soap runner sources"
case " $VALID_PACKAGES " in
  *" $PKG "*) ;;
  *) fail "package must be one of: $VALID_PACKAGES" ;;
esac
echo "$VERSION" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z][0-9A-Za-z.-]*)?$' \
  || fail "version '$VERSION' is not semver (x.y.z[-suffix])"

PACKAGE_COMPOSER="$ROOT/packages/$PKG/composer.json"
ROOT_COMPOSER="$ROOT/composer.json"
CHANGELOG="$ROOT/CHANGELOG.md"
[ -f "$PACKAGE_COMPOSER" ] || fail "cannot read $PACKAGE_COMPOSER"
[ -f "$ROOT_COMPOSER" ]     || fail "cannot read $ROOT_COMPOSER"
[ -f "$CHANGELOG" ]         || fail "cannot read $CHANGELOG"

NAME="$(grep -m1 -E '"name":[[:space:]]*"' "$PACKAGE_COMPOSER" | sed -E 's/.*"name":[[:space:]]*"([^"]+)".*/\1/' || true)"
[ -n "$NAME" ] || fail "cannot determine composer package name"
SUFFIX="${NAME#*/}"

# Version pin lives in root composer.json: repositories[*].options.versions[$NAME]
PIN_INFO="$(php -r '
$root = $argv[1];
$name = $argv[2];
$json = json_decode((string) file_get_contents($root."/composer.json"), true);
foreach ($json["repositories"] ?? [] as $i => $repo) {
  $versions = $repo["options"]["versions"] ?? [];
  if (isset($versions[$name])) {
    echo $versions[$name]." ".$i;
    exit(0);
  }
}
exit(2);
' "$ROOT" "$NAME")" || fail "no version pin for $NAME in root composer.json repositories"

read -r CURRENT REPO_INDEX <<< "$PIN_INFO"
[ -n "$CURRENT" ] || fail "no version pin for $NAME in root composer.json"

# --- preconditions --------------------------------------------------------

DIRTY="$(env -u GIT_DIR -u GIT_WORK_TREE git -C "$ROOT" status --porcelain | grep -v '^??' || true)"
if [ "$DRY_RUN" -ne 1 ]; then
  [ -z "$DIRTY" ] || fail "working tree has uncommitted changes:
$DIRTY"
elif [ -n "$DIRTY" ]; then
  echo "note: working tree has uncommitted changes (allowed in --dry-run)"
fi

if [ "$NO_GATES" -ne 1 ]; then
  cd "$ROOT"
  echo "== gate: pint =="
  vendor/bin/pint --test || fail "gate 'pint' failed — fix before releasing"
  echo "== gate: phpstan =="
  composer run analyse || fail "gate 'phpstan' failed — fix before releasing"
  echo "== gate: pest =="
  composer run test || fail "gate 'pest' failed — fix before releasing"
fi

UNRELEASED_COUNT="$(grep -c '^## \[Unreleased\]$' "$CHANGELOG" || true)"
[ "$UNRELEASED_COUNT" -eq 1 ] || fail "CHANGELOG.md needs exactly one ## [Unreleased] heading (found $UNRELEASED_COUNT)"

DATE="$(date +%Y-%m-%d)"
REPLACEMENT="$(printf '## [Unreleased]\n\n### Added\n\n### Changed\n\n### Fixed\n\n## [%s] - %s' "$VERSION" "$DATE")"

TMP="$(mktemp "${TMPDIR:-/tmp}/changelog.XXXXXX")"
trap 'rm -f "$TMP"' EXIT

export REPLACEMENT
awk '
  $0 == "## [Unreleased]" { printf "%s", ENVIRON["REPLACEMENT"]; print ""; next }
  { print }
' "$CHANGELOG" > "$TMP"

echo "package:  $NAME"
echo "version:  $CURRENT -> $VERSION"

if [ "$DRY_RUN" -eq 1 ]; then
  echo
  echo "--- root composer.json (repositories[$REPO_INDEX].options.versions.$NAME) ---"
  printf '"%s": "%s"\n' "$NAME" "$CURRENT"
  printf '"%s": "%s"\n' "$NAME" "$VERSION"
  echo
  echo "--- CHANGELOG.md (head) ---"
  head -14 "$TMP"
  echo
  echo "dry run — no files written"
  exit 0
fi

# Rewrite root composer.json: bump the version pin for $NAME at repositories[$REPO_INDEX].
php -r '
$root = $argv[1];
$name = $argv[2];
$version = $argv[3];
$index = (int) $argv[4];
$path = $root."/composer.json";
$json = json_decode((string) file_get_contents($path), true);
$json["repositories"][$index]["options"]["versions"][$name] = $version;
file_put_contents($path, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
' "$ROOT" "$NAME" "$VERSION" "$REPO_INDEX"

cp "$TMP" "$CHANGELOG"

echo "written:  composer.json (repositories[$REPO_INDEX].options.versions.$NAME -> $VERSION)"
echo "written:  CHANGELOG.md ([Unreleased] -> [$VERSION] - $DATE)"
echo
echo "next:"
echo "  composer update --lock            # refresh lock for the new pin"
echo "  composer run check-lock           # verify lock/manifests in step"
echo "  bash scripts/smoke-install.sh     # clean-install smoke test"
echo "  review docs/release-checklist.md sections 2-5"
echo "  commit, then tag:"
echo "    git tag -a $SUFFIX/$VERSION -m \"$NAME $VERSION\""
