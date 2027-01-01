<?php

declare(strict_types=1);

/**
 * Verifies that publishable monorepo packages declare 100% of their direct
 * runtime PHP package and non-core `ext-*` dependencies in `composer.json`
 * `require`, preventing fatal `Class not found` or undefined function crashes
 * when packages are installed standalone from Packagist (#512).
 */

/**
 * Non-optional PHP 8.4 core extensions that are always compiled into PHP and
 * cannot be disabled via `--disable-*`.
 *
 * @return list<string>
 */
function nonOptionalCorePhpExtensions(): array
{
    return [
        'core',
        'standard',
        'date',
        'pcre',
        'reflection',
        'spl',
        'hash',
        'json',
        'random',
    ];
}

/**
 * Map every loaded internal PHP function name (lowercase) to its extension
 * slug (lowercase).
 *
 * @return array<string, string>
 */
function loadedExtensionFunctionOwners(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $map = [];
    foreach (get_loaded_extensions() as $extension) {
        $reflection = new ReflectionExtension($extension);
        $extSlug = strtolower($extension);
        foreach ($reflection->getFunctions() as $function) {
            $map[strtolower($function->getName())] = $extSlug;
        }
    }

    return $map;
}

/**
 * Map every defined PHP extension constant name (case-sensitive) to its
 * extension slug (lowercase).
 *
 * @return array<string, string>
 */
function loadedExtensionConstantOwners(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $map = [];
    foreach (get_defined_constants(true) as $category => $constants) {
        $extSlug = strtolower($category);
        if ($extSlug === 'user') {
            continue;
        }
        foreach ($constants as $constantName => $_) {
            $map[$constantName] = $extSlug;
        }
    }

    return $map;
}

/**
 * Resolve a fully-qualified class/interface/trait/enum name to its owning
 * Composer package name (e.g. `psr/http-message`, `php-arazzo/arazzo-document`,
 * `composer-runtime-api`) or PHP extension requirement (`ext-dom`).
 */
function resolveSymbolOwnerPackage(string $fqcn, string $repoRoot): ?string
{
    $fqcn = ltrim($fqcn, '\\');
    if ($fqcn === '' || in_array(strtolower($fqcn), ['self', 'static', 'parent'], true)) {
        return null;
    }

    if ($fqcn === 'Composer\\InstalledVersions') {
        return 'composer-runtime-api';
    }

    if (!class_exists($fqcn) && !interface_exists($fqcn) && !trait_exists($fqcn) && !enum_exists($fqcn)) {
        return 'UNLOADABLE:'.$fqcn;
    }

    $reflection = new ReflectionClass($fqcn);
    if ($reflection->isInternal()) {
        $extension = $reflection->getExtensionName();

        return $extension !== false ? 'ext-'.strtolower($extension) : null;
    }

    $file = str_replace('\\', '/', (string) $reflection->getFileName());

    if (preg_match('#/packages/([^/]+)/#', $file, $matches) === 1) {
        $manifestFile = $repoRoot.'/packages/'.$matches[1].'/composer.json';
        if (is_file($manifestFile)) {
            /** @var array{name: string} $manifest */
            $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);

            return $manifest['name'];
        }
    }

    if (preg_match('#/vendor/([^/]+/[^/]+)/#', $file, $matches) === 1) {
        return $matches[1];
    }

    return 'UNKNOWN_OWNER:'.$file;
}

/**
 * Record a dependency violation if `$owner` is an external package or non-core
 * extension absent from `$declaredRequires` (unless an optional `ext-*` is
 * listed in `suggest` and guarded in the file via `function_exists`/`defined`/
 * `extension_loaded`).
 *
 * @param  list<string>  $declaredRequires
 * @param  list<string>  $declaredSuggests
 * @param  array<string, array<string, list<string>>>  $missing
 */
