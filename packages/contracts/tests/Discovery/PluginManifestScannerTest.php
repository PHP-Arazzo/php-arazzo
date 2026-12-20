<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Contracts\Discovery;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Discovery\PluginManifestScanner;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * @param  array<string, string>  $files  relative path => contents
 */
function scannerFixturePackage(string $baseDir, string $packageDir, array $pluginEntries, array $files): string
{
    $dir = $baseDir.'/'.$packageDir;
    if (!is_dir($dir)) {
        mkdir($dir, 0o777, true);
    }
    file_put_contents($dir.'/composer.json', (string) json_encode([
        'name' => $packageDir,
        'extra' => ['arazzo' => ['plugins' => $pluginEntries]],
    ]));

    foreach ($files as $relative => $contents) {
        $path = $dir.'/'.$relative;
        $parent = dirname($path);
        if (!is_dir($parent)) {
            mkdir($parent, 0o777, true);
        }
        file_put_contents($path, $contents);
    }

    return $dir;
}

function scannerPluginSource(string $namespace, string $class): string
{
    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace};

        use Alama\\Arazzo\\Contracts\\Attributes\\AsValidationRulePlugin;

        #[AsValidationRulePlugin]
        final class {$class} {}
        PHP;
}

function scannerRemoveTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    /** @var SplFileInfo $entry */
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            @chmod($entry->getPathname(), 0o777);
            @rmdir($entry->getPathname());

            continue;
        }

        @unlink($entry->getPathname());
    }

    @rmdir($dir);
}

beforeEach(function (): void {
    $this->scannerDir = sys_get_temp_dir().'/arazzo-scanner-'.bin2hex(random_bytes(6));
    mkdir($this->scannerDir, 0o777, true);
});

afterEach(function (): void {
    scannerRemoveTree($this->scannerDir);
    PluginDiscovery::reset();
});

// S1 (R1, Flexible): root-app plugin in Acme\ namespace overrides Alama\ default plugin
it('orders core packages before consumer overrides', function (string $thirdPartyNs, string $rootNs): void {
    $core = scannerFixturePackage($this->scannerDir, 'php-arazzo/arazzo-document', ['src/Plugins'], [
        'src/Plugins/CoreRule.php' => scannerPluginSource('Alama\\Arazzo\\Document\\Plugins', 'CoreRule'),
    ]);
    $thirdParty = scannerFixturePackage($this->scannerDir, 'vendorco/rules', ['src'], [
        'src/VendorRule.php' => scannerPluginSource($thirdPartyNs.'\\Rules', 'VendorRule'),
    ]);
    $root = scannerFixturePackage($this->scannerDir, 'consumer/app', ['app/Plugins'], [
        'app/Plugins/CustomRule.php' => scannerPluginSource($rootNs.'\\Plugins', 'CustomRule'),
    ]);

    // Composer lists the root package among installed packages too; input order is deliberately shuffled.
    $classes = PluginManifestScanner::scanPackages(
        ['consumer/app' => $root, 'vendorco/rules' => $thirdParty, 'php-arazzo/arazzo-document' => $core],
        'consumer/app',
        $root,
    );

    expect($classes)->toBe([
        'Alama\\Arazzo\\Document\\Plugins\\CoreRule',
        $thirdPartyNs.'\\Rules\\VendorRule',
        $rootNs.'\\Plugins\\CustomRule',
    ]);
})->with([
    'Acme root override sorting before Alama' => ['Zeta', 'Acme'],
    'Zeta root override sorting after Alama' => ['Acme', 'Zeta'],
]);

it('sorts packages alphabetically within each tier and classes within each package', function (): void {
    $coreB = scannerFixturePackage($this->scannerDir, 'php-arazzo/arazzo-zeta', ['src'], [
        'src/B.php' => scannerPluginSource('Alama\\Zeta', 'B'),
        'src/A.php' => scannerPluginSource('Alama\\Zeta', 'A'),
    ]);
    $coreA = scannerFixturePackage($this->scannerDir, 'php-arazzo/arazzo-alpha', ['src'], [
        'src/Z.php' => scannerPluginSource('Alama\\Alpha', 'Z'),
    ]);
    $vendorB = scannerFixturePackage($this->scannerDir, 'beta/pkg', ['src'], [
        'src/Rule.php' => scannerPluginSource('Beta', 'Rule'),
    ]);
    $vendorA = scannerFixturePackage($this->scannerDir, 'alpha/pkg', ['src'], [
        'src/Rule.php' => scannerPluginSource('Alpha', 'Rule'),
    ]);

    $classes = PluginManifestScanner::scanPackages(
        ['beta/pkg' => $vendorB, 'php-arazzo/arazzo-zeta' => $coreB, 'alpha/pkg' => $vendorA, 'php-arazzo/arazzo-alpha' => $coreA],
        '__root__',
        null,
    );

    expect($classes)->toBe(['Alama\\Alpha\\Z', 'Alama\\Zeta\\A', 'Alama\\Zeta\\B', 'Alpha\\Rule', 'Beta\\Rule']);
});

