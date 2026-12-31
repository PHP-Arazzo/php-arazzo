#!/usr/bin/env bash
#
# Clean-installation smoke test: installs each of the 13 publishable
# `php-arazzo/*` packages standalone in its own throwaway Composer project
# using path repositories, verifies autoload for each package, and verifies
# vendor/bin/arazzo CLI execution for the cli package.
#
# Usage: bash scripts/smoke-install.sh
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d /tmp/arazzo-smoke.XXXXXX)"
trap 'rm -rf "$TMP"' EXIT

echo "==> smoke project root: $TMP"

# All 13 publishable packages with one public class/interface to verify
# autoload for each. Format: "pkg:Class" pairs, newline-separated (Bash 3.2
# compatible — no declare -A).
PKG_CLASSES='
cli:Alama\Arazzo\Cli\Console\Application
contracts:Alama\Arazzo\Contracts\Spec\SourceDocument
core:Alama\Arazzo\Arazzo
document:Alama\Arazzo\Document\Document
engine:Alama\Arazzo\Engine\WorkflowEngineInterface
expression:Alama\Arazzo\Expression\Expression
protocol-asyncapi:Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol
protocol-http:Alama\Arazzo\Protocol\Http\HttpProtocol
protocol-mqtt:Alama\Arazzo\Protocol\Mqtt\MqttProtocol
protocol-rpc:Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransfer
protocol-soap:Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransfer
runner:Alama\Arazzo\Runner\AsyncRunnerInterface
sources:Alama\Arazzo\Sources\Sources
'

# Shared path-repositories JSON fragment (all 13 packages, symlink: false so
# Composer mirrors into the temp smoke project and works on clean CI
# checkouts without $REPO_ROOT/vendor).
REPOS=''
for p in cli contracts core document engine expression protocol-asyncapi protocol-http protocol-mqtt protocol-rpc protocol-soap runner sources; do
  if [ -n "$REPOS" ]; then
    REPOS="${REPOS},"
  fi
  REPOS="${REPOS}
        {\"type\": \"path\", \"url\": \"$REPO_ROOT/packages/$p\", \"options\": {\"symlink\": false}}"
done

for entry in $PKG_CLASSES; do
  pkg="${entry%%:*}"
  cls="${entry##*:}"
  pkgdir="$TMP/$pkg"
  mkdir -p "$pkgdir"
  cd "$pkgdir"

  echo "==> [$pkg] standalone install"

  cat > composer.json <<JSON
{
    "name": "smoke/smoke-test-$pkg",
    "require": {
        "php-arazzo/arazzo-$pkg": "@dev"
    },
    "repositories": [$REPOS
    ],
    "minimum-stability": "dev",
    "prefer-stable": true
}
JSON

  composer install --quiet --no-interaction --no-progress

  if [ "$pkg" = "cli" ]; then
    php vendor/bin/arazzo --version
    php vendor/bin/arazzo validate --help
  fi

  php -r '
require $argv[1]."/vendor/autoload.php";
$cls = $argv[2];
if (!class_exists($cls) && !interface_exists($cls)) {
    fwrite(STDERR, "autoload FAILED: {$cls}\n");
    exit(1);
}
echo "autoload OK: {$cls}\n";
' "$pkgdir" "$cls"
done

echo "==> smoke OK"
