#!/usr/bin/env bash
#
# Clean-installation smoke test: installs all 11 publishable `php-arazzo/*`
# packages into a throwaway Composer project using path repositories, verifies
# autoload for every package, and verifies vendor/bin/arazzo CLI execution.
#
# Usage: bash scripts/smoke-install.sh
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d /tmp/arazzo-smoke.XXXXXX)"
trap 'rm -rf "$TMP"' EXIT

echo "==> smoke project: $TMP"
cd "$TMP"

# Point path repositories straight at the monorepo package directories so
# PSR-4 autoload roots resolve to their real src/ trees.
cat > composer.json <<JSON
{
    "name": "smoke/smoke-test",
    "require": {
        "php-arazzo/arazzo-core": "@dev",
        "php-arazzo/arazzo-cli": "@dev",
        "php-arazzo/arazzo-contracts": "@dev",
        "php-arazzo/arazzo-document": "@dev",
        "php-arazzo/arazzo-engine": "@dev",
        "php-arazzo/arazzo-expression": "@dev",
        "php-arazzo/arazzo-protocol-http": "@dev",
        "php-arazzo/arazzo-protocol-rpc": "@dev",
        "php-arazzo/arazzo-protocol-soap": "@dev",
        "php-arazzo/arazzo-runner": "@dev",
        "php-arazzo/arazzo-sources": "@dev"
    },
    "repositories": [
        {"type": "path", "url": "$REPO_ROOT/packages/cli", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/contracts", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/core", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/document", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/engine", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/expression", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/protocol-http", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/protocol-rpc", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/protocol-soap", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/runner", "options": {"symlink": false}},
        {"type": "path", "url": "$REPO_ROOT/packages/sources", "options": {"symlink": false}}
    ],
    "minimum-stability": "dev"
}
JSON

composer install --quiet --no-interaction --no-progress

# Verify CLI binary is installed in vendor/bin and executes
php vendor/bin/arazzo --version
php vendor/bin/arazzo validate --help

cat > "$TMP/verify-autoload.php" <<'PHPEOF'
<?php
require $argv[1]."/vendor/autoload.php";

use Alama\Arazzo\Cli\Console\Application;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Engine\WorkflowEngineInterface;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransfer;
use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransfer;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Sources\Sources;

$app = new Application();
echo "CLI application: ", $app->getName(), " v", $app->getVersion(), "\n";
echo "==> smoke OK";

foreach ([
    SourceDocument::class,
    ArazzoFactory::class,
    Document::class,
    WorkflowEngineInterface::class,
    Expression::class,
    HttpProtocol::class,
    RpcResponseTransfer::class,
    SoapResponseTransfer::class,
    AsyncRunnerInterface::class,
    Sources::class,
] as $class) {
    if (interface_exists($class) || class_exists($class)) {
        echo "autoload OK: $class\n";
    } else {
        fwrite(STDERR, "autoload FAILED: $class\n");
        exit(1);
    }
}
PHPEOF
php "$TMP/verify-autoload.php" "$TMP"