it('keeps the root package last even when named under php-arazzo and deduplicates toward later tiers', function (): void {
    $core = scannerFixturePackage($this->scannerDir, 'php-arazzo/arazzo-document', ['src'], [
        'src/CoreRule.php' => scannerPluginSource('Alama\\Core', 'CoreRule'),
    ]);
    $vendor = scannerFixturePackage($this->scannerDir, 'acme/extension', ['src'], [
        'src/ExtRule.php' => scannerPluginSource('Acme\\Ext', 'ExtRule'),
    ]);
    $root = scannerFixturePackage($this->scannerDir, 'php-arazzo/custom-app', ['src', 'Alama\\Core\\CoreRule'], [
        'src/AppRule.php' => scannerPluginSource('Acme\\App', 'AppRule'),
    ]);

    $classes = PluginManifestScanner::scanPackages(
        [
            'php-arazzo/custom-app' => $root,
            'php-arazzo/arazzo-document' => $core,
            'acme/extension' => $vendor,
        ],
        'php-arazzo/custom-app',
        $root,
    );

    expect($classes)->toBe([
        'Acme\\Ext\\ExtRule',
        'Acme\\App\\AppRule',
        'Alama\\Core\\CoreRule',
    ]);
});

// S2 (R2, Reliable): PluginManifestScanner discovers readonly final classes and FQN/indented attributes safely
it('discovers all valid php84 plugin declarations and skips abstract', function (): void {
    $ns = 'ScannerS2\\Plugins';
    $files = [
        'ReadonlyFinal.php' => <<<'PHP'
            <?php

            namespace ScannerS2\Plugins;

                #[\Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin]
                readonly final class ReadonlyFinal {}
            PHP,
        'FinalReadonly.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin as Rule;

            /** Docblock between attribute and class. */
            #[Rule]
            final readonly class FinalReadonly {}
            PHP,
        'Grouped.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
            use Attribute;

            #[Attribute(Attribute::TARGET_CLASS), AsValidationRulePlugin(phase: null)]
            class Grouped
            {
                public function __construct(public readonly string $suffix = 'default') {}
            }
            PHP,
        'Stacked.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes;

            #[\AllowDynamicProperties]
            #[Attributes\AsValidationRulePlugin]
            final class Stacked {}
            PHP,
        'GroupUseImport.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use function strlen;
            use const PHP_EOL;
            use Alama\Arazzo\Contracts\Attributes\{AsProtocolPlugin, AsValidationRulePlugin as GroupedRule};

            #[GroupedRule]
            final class GroupUseImport
            {
                public function helper(): string
                {
                    $x = PHP_EOL;
                    $fn = static function () use ($x): int {
                        return strlen($x);
                    };

                    return (string) $fn();
                }
            }
            PHP,
        'NestedAttrArgs.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            #[SomeMeta(['targets' => [NestedAttrArgs::class, [1, 2]]]), AsValidationRulePlugin]
            final class NestedAttrArgs {}
            PHP,
        'AbstractBase.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            #[AsValidationRulePlugin]
            abstract class AbstractBase {}

            final class PlainAfterAbstract {}
            PHP,
        'ReadonlyAbstractBase.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            #[AsValidationRulePlugin]
            readonly abstract class ReadonlyAbstractBase {}
            PHP,
        'NotAPluginInterface.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            #[AsValidationRulePlugin]
            interface NotAPluginInterface {}
            PHP,
        'NotAPluginTrait.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            #[AsValidationRulePlugin]
            trait NotAPluginTrait {}
            PHP,
        'NotAPluginEnum.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            #[AsValidationRulePlugin]
            enum NotAPluginEnum: string { case A = 'a'; }
            PHP,
        'MethodAttributeOnly.php' => <<<'PHP'
            <?php
            namespace ScannerS2\Plugins;

            use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

            final class MethodAttributeOnly
            {
                #[AsValidationRulePlugin]
                public function handle(): string
                {
                    $anon = new #[AsValidationRulePlugin] class {};

                    return MethodAttributeOnly::class.$anon::class;
                }
            }
            PHP,
        'readme.txt' => '#[AsValidationRulePlugin] class NotPhp {}',
    ];
    $package = scannerFixturePackage($this->scannerDir, 'consumer/app', ['src\\Plugins'], array_combine(
        array_map(static fn (string $name): string => 'src/Plugins/'.$name, array_keys($files)),
        array_values($files),
    ));

    $classes = PluginManifestScanner::scanPackages([], 'consumer/app', $package);

    expect($classes)->toBe([
        $ns.'\\FinalReadonly',
        $ns.'\\GroupUseImport',
        $ns.'\\Grouped',
        $ns.'\\NestedAttrArgs',
        $ns.'\\ReadonlyFinal',
        $ns.'\\Stacked',
    ]);

    foreach (glob($package.'/src/Plugins/*.php') ?: [] as $file) {
        require_once $file;
    }

    PluginDiscovery::overrideClasses([...$classes, $ns.'\\AbstractBase']);
    $instances = PluginDiscovery::instantiate(AsValidationRulePlugin::class);

    expect(array_map(static fn (object $plugin): string => $plugin::class, $instances))->toBe($classes);
});

