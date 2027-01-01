#!/usr/bin/env bash
# generate-coverage.sh — regenerate Pest coverage reports (Xdebug, PCOV, or phpdbg fallback).
# Usage: bash generate-coverage.sh [--package <pkg>|--<pkg>|--all] [--json] [--open]
#   --package <pkg>  scope source & tests to packages/<pkg> (e.g. cli, runner, document)
#   --all            run full monorepo coverage into coverage-report-all/ + per-package reports
#   --json           machine-readable summary to stdout (also written to storage/coverage-summary.json)
#   --open           open HTML report in browser after generation
set -u

ROOT="$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel 2>/dev/null || echo "")"
if [ -z "$ROOT" ] || [ ! -f "$ROOT/packages/core/composer.json" ]; then
  ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
fi

PKG="all"
JSON=0
OPEN=0
while [ $# -gt 0 ]; do
  case "$1" in
    --core|--contracts|--document|--engine|--expression|--protocol-asyncapi|--protocol-http|--protocol-rpc|--protocol-soap|--runner|--sources|--cli)
      PKG="${1#--}"; shift ;;
    --all) PKG="all"; shift ;;
    --package) PKG="${2:-}"; shift 2 ;;
    --json) JSON=1; shift ;;
    --open) OPEN=1; shift ;;
    --help|-h)
      echo "usage: bash generate-coverage.sh [--all|--package <pkg>|--cli|--runner|...] [--json] [--open]"
      exit 0 ;;
    *) echo "unknown arg: $1" >&2; exit 2 ;;
  esac
done

if [ -z "$PKG" ] || { [ "$PKG" != "all" ] && [ ! -d "$ROOT/packages/$PKG" ]; }; then
  echo "error: unknown package '$PKG' under $ROOT/packages/" >&2
  exit 2
fi

TMP_FILES=()
cleanup() {
  for f in "${TMP_FILES[@]:-}"; do
    [ -n "$f" ] && rm -f "$f"
  done
}
trap cleanup EXIT

COV_DRIVER=""
COV_PHPRC=""
COV_XDEBUG=0

detect_driver() {
  if [ -n "${XDEBUG_MODE:-}" ] || php -m 2>/dev/null | grep -qi '^xdebug$'; then
    COV_DRIVER="xdebug"
    COV_XDEBUG=1
    return 0
  fi

  if php -m 2>/dev/null | grep -qi '^pcov$'; then
    COV_DRIVER="pcov"
    return 0
  fi

  local base_ini
  base_ini="$(php --ini 2>/dev/null | awk -F': *' '/Loaded Configuration File|Additional \.ini files parsed/{print $2}' | head -n 1)"
  if [ "$base_ini" = "(none)" ] || [ ! -f "${base_ini:-}" ]; then
    base_ini="$(php -r 'echo trim((string) shell_exec("php --ini")) ;' 2>/dev/null | awk -F': *' '/Additional \.ini files parsed/{print $2}' | head -n 1)"
  fi

  local php_mm php_api
  php_mm="$(php -r 'echo PHP_MAJOR_VERSION . PHP_MINOR_VERSION;' 2>/dev/null)"
  php_api="$(php -r 'echo PHP_EXTENSION_BUILD;' 2>/dev/null)"

  local ext_line=""
  local ext_file=""
  for candidate in /opt/homebrew/lib/php/pecl/*/pcov.so /usr/local/lib/php/pecl/*/pcov.so; do
    [ -f "$candidate" ] || continue
    if php -n -d "extension=$candidate" -r 'exit(extension_loaded("pcov") ? 0 : 1);' 2>/dev/null; then
      ext_file="$candidate"
      ext_line="extension=$candidate"$'\n'"pcov.enabled=1"
      COV_DRIVER="pcov"
      break
    fi
  done

  if [ -z "$ext_line" ]; then
    local xdebug_candidate="/Applications/Herd.app/Contents/Resources/xdebug/xdebug-${php_mm}-arm64.so"
    if [ -f "$xdebug_candidate" ]; then
      ext_line="zend_extension=$xdebug_candidate"$'\n'"xdebug.mode=coverage"
      COV_DRIVER="xdebug"
      COV_XDEBUG=1
    fi
  fi

  if [ -n "$ext_line" ]; then
    COV_PHPRC="$(mktemp /tmp/arazzo-cov-php-XXXXXX.ini)"
    TMP_FILES+=("$COV_PHPRC")
    if [ -n "${base_ini:-}" ] && [ -f "$base_ini" ]; then
      cat "$base_ini" > "$COV_PHPRC"
    fi
    printf "\n%s\n" "$ext_line" >> "$COV_PHPRC"
    return 0
  fi

  if command -v phpdbg >/dev/null 2>&1; then
    COV_DRIVER="phpdbg"
    return 0
  fi

  echo "error: No coverage driver found (Xdebug, PCOV, Herd Xdebug, or phpdbg required)" >&2
  return 2
}