function recordIfUndeclaredDependency(
    ?string $owner,
    string $symbol,
    string $selfPackageName,
    array $declaredRequires,
    string $relativeFile,
    array &$missing,
    array $declaredSuggests = [],
    string $fileContents = '',
): void {
    if ($owner === null || strtolower($owner) === strtolower($selfPackageName)) {
        return;
    }

    if (str_starts_with($owner, 'ext-') && in_array(substr($owner, 4), nonOptionalCorePhpExtensions(), true)) {
        return;
    }

    $ownerLower = strtolower($owner);
    if (in_array($ownerLower, $declaredRequires, true)) {
        return;
    }

    if (str_starts_with($ownerLower, 'ext-') && in_array($ownerLower, $declaredSuggests, true) && isGuardedOptionalExtensionSymbol($symbol, $ownerLower, $fileContents)) {
        return;
    }

    $missing[$owner][$symbol][] = $relativeFile;
}

function isGuardedOptionalExtensionSymbol(string $symbol, string $extOwner, string $fileContents): bool
{
    if ($fileContents === '') {
        return false;
    }

    $extShort = substr($extOwner, 4);
    if (preg_match('/\bextension_loaded\s*\(\s*[\'"]'.preg_quote($extShort, '/').'[\'"]\s*\)/', $fileContents) === 1) {
        return true;
    }

    if (str_ends_with($symbol, '()')) {
        $fn = substr($symbol, 0, -2);

        return preg_match('/\bfunction_exists\s*\(\s*[\'"]'.preg_quote($fn, '/').'[\'"]\s*\)/', $fileContents) === 1;
    }

    return preg_match('/\bdefined\s*\(\s*[\'"]'.preg_quote($symbol, '/').'[\'"]\s*\)/', $fileContents) === 1;
}

/**
 * Audit a single package directory (`packages/<slug>`) and return formatted
 * violation lines for any direct `src/` class, function, or constant usage
 * missing from `composer.json` `require`.
 *
 * @return list<string>
 */
