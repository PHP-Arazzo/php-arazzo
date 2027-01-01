<?php

declare(strict_types=1);

namespace ArazzoDocs;

/**
 * Composer packages that hold the split-out core source (contracts, expression,
 * document, runtime, events, runner, cli). `packages/core`
 * itself is now an empty aggregator package: its src/ is a placeholder (see
 * .gitkeep) and its tests/ holds only cross-cutting
 * integration/architecture/conformance suites, so callers that need real source
 * or per-package unit tests must scan these instead.
 *
 * @var list<string>
 */
const CORE_SRC_PACKAGES = ['contracts', 'expression', 'document', 'sources', 'engine', 'runner', 'cli', 'protocol-asyncapi', 'protocol-http', 'protocol-mqtt', 'protocol-rpc', 'protocol-soap', 'core'];

/**
 * Real cross-package dependency direction, bottom (most depended-upon) to top
 * (most dependent), read directly from each package's composer.json `require`:
 * contracts <- {expression, document, sources} <- engine <- protocol-* <-
 * runner <- core <- cli. A package may
 * only import from packages strictly below it in this list; an import pointing
 * the other way is a layering violation.
 *
 * @var list<string>
 */
const PACKAGE_LAYER_ORDER = ['contracts', 'expression', 'sources', 'document', 'engine', 'protocol-asyncapi', 'protocol-http', 'protocol-mqtt', 'protocol-rpc', 'protocol-soap', 'runner', 'core', 'cli'];

/**
 * Namespace segment each package claims, used to render package-qualified
 * namespace labels (`Alama\Arazzo\{Package}\{SubNamespace}`).
 *
 * @var array<string, string> package slug => namespace segment
 */
const PACKAGE_NAMESPACE = [
    'contracts' => 'Contracts',
    'expression' => 'Expression',
    'document' => 'Document',
    'sources' => 'Sources',
    'engine' => 'Engine',
    'runner' => 'Runner',
    'cli' => 'Cli',
    'protocol-asyncapi' => 'Protocol\\AsyncApi',
    'protocol-http' => 'Protocol\\Http',
    'protocol-mqtt' => 'Protocol\\Mqtt',
    'protocol-rpc' => 'Protocol\\Rpc',
    'protocol-soap' => 'Protocol\\Soap',
    'core' => '',
];

/**
 * Owning package (composer slug) of each core module (first dir under a package's
 * src/). This is only the fallback for renderers that lost the package; the
 * authoritative source is the directory a file was scanned from, and renderers
 * working on flat lists must key on packageKey() rather than this, because the
 * D0 split gave both arazzo-document and arazzo-sources a Validator module.
 *
 * @var array<string, string> module => package slug
 */
const MODULE_PACKAGE_MAP = [
    'Contracts' => 'contracts',
    'Dependency' => 'contracts',
    'Spec' => 'contracts',
    'Support' => 'contracts',
    'Criteria' => 'expression',
    'Expression' => 'expression',
    'Normalizer' => 'sources',
    'Parser' => 'document',
    'Resolver' => 'sources',
    'Async' => 'runner',
    'Events' => 'events',
    'Execution' => 'runner',
    'Infrastructure' => 'runtime',
    'Jobs' => 'runner',
    'Policy' => 'runtime',
    'Protocol' => 'runner',
    'Runner' => 'runner',
    'State' => 'runtime',
    'Telemetry' => 'runtime',
    'Engine' => 'engine',
    'Console' => 'cli',
    'Generator' => 'cli',
    'Renderer' => 'cli',
];

final class ScannedFile
{
    /**
     * @param  string  $package  owning composer package slug — 'contracts',
     *                           'expression', 'document', 'runner', 'cli', or
     *                           'laravel'. This is the real package boundary;
     *                           $path/module is only the first directory under
     *                           that package's own src/ and says nothing about
     *                           which composer package a file lives in.
     * @param  list<string>  $uses  normalized FQCNs
     * @param  list<string>  $useStatements  raw statements incl. aliases ("X\Y as Z")
     */
    public function __construct(
        public readonly string $path,
        public readonly string $relativeDir,
        public readonly string $namespace,
        public readonly string $className,
        public readonly bool $isInterface,
        public readonly array $uses,
        public readonly array $useStatements,
        public readonly string $content,
        public readonly string $package = '',
    ) {}
}