run_pest_cov() {
  local src_dir="${1:-}"
  shift
  if [ "$COV_DRIVER" = "phpdbg" ]; then
    phpdbg -qrr "$ROOT/vendor/bin/pest" "$@"
    return $?
  fi

  local -a env_cmd=(env)
  [ -n "$COV_PHPRC" ] && env_cmd+=("PHPRC=$COV_PHPRC")
  [ "$COV_XDEBUG" -eq 1 ] && env_cmd+=("XDEBUG_MODE=coverage")

  local -a php_flags=(-d memory_limit=2G)
  if [ "$COV_DRIVER" = "pcov" ]; then
    php_flags+=(-d pcov.enabled=1)
    [ -n "$src_dir" ] && php_flags+=(-d "pcov.directory=$src_dir")
  fi

  (cd "$ROOT" && "${env_cmd[@]}" php "${php_flags[@]}" "$ROOT/vendor/bin/pest" "$@")
}

make_scoped_phpunit_xml() {
  local pkg="$1"
  local tmpcfg
  tmpcfg="$(mktemp /tmp/arazzo-phpunit-${pkg}-XXXXXX.xml)"
  TMP_FILES+=("$tmpcfg")

  ROOT="$ROOT" PKG="$pkg" TMPCFG="$tmpcfg" php -r '
    $root = getenv("ROOT");
    $pkg = getenv("PKG");
    $out = getenv("TMPCFG");
    $xml = file_get_contents($root . "/phpunit.xml.dist");
    $srcPath = $root . "/packages/" . $pkg . "/src";
    $testPath = $root . "/packages/" . $pkg . "/tests";
    $bootstrap = $root . "/vendor/autoload.php";
    $xml = preg_replace("#bootstrap=\"[^\"]+\"#", "bootstrap=\"" . $bootstrap . "\"", $xml, 1);
    $xml = preg_replace("#<testsuites>.*?</testsuites>#s", "<testsuites><testsuite name=\"" . $pkg . "\"><directory>" . $testPath . "</directory></testsuite></testsuites>", $xml, 1);
    $xml = preg_replace("#<source>.*?</source>#s", "<source><include><directory suffix=\".php\">" . $srcPath . "</directory></include></source>", $xml, 1);
    $xml = str_replace("value=\"1G\"", "value=\"2G\"", $xml);
    file_put_contents($out, $xml);
  '
  echo "$tmpcfg"
}

run_pkg() {
  local pkg="$1"
  local dir="$ROOT/packages/$pkg"
  local report="$dir/coverage-report"
  local clover="$dir/coverage.xml"

  if [ ! -f "$ROOT/vendor/bin/pest" ]; then
    echo "error: vendor/bin/pest not found — run composer install first" >&2
    return 2
  fi

  if [ -z "$(find "$dir/src" -name '*.php' 2>/dev/null | head -n 1)" ]; then
    echo "=== [$pkg] no PHP source files under packages/$pkg/src — skipping ==="
    return 0
  fi

  echo "=== [$pkg] pest --coverage ($COV_DRIVER) ==="
  echo "  report: $report"
  mkdir -p "$report"

  local cfg="$dir/phpunit.xml.dist"
  if [ ! -f "$cfg" ]; then
    cfg="$(make_scoped_phpunit_xml "$pkg")"
  fi

  set +e
  run_pest_cov "$dir/src" -c "$cfg" --exclude-group=arch \
    --coverage --coverage-html="$report" --coverage-clover="$clover" 2>&1 | tail -n 60
  local ec=${PIPESTATUS[0]}
  set -e

  if [ -f "$report/index.html" ]; then
    echo "  generated: $report/index.html"
  else
    echo "  warning: $report/index.html not found (pest exit $ec)" >&2
  fi
  [ -f "$clover" ] && echo "  generated: $clover"
  return $ec
}