function auditPackageRuntimeDependencies(string $repoRoot, string $packageDir): array
{
    $repoRoot = str_replace('\\', '/', $repoRoot);
    $packageDir = str_replace('\\', '/', $packageDir);
    $manifestPath = $packageDir.'/composer.json';

    /** @var array{name: string, require?: array<string, string>, suggest?: array<string, string>} $manifest */
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $selfName = $manifest['name'];
    $declaredRequires = array_map('strtolower', array_keys($manifest['require'] ?? []));
    $declaredSuggests = array_map('strtolower', array_keys($manifest['suggest'] ?? []));

    $srcDir = $packageDir.'/src';
    if (!is_dir($srcDir)) {
        return [];
    }

    $funcOwners = loadedExtensionFunctionOwners();
    $constOwners = loadedExtensionConstantOwners();
    $alwaysOn = nonOptionalCorePhpExtensions();

    /** @var array<string, array<string, list<string>>> $missing */
    $missing = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $normalizedPath = str_replace('\\', '/', $file->getPathname());
        $relativeFile = str_starts_with($normalizedPath, $repoRoot.'/')
            ? substr($normalizedPath, strlen($repoRoot) + 1)
            : $normalizedPath;

        $fileContents = (string) file_get_contents($file->getPathname());
        $tokens = PhpToken::tokenize($fileContents);
        $count = count($tokens);
        $currentNamespace = '';
        /** @var array<string, string> $useAliases */
        $useAliases = [];
        $braceDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->text === '{') {
                $braceDepth++;

                continue;
            }
            if ($token->text === '}') {
                $braceDepth = max(0, $braceDepth - 1);

                continue;
            }

            if ($token->id === T_NAMESPACE) {
                $j = $i + 1;
                while ($j < $count && $tokens[$j]->isIgnorable()) {
                    $j++;
                }
                if ($j < $count && in_array($tokens[$j]->id, [T_STRING, T_NAME_QUALIFIED], true)) {
                    $currentNamespace = $tokens[$j]->text;
                    $i = $j;
                }

                continue;
            }

            if ($token->id === T_USE) {
                $prev = $i - 1;
                while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
                    $prev--;
                }
                // Skip closure `function () use ($var)`
                if ($prev >= 0 && $tokens[$prev]->text === ')') {
                    continue;
                }

                // Skip trait `use SomeTrait;` inside class/trait/enum bodies
                if ($braceDepth > 0 && ($currentNamespace === '' || $braceDepth > 1)) {
                    // Only treat top-level namespace `use` imports here; in-class trait uses
                    // either reference an imported alias or a same-namespace/FQCN symbol.
                    $isTopLevelNamespaceBlock = false;
                    if ($braceDepth === 1) {
                        // File could use brace-scoped `namespace Foo { use Bar; }`; detect by checking if inside a class.
                        for ($scan = $i - 1; $scan >= 0; $scan--) {
                            if (in_array($tokens[$scan]->id, [T_CLASS, T_TRAIT, T_ENUM], true)) {
                                $isTopLevelNamespaceBlock = false;
                                break;
                            }
                            if ($tokens[$scan]->id === T_NAMESPACE) {
                                $isTopLevelNamespaceBlock = true;
                                break;
                            }
                        }
                    }
                    if (!$isTopLevelNamespaceBlock) {
                        continue;
                    }
                }

                $j = $i + 1;
                while ($j < $count && $tokens[$j]->isIgnorable()) {
                    $j++;
                }

                $importKind = 'class';
                if ($j < $count && $tokens[$j]->id === T_FUNCTION) {
                    $importKind = 'function';
                    $j++;
                } elseif ($j < $count && $tokens[$j]->id === T_CONST) {
                    $importKind = 'const';
                    $j++;
                }

                $raw = '';
                $k = $j;
                while ($k < $count && $tokens[$k]->text !== ';') {
                    if ($tokens[$k]->text === '{') {
                        $braceDepth++;
                    } elseif ($tokens[$k]->text === '}') {
                        $braceDepth = max(0, $braceDepth - 1);
                    }
                    if (!$tokens[$k]->isIgnorable()) {
                        $raw .= $tokens[$k]->id === T_AS ? ' as ' : $tokens[$k]->text;
                    }
                    $k++;
                }

                /** @var list<array{fqcn: string, alias: string}> $entries */
                $entries = [];
                if (preg_match('/^([^\{]+)\{([^\}]+)\}$/', $raw, $groupMatch) === 1) {
                    $prefix = ltrim(trim($groupMatch[1]), '\\');
                    foreach (explode(',', $groupMatch[2]) as $item) {
                        $item = trim($item);
                        if ($item === '') {
                            continue;
                        }
                        $parts = preg_split('/\s+as\s+/i', $item) ?: [$item];
                        $target = ltrim($prefix.trim($parts[0]), '\\');
                        $shortSegments = explode('\\', $target);
                        $alias = isset($parts[1]) ? trim($parts[1]) : end($shortSegments);
                        $entries[] = ['fqcn' => $target, 'alias' => $alias];
                    }
                } else {
                    foreach (explode(',', $raw) as $item) {
                        $item = trim($item);
                        if ($item === '') {
                            continue;
                        }
                        $parts = preg_split('/\s+as\s+/i', $item) ?: [$item];
                        $target = ltrim(trim($parts[0]), '\\');
                        $shortSegments = explode('\\', $target);
                        $alias = isset($parts[1]) ? trim($parts[1]) : end($shortSegments);
                        $entries[] = ['fqcn' => $target, 'alias' => $alias];
                    }
                }

                foreach ($entries as $entry) {
                    $fqcn = $entry['fqcn'];
                    if ($fqcn === '') {
                        continue;
                    }
                    if ($importKind === 'function') {
                        $fnLower = strtolower($fqcn);
                        if (isset($funcOwners[$fnLower]) && !in_array($funcOwners[$fnLower], $alwaysOn, true)) {
                            recordIfUndeclaredDependency(
                                'ext-'.$funcOwners[$fnLower],
                                $fqcn.'()',
                                $selfName,
                                $declaredRequires,
                                $relativeFile,
                                $missing,
                            );
                        }
                    } elseif ($importKind === 'const') {
                        if (isset($constOwners[$fqcn]) && !in_array($constOwners[$fqcn], $alwaysOn, true)) {
                            recordIfUndeclaredDependency(
                                'ext-'.$constOwners[$fqcn],
                                $fqcn,
                                $selfName,
                                $declaredRequires,
                                $relativeFile,
                                $missing,
                            );
                        }
                    } else {
                        $useAliases[$entry['alias']] = $fqcn;
                        $owner = resolveSymbolOwnerPackage($fqcn, $repoRoot);
                        recordIfUndeclaredDependency($owner, $fqcn, $selfName, $declaredRequires, $relativeFile, $missing);
                    }
                }

                $i = $k;

                continue;
            }

            if ($token->id === T_NAME_FULLY_QUALIFIED) {
                $name = ltrim($token->text, '\\');
                $next = $i + 1;
                while ($next < $count && $tokens[$next]->isIgnorable()) {
                    $next++;
                }
                $prev = $i - 1;
                while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
                    $prev--;
                }
                $prevId = $prev >= 0 ? $tokens[$prev]->id : 0;

                if ($next < $count && $tokens[$next]->text === '(' && !in_array($prevId, [T_NEW, T_ATTRIBUTE], true)) {
                    $fnLower = strtolower($name);
                    if (isset($funcOwners[$fnLower]) && !in_array($funcOwners[$fnLower], $alwaysOn, true)) {
                        recordIfUndeclaredDependency(
                            'ext-'.$funcOwners[$fnLower],
                            $name.'()',
                            $selfName,
                            $declaredRequires,
                            $relativeFile,
                            $missing,
                        );
                    }
                } elseif (isset($constOwners[$name]) && !in_array($constOwners[$name], $alwaysOn, true)) {
                    recordIfUndeclaredDependency(
                        'ext-'.$constOwners[$name],
                        $name,
                        $selfName,
                        $declaredRequires,
                        $relativeFile,
                        $missing,
                    );
                } elseif (class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name)) {
                    $owner = resolveSymbolOwnerPackage($name, $repoRoot);
                    recordIfUndeclaredDependency($owner, $name, $selfName, $declaredRequires, $relativeFile, $missing);
                }

                continue;
            }

            if ($token->id === T_NAME_QUALIFIED) {
                $segments = explode('\\', $token->text);
                $head = $segments[0];
                $rest = implode('\\', array_slice($segments, 1));
                $resolved = isset($useAliases[$head])
                    ? $useAliases[$head].'\\'.$rest
                    : ($currentNamespace !== '' ? $currentNamespace.'\\'.$token->text : $token->text);

                if (class_exists($resolved) || interface_exists($resolved) || trait_exists($resolved) || enum_exists($resolved)) {
                    $owner = resolveSymbolOwnerPackage($resolved, $repoRoot);
                    recordIfUndeclaredDependency($owner, $resolved, $selfName, $declaredRequires, $relativeFile, $missing);
                }

                continue;
            }

            if ($token->id === T_STRING) {
                $prev = $i - 1;
                while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
                    $prev--;
                }
                $prevId = $prev >= 0 ? $tokens[$prev]->id : 0;
                if (in_array($prevId, [
                    T_OBJECT_OPERATOR,
                    T_NULLSAFE_OBJECT_OPERATOR,
                    T_DOUBLE_COLON,
                    T_FUNCTION,
                    T_CLASS,
                    T_INTERFACE,
                    T_TRAIT,
                    T_ENUM,
                    T_CONST,
                    T_GOTO,
                ], true)) {
                    continue;
                }

                $next = $i + 1;
                while ($next < $count && $tokens[$next]->isIgnorable()) {
                    $next++;
                }
                $nextText = $next < $count ? $tokens[$next]->text : '';

                // Skip named argument label `argName: ...` (unless ternary `? CONST : ...`)
                if ($nextText === ':') {
                    $isTernary = false;
                    for ($back = $i - 1; $back >= 0; $back--) {
                        $bt = $tokens[$back]->text;
                        if ($bt === '?') {
                            $isTernary = true;
                            break;
                        }
                        if (in_array($bt, ['(', ',', ';', '{', '['], true)) {
                            break;
                        }
                    }
                    if (!$isTernary) {
                        continue;
                    }
                }

                if ($nextText === '(' && !in_array($prevId, [T_NEW, T_ATTRIBUTE], true)) {
                    $fnLower = strtolower($token->text);
                    if (isset($funcOwners[$fnLower]) && !in_array($funcOwners[$fnLower], $alwaysOn, true)) {
                        recordIfUndeclaredDependency(
                            'ext-'.$funcOwners[$fnLower],
                            $token->text.'()',
                            $selfName,
                            $declaredRequires,
                            $relativeFile,
                            $missing,
                            $declaredSuggests,
                            $fileContents,
                        );
                    }
                } elseif (isset($constOwners[$token->text]) && !in_array($constOwners[$token->text], $alwaysOn, true)) {
                    recordIfUndeclaredDependency(
                        'ext-'.$constOwners[$token->text],
                        $token->text,
                        $selfName,
                        $declaredRequires,
                        $relativeFile,
                        $missing,
                        $declaredSuggests,
                        $fileContents,
                    );
                } elseif ($currentNamespace === '' && !isset($useAliases[$token->text])
                    && (class_exists($token->text, false) || interface_exists($token->text, false))) {
                    $owner = resolveSymbolOwnerPackage($token->text, $repoRoot);
                    recordIfUndeclaredDependency($owner, $token->text, $selfName, $declaredRequires, $relativeFile, $missing);
                }
            }
        }
    }

    ksort($missing);
    $violations = [];
    foreach ($missing as $dependency => $symbols) {
        ksort($symbols);
        foreach ($symbols as $symbol => $files) {
            $uniqueFiles = array_values(array_unique($files));
            sort($uniqueFiles);
            $violations[] = sprintf(
                '%s requires "%s" for %s (used in %s)',
                $selfName,
                $dependency,
                $symbol,
                implode(', ', $uniqueFiles),
            );
        }
    }

    return $violations;
}