/**
 * Namespace segment a module claims, e.g. module `Execution` -> `Runner`.
 * Mirrors the actual package.getName => PACKAGE_NAMESPACE mapping.
 */
function modulePackageSegment(string $module): string
{
    return PACKAGE_NAMESPACE[MODULE_PACKAGE_MAP[$module] ?? ''] ?? $module;
}

/**
 * Full package-qualified namespace label for a scanned core module, e.g.
 * module `Execution` -> `Alama\Arazzo\Runner\Execution`.
 */
function moduleNamespace(string $module): string
{
    return 'Alama\\Arazzo\\'.modulePackageSegment($module).'\\'.$module;
}

/**
 * Package-qualified scan key, e.g. `expression:Ast` or `runner:_`. Bare
 * module names collide across packages (`State` lives in both contracts and
 * runner; every package has a `_` root), so renderers must key on this.
 */
function packageKey(string $package, string $module): string
{
    return $package.':'.$module;
}

/**
 * Display label for a scanned module, derived from the file's real namespace
 * (ground truth from the scanner) instead of the hardcoded
 * MODULE_PACKAGE_MAP fallback in moduleNamespace().
 */
function moduleLabel(string $package, string $module, string $namespace): string
{
    if ($module === '_') {
        return $namespace !== '' ? $namespace : 'Alama\\Arazzo';
    }

    return $namespace;
}

/**
 * Owning module of a scanned file: first directory under its package's src/
 * (or `_` for package roots). Inverse of Scanner::scan()'s grouping, so
 * renderers working on flat file lists can recover the module without
 * guessing from namespaces.
 */
function fileModule(ScannedFile $file): string
{
    if ($file->relativeDir === '') {
        return '_';
    }
    $pos = strpos($file->relativeDir, '/');

    return $pos === false ? $file->relativeDir : substr($file->relativeDir, 0, $pos);
}

/**
 * True when the type declaration carries an `@internal` docblock (the public
 * API convention for "hidden from the advertised contract, stays in place for
 * composition-root wiring"). Only the docblock immediately preceding the
 * primary class/interface/enum/trait declaration counts — `@internal`
 * sprinkled on methods does not hide the containing type.
 */
function hasInternalDocblock(string $content): bool
{
    if (!str_contains($content, '@internal')) {
        return false;
    }
    if (preg_match('/^(?:abstract\s+|final\s+|readonly\s+)*(?:class|interface|enum|trait)\s+\w+/m', $content, $m, PREG_OFFSET_CAPTURE) !== 1) {
        return false;
    }
    $lead = substr($content, 0, $m[0][1]);

    return preg_match('/\/\*\*.*?\*\/(?:\s*#\[[^\]]*\]\s*)*$/s', $lead, $block) === 1
        && str_contains($block[0], '@internal');
}

/**
 * Flatten per-package scans into one deterministic file list: packages in
 * layer order (bottom first), modules alphabetical, files by FQCN.
 *
 * @param  array<string, array<string, list<ScannedFile>>>  $scans
 * @return list<ScannedFile>
 */
function flattenScans(array $scans): array
{
    $order = array_flip(PACKAGE_LAYER_ORDER);
    $packages = array_keys($scans);
    usort($packages, fn (string $a, string $b): int => ($order[$a] ?? 999) <=> ($order[$b] ?? 999) ?: strcmp($a, $b));

    $flat = [];
    foreach ($packages as $package) {
        $modules = $scans[$package];
        ksort($modules);
        foreach ($modules as $files) {
            foreach ($files as $file) {
                $flat[] = $file;
            }
        }
    }
    usort($flat, function (ScannedFile $a, ScannedFile $b) use ($order): int {
        $rank = ($order[$a->package] ?? 999) <=> ($order[$b->package] ?? 999);
        if ($rank !== 0) {
            return $rank;
        }

        return strcmp($a->namespace.'\\'.$a->className, $b->namespace.'\\'.$b->className);
    });

    return $flat;
}

/**
 * Real layering order (bottom to top) derived from each package's
 * composer.json `require`: fewer `alama/*` dependencies means a lower layer.
 * Falls back to PACKAGE_LAYER_ORDER when composer files are unreadable, so
 * output stays deterministic in any checkout.
 *
 * @return list<string>
 */