run_all() {
  local report="$ROOT/coverage-report-all"
  local clover="$ROOT/coverage-all.xml"
  local tmpcfg
  tmpcfg="$(mktemp /tmp/arazzo-phpunit-all-XXXXXX.xml)"
  TMP_FILES+=("$tmpcfg")

  cp "$ROOT/phpunit.xml.dist" "$tmpcfg"
  ROOT="$ROOT" php -r '
    $f = getenv("TMPCFG");
    $root = getenv("ROOT");
    $xml = file_get_contents($f);
    $xml = preg_replace("#bootstrap=\"[^\"]+\"#", "bootstrap=\"" . $root . "/vendor/autoload.php\"", $xml, 1);
    $xml = str_replace("packages/", $root . "/packages/", $xml);
    $xml = str_replace("tests/scripts", $root . "/tests/scripts", $xml);
    $xml = str_replace("tools/issue-intake", $root . "/tools/issue-intake", $xml);
    $xml = str_replace("value=\"1G\"", "value=\"3G\"", $xml);
    file_put_contents($f, $xml);
  ' TMPCFG="$tmpcfg" 2>/dev/null || TMPCFG="$tmpcfg" ROOT="$ROOT" php -r '
    $f = getenv("TMPCFG"); $root = getenv("ROOT");
    $xml = file_get_contents($f);
    $xml = preg_replace("#bootstrap=\"[^\"]+\"#", "bootstrap=\"" . $root . "/vendor/autoload.php\"", $xml, 1);
    $xml = str_replace("packages/", $root . "/packages/", $xml);
    $xml = str_replace("tests/scripts", $root . "/tests/scripts", $xml);
    $xml = str_replace("tools/issue-intake", $root . "/tools/issue-intake", $xml);
    $xml = str_replace("value=\"1G\"", "value=\"3G\"", $xml);
    file_put_contents($f, $xml);
  '

  echo "=== [all] pest --coverage ($COV_DRIVER, all packages) ==="
  mkdir -p "$report"
  set +e
  run_pest_cov "$ROOT/packages" -c "$tmpcfg" --exclude-group=arch \
    --coverage --coverage-html="$report" --coverage-clover="$clover" 2>&1 | tail -n 60
  local ec=${PIPESTATUS[0]}
  set -e
  [ -f "$report/index.html" ] && echo "  generated: $report/index.html"
  [ -f "$clover" ] && echo "  generated: $clover"
  return $ec
}

detect_driver || exit 2

FAIL=0
if [ "$PKG" = "all" ]; then
  run_all || FAIL=1
  for pkgdir in "$ROOT"/packages/*; do
    [ -d "$pkgdir/src" ] || continue
    pkg="$(basename "$pkgdir")"
    run_pkg "$pkg" || FAIL=1
  done
else
  run_pkg "$PKG" || FAIL=1
fi

if [ "$JSON" -eq 1 ]; then
  echo
  echo "=== coverage summary (json) ==="
  mkdir -p "$ROOT/storage"
  if [ "$PKG" = "all" ]; then
    php "$ROOT/.agents/skills/coverage-insights/scripts/query-coverage.php" --overview --package all --json 2>&1 | tee "$ROOT/storage/coverage-summary.json"
  else
    php "$ROOT/.agents/skills/coverage-insights/scripts/query-coverage.php" --overview --package "$PKG" --json 2>&1 | tee "$ROOT/storage/coverage-summary.json"
  fi
fi

if [ "$OPEN" -eq 1 ]; then
  if [ "$PKG" = "all" ]; then
    report="$ROOT/coverage-report-all/index.html"
  else
    report="$ROOT/packages/$PKG/coverage-report/index.html"
  fi
  if [ -f "$report" ]; then
    echo "opening $report"
    open "$report" 2>/dev/null || xdg-open "$report" 2>/dev/null || echo "open $report manually"
  fi
fi

exit $FAIL