it('handles bracketed namespaces and unnamespaced plugin classes', function (): void {
    $package = scannerFixturePackage($this->scannerDir, 'consumer/app', ['src'], [
        'src/Bracketed.php' => <<<'PHP'
            <?php
            namespace ScannerBracketed\One {
                use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;

                #[AsValidationRulePlugin]
                final class First {}
            }
            namespace {
                #[\Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin]
                final class GlobalScannerPlugin {}
            }
            PHP,
    ]);

    expect(PluginManifestScanner::scanPackages([], 'consumer/app', $package))->toBe([
        'GlobalScannerPlugin',
        'ScannerBracketed\\One\\First',
    ]);
});

it('handles relative namespace attributes, comma/group use clauses, top-level ::class, and malformed files safely', function (): void {
    $package = scannerFixturePackage($this->scannerDir, 'consumer/app', ['src'], [
        'src/RelativeAttr.php' => <<<'PHP'
            <?php
            namespace Alama\Arazzo\Contracts\Attributes;

            #[namespace\AsValidationRulePlugin]
            final class RelativeAttrPlugin {}
            PHP,
        'src/MixedUses.php' => <<<'PHP'
            <?php
            namespace ScannerEdge;

            use DateTimeImmutable, Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin as CommaRule;
            use Alama\Arazzo\Contracts\Attributes\{
                function trim,
                const PHP_EOL,
                AsProtocolPlugin,
            };

            $ref = DateTimeImmutable::class;
            $closure = static function () use ($ref): string {
                return $ref;
            };

            #[CommaRule]
            final class MixedUsesPlugin {}
            PHP,
        'src/NoAttributes.php' => "<?php\nnamespace ScannerEdge;\nfinal class Plain {}\n",
        'src/Truncated.php' => "<?php\nnamespace ScannerEdge;\n#[AsValidationRulePlugin(\n",
    ]);

    expect(PluginManifestScanner::scanPackages([], 'consumer/app', $package))->toBe([
        'Alama\\Arazzo\\Contracts\\Attributes\\RelativeAttrPlugin',
        'ScannerEdge\\MixedUsesPlugin',
    ]);
});

it('normalizes leading backslashes on explicit class-name entries and Windows separators on paths', function (): void {
    $package = scannerFixturePackage(
        $this->scannerDir,
        'consumer/app',
        ['\\Acme\\Explicit\\Rule', '\\src\\Plugins\\One.php', 'src\\Missing.php', '\\'],
        [
            'src/Plugins/One.php' => scannerPluginSource('Acme\\Plugins', 'One'),
        ],
    );

    expect(PluginManifestScanner::scanPackages([], 'consumer/app', $package))
        ->toBe(['Acme\\Explicit\\Rule', 'Acme\\Plugins\\One']);
});

it('skips unreadable directories, broken symlinks, circular symlinks, and missing entries without throwing', function (): void {
    $package = scannerFixturePackage($this->scannerDir, 'consumer/app', ['src', 'missing-dir'], [
        'src/Good.php' => scannerPluginSource('Acme\\Guarded', 'Good'),
        'src/locked/Hidden.php' => scannerPluginSource('Acme\\Guarded', 'Hidden'),
    ]);
    @symlink($package.'/src/does-not-exist.php', $package.'/src/Broken.php');
    @symlink($package.'/src', $package.'/src/loop');
    chmod($package.'/src/locked', 0o000);

    try {
        $classes = PluginManifestScanner::scanPackages([], 'consumer/app', $package);
    } finally {
        chmod($package.'/src/locked', 0o777);
    }

    expect($classes)->toContain('Acme\\Guarded\\Good')
        ->and($classes)->not->toContain('Acme\\Guarded\\Broken');
});