test('it_declares_all_direct_runtime_dependencies_in_engine', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $violations = auditPackageRuntimeDependencies($repoRoot, $repoRoot.'/packages/engine');

    expect($violations)->toBe([]);
});

test('it_declares_all_direct_runtime_dependencies_across_all_packages', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $manifests = glob($repoRoot.'/packages/*/composer.json') ?: [];
    sort($manifests);

    expect($manifests)->not->toBeEmpty();

    $violations = [];
    foreach ($manifests as $manifestPath) {
        $violations = [
            ...$violations,
            ...auditPackageRuntimeDependencies($repoRoot, dirname($manifestPath)),
        ];
    }

    expect($violations)->toBe([]);
});

/**
 * Collect the lowercase Composer package / `ext-*` names that a directory
 * of PHP files actually references: top-level imports, fully-qualified
 * names, qualified names resolved through imports, and unqualified
 * extension function/constant calls. Owners resolve through the same
 * helpers as the completeness audit above.
 *
 * @return array<string, true> lowercase owner name => true
 */
function collectUsedOwnerPackages(string $dir, string $repoRoot): array
{
    $used = [];
    if (!is_dir($dir)) {
        return $used;
    }

    $funcOwners = loadedExtensionFunctionOwners();
    $constOwners = loadedExtensionConstantOwners();
    $alwaysOn = nonOptionalCorePhpExtensions();

    $addOwner = static function (?string $owner) use (&$used): void {
        if ($owner !== null && $owner !== '') {
            $used[strtolower($owner)] = true;
        }
    };

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $fileContents = (string) file_get_contents($file->getPathname());
        $tokens = PhpToken::tokenize($fileContents);
        $count = count($tokens);
        $namespace = '';
        /** @var array<string, string> $aliases */
        $aliases = [];
        $braceDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->text === '{') {
                $braceDepth++;

                continue;
            }
            if ($token->text === '}') {
                $braceDepth = max(0, $braceDepth - 1);

                continue;
            }

            if ($token->id === T_NAMESPACE) {
                $j = $i + 1;
                while ($j < $count && $tokens[$j]->isIgnorable()) {
                    $j++;
                }
                if ($j < $count && in_array($tokens[$j]->id, [T_STRING, T_NAME_QUALIFIED], true)) {
                    $namespace = $tokens[$j]->text;
                    $i = $j;
                }

                continue;
            }

            if ($token->id === T_USE && $braceDepth === 0) {
                $prev = $i - 1;
                while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
                    $prev--;
                }
                if ($prev >= 0 && $tokens[$prev]->text === ')') {
                    continue;
                }

                $j = $i + 1;
                while ($j < $count && $tokens[$j]->isIgnorable()) {
                    $j++;
                }
                $kind = 'class';
                if ($j < $count && $tokens[$j]->id === T_FUNCTION) {
                    $kind = 'function';
                    $j++;
                } elseif ($j < $count && $tokens[$j]->id === T_CONST) {
                    $kind = 'const';
                    $j++;
                }

                $raw = '';
                $k = $j;
                while ($k < $count && $tokens[$k]->text !== ';') {
                    if (!$tokens[$k]->isIgnorable()) {
                        $raw .= $tokens[$k]->id === T_AS ? ' as ' : $tokens[$k]->text;
                    }
                    $k++;
                }

                $entries = [];
                if (preg_match('/^([^\{]+)\{([^\}]+)\}$/', $raw, $groupMatch) === 1) {
                    $prefix = ltrim(trim($groupMatch[1]), '\\');
                    foreach (explode(',', $groupMatch[2]) as $item) {
                        $item = trim($item);
                        if ($item === '') {
                            continue;
                        }
                        $parts = preg_split('/\s+as\s+/i', $item) ?: [$item];
                        $target = ltrim($prefix.trim($parts[0]), '\\');
                        $segments = explode('\\', $target);
                        $entries[] = [$target, isset($parts[1]) ? trim($parts[1]) : end($segments)];
                    }
                } else {
                    foreach (explode(',', $raw) as $item) {
                        $item = trim($item);
                        if ($item === '') {
                            continue;
                        }
                        $parts = preg_split('/\s+as\s+/i', $item) ?: [$item];
                        $target = ltrim(trim($parts[0]), '\\');
                        $segments = explode('\\', $target);
                        $entries[] = [$target, isset($parts[1]) ? trim($parts[1]) : end($segments)];
                    }
                }

                foreach ($entries as [$fqcn, $alias]) {
                    if ($kind === 'function') {
                        $owner = $funcOwners[strtolower($fqcn)] ?? null;
                        if ($owner !== null && !in_array($owner, $alwaysOn, true)) {
                            $addOwner('ext-'.$owner);
                        }
                    } elseif ($kind === 'const') {
                        $owner = $constOwners[$fqcn] ?? null;
                        if ($owner !== null && !in_array($owner, $alwaysOn, true)) {
                            $addOwner('ext-'.$owner);
                        }
                    } elseif ($fqcn !== '') {
                        $aliases[$alias] = $fqcn;
                        $addOwner(resolveSymbolOwnerPackage($fqcn, $repoRoot));
                    }
                }

                $i = $k;

                continue;
            }

            if ($token->id === T_NAME_FULLY_QUALIFIED) {
                $name = ltrim($token->text, '\\');
                $next = $i + 1;
                while ($next < $count && $tokens[$next]->isIgnorable()) {
                    $next++;
                }
                if ($next < $count && $tokens[$next]->text === '(') {
                    $owner = $funcOwners[strtolower($name)] ?? null;
                    if ($owner !== null && !in_array($owner, $alwaysOn, true)) {
                        $addOwner('ext-'.$owner);
                    }
                } elseif (isset($constOwners[$name]) && !in_array($constOwners[$name], $alwaysOn, true)) {
                    $addOwner('ext-'.$constOwners[$name]);
                } elseif (class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name)) {
                    $addOwner(resolveSymbolOwnerPackage($name, $repoRoot));
                }

                continue;
            }

            if ($token->id === T_NAME_QUALIFIED) {
                $segments = explode('\\', $token->text);
                $head = $segments[0];
                $rest = implode('\\', array_slice($segments, 1));
                $resolved = isset($aliases[$head])
                    ? $aliases[$head].'\\'.$rest
                    : ($namespace !== '' ? $namespace.'\\'.$token->text : $token->text);
                if (class_exists($resolved) || interface_exists($resolved) || trait_exists($resolved) || enum_exists($resolved)) {
                    $addOwner(resolveSymbolOwnerPackage($resolved, $repoRoot));
                }

                continue;
            }

            if ($token->id === T_STRING) {
                $prev = $i - 1;
                while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
                    $prev--;
                }
                $prevId = $prev >= 0 ? $tokens[$prev]->id : 0;
                if (in_array($prevId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_CONST], true)) {
                    continue;
                }
                $next = $i + 1;
                while ($next < $count && $tokens[$next]->isIgnorable()) {
                    $next++;
                }
                if ($next < $count && $tokens[$next]->id === T_DOUBLE_COLON && class_exists($token->text)) {
                    // Unqualified global class reference, e.g. `Mockery::mock(...)`
                    // with no import — resolves through the global fallback.
                    $addOwner(resolveSymbolOwnerPackage($token->text, $repoRoot));
                } elseif ($next < $count && $tokens[$next]->text === '(' && !in_array($prevId, [T_NEW, T_ATTRIBUTE], true)) {
                    $owner = $funcOwners[strtolower($token->text)] ?? null;
                    if ($owner !== null && !in_array($owner, $alwaysOn, true)) {
                        $addOwner('ext-'.$owner);
                    }
                } elseif (isset($constOwners[$token->text]) && !in_array($constOwners[$token->text], $alwaysOn, true)) {
                    $addOwner('ext-'.$constOwners[$token->text]);
                }
            }
        }
    }

    return $used;
}

