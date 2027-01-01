#!/usr/bin/env bash
# Delegates to the unified coverage generator so all skills share one entrypoint.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel 2>/dev/null || (cd "$SCRIPT_DIR/../../../.." && pwd))"
exec bash "$ROOT/.agents/skills/falsification-testing/scripts/generate-coverage.sh" "$@"