function packageLayerOrder(string $root): array
{
    $slugs = PACKAGE_LAYER_ORDER;
    $direct = [];
    foreach ($slugs as $slug) {
        $json = json_decode((string) @file_get_contents($root.'/packages/'.$slug.'/composer.json'), true);
        $require = array_keys(is_array($json['require'] ?? null) ? $json['require'] : []);
        $deps = [];
        foreach ($require as $req) {
            if (str_starts_with($req, 'php-arazzo/arazzo-') && $req !== 'php-arazzo/arazzo-'.$slug) {
                $deps[] = substr($req, strlen('php-arazzo/arazzo-'));
            }
        }
        $direct[$slug] = $deps;
    }

    $counts = [];
    foreach ($slugs as $slug) {
        $visited = [];
        $queue = $direct[$slug];
        while ($queue !== []) {
            $dep = array_shift($queue);
            if (isset($visited[$dep])) {
                continue;
            }
            $visited[$dep] = true;
            foreach ($direct[$dep] ?? [] as $nested) {
                if (!isset($visited[$nested])) {
                    $queue[] = $nested;
                }
            }
        }
        $counts[$slug] = count($visited);
    }

    usort($slugs, fn (string $a, string $b): int => $counts[$a] <=> $counts[$b]);

    return $slugs;
}

final class Scanner
{
    /**
     * @param  string  $package  owning composer package slug, e.g. 'contracts',
     *                           'runner', 'laravel'. Stamped onto every
     *                           ScannedFile so callers can group/analyze by real
     *                           package boundary instead of by bare module name.
     * @return array<string, list<ScannedFile>> module name => files
     */
    public static function scan(string $srcDir, string $namespacePrefix, string $package = ''): array
    {
        $modules = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $scanned = self::scanFile($file->getPathname(), $srcDir, $namespacePrefix, $package);
            $modules[$scanned->path === '' ? '_' : $scanned->path][] = $scanned;
        }

        ksort($modules);
        foreach ($modules as &$files) {
            usort(
                $files,
                static fn (ScannedFile $a, ScannedFile $b): int => strcmp($a->namespace.'\\'.$a->className, $b->namespace.'\\'.$b->className)
                    ?: strcmp($a->relativeDir, $b->relativeDir),
            );
        }
        unset($files);

        return $modules;
    }

    private static function scanFile(string $pathname, string $srcDir, string $namespacePrefix, string $package): ScannedFile
    {
        $content = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($pathname));
        $normalizedPath = str_replace('\\', '/', $pathname);
        $normalizedSrcDir = rtrim(str_replace('\\', '/', $srcDir), '/');
        $relative = str_replace($normalizedSrcDir.'/', '', $normalizedPath);

        preg_match('/^namespace\s+([^;]+);/m', $content, $nsMatches);
        $namespace = trim($nsMatches[1] ?? $namespacePrefix);

        preg_match('/^(?:abstract\s+|final\s+|readonly\s+)*(?:class|interface|enum|trait)\s+(\w+)/m', $content, $classMatches);
        $className = $classMatches[1] ?? basename($pathname, '.php');

        // module = first directory under src/ (or "_" for src root)
        $parts = explode('/', $relative);
        $module = count($parts) > 1 ? $parts[0] : '_';

        preg_match_all('/^use\s+([^;]+);/m', $content, $useMatches);

        $uses = [];
        $useStatements = [];
        foreach ($useMatches[1] as $statement) {
            $useStatements[] = trim($statement);
            $fqcn = trim(preg_replace('/\s+as\s+\w+$/', '', trim($statement)) ?? $statement);
            if (!str_starts_with($fqcn, 'Alama\\Arazzo\\')) {
                continue;
            }
            $uses[] = $fqcn;
        }

        return new ScannedFile(
            path: $module,
            relativeDir: implode('/', array_slice($parts, 0, -1)),
            namespace: $namespace,
            className: $className,
            isInterface: (bool) preg_match('/^interface\s+\w+/m', $content),
            uses: $uses,
            useStatements: $useStatements,
            content: $content,
            package: $package,
        );
    }
}