/**
 * Reverse of the completeness audit (#522): every declared dependency must
 * be used — `require` entries in `src/`, `require-dev` entries in `src/`
 * or `tests/`. Tooling binaries that never appear as class references
 * (Pest, PHPStan, Pint, Larastan) are skipped. An entry that is declared
 * in `require` but only used by tests belongs in `require-dev`.
 *
 * @param  array<string, list<string>>  $allowlist  package slug => deps whose src-unused state is deliberate
 * @return list<string>
 */
function auditPackageUnusedDependencies(string $repoRoot, string $packageDir, array $allowlist): array
{
    $slug = basename($packageDir);
    /** @var array{name: string, require?: array<string, string>, require-dev?: array<string, string>} $manifest */
    $manifest = json_decode((string) file_get_contents($packageDir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $selfName = strtolower($manifest['name']);
    $allowed = array_map('strtolower', $allowlist[$slug] ?? []);

    $srcUsed = collectUsedOwnerPackages($packageDir.'/src', $repoRoot);
    $testsUsed = collectUsedOwnerPackages($packageDir.'/tests', $repoRoot);

    $tooling = [
        'pestphp/pest', 'pestphp/pest-plugin-arch', 'phpstan/phpstan',
        'phpstan/phpstan-deprecation-rules', 'phpstan/phpstan-phpunit',
        'laravel/pint', 'larastan/larastan',
    ];

    $violations = [];
    foreach ($manifest['require'] ?? [] as $dep => $constraint) {
        $depLower = strtolower($dep);
        if ($depLower === 'php' || $depLower === $selfName) {
            continue;
        }
        if (in_array($depLower, $allowed, true)) {
            continue;
        }
        if (!isset($srcUsed[$depLower])) {
            $where = isset($testsUsed[$depLower]) ? 'used only in tests/ — move to require-dev' : 'not used at all — remove it';
            $violations[] = sprintf('%s declares "%s" (%s) in require but %s', $manifest['name'], $dep, $constraint, $where);
        }
    }

    foreach ($manifest['require-dev'] ?? [] as $dep => $constraint) {
        $depLower = strtolower($dep);
        if ($depLower === 'php' || in_array($depLower, $tooling, true)) {
            continue;
        }
        if (!isset($srcUsed[$depLower]) && !isset($testsUsed[$depLower])) {
            $violations[] = sprintf('%s declares "%s" (%s) in require-dev but never uses it', $manifest['name'], $dep, $constraint);
        }
    }

    // Anti-rot: an allowlist entry whose dep is no longer declared in
    // require (e.g. after #513 converts arazzo-core) must be removed.
    foreach ($allowed as $depLower) {
        $declared = array_map('strtolower', array_keys($manifest['require'] ?? []));
        if (!in_array($depLower, $declared, true)) {
            $violations[] = sprintf('%s allowlist entry "%s" is no longer in require — remove the exemption', $manifest['name'], $depLower);
        }
    }

    return $violations;
}

test('it_declares_no_unused_dependencies_across_all_packages', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $manifests = glob($repoRoot.'/packages/*/composer.json') ?: [];
    sort($manifests);

    expect($manifests)->not->toBeEmpty();

    // Deliberate src-unused `require` entries. Expires with #513, which
    // converts arazzo-core into a metapackage that bundles these.
    $allowlist = [
        'core' => ['php-arazzo/arazzo-engine', 'php-arazzo/arazzo-protocol-asyncapi', 'php-arazzo/arazzo-protocol-http'],
    ];

    $violations = [];
    foreach ($manifests as $manifestPath) {
        $violations = [
            ...$violations,
            ...auditPackageUnusedDependencies($repoRoot, dirname($manifestPath), $allowlist),
        ];
    }

    expect($violations)->toBe([]);
});
