<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Config\ConfigArrayMapper;
use Alama\Arazzo\Cli\Config\ConfigFileReader;
use Alama\Arazzo\Cli\Config\ObjectPolicyPathRule;
use Alama\Arazzo\Cli\Config\OptionalProtocolPathRule;
use Alama\Arazzo\Cli\Config\PolicyObjectBinder;
use Alama\Arazzo\Cli\Config\PolicyOverrideParser;
use Alama\Arazzo\Cli\Config\PolicyPathBinder;
use Alama\Arazzo\Cli\Config\PolicyValueParser;
use Alama\Arazzo\Cli\Config\ProtocolConfig;
use Alama\Arazzo\Cli\Config\ProtocolPolicyApplier;
use Alama\Arazzo\Cli\Config\SourceConfigMapper;
use Alama\Arazzo\Cli\Config\SpecialPolicyPathRule;
use Alama\Arazzo\Cli\Enum\CliProfile;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Validation\Severity;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

function makeEdgeConfigDir(string $prefix = 'arazzo_cfg_edge_'): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(5));
    mkdir($dir, 0o777, true);

    return $dir;
}

function cleanEdgeConfigDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir.DIRECTORY_SEPARATOR.$entry;
        @chmod($path, 0o755);
        is_dir($path) ? cleanEdgeConfigDir($path) : @unlink($path);
    }

    @rmdir($dir);
}

it('covers ConfigArrayMapper, SourceConfigMapper, and ConfigFileReader edge and error paths', function (): void {
    $mapper = new ConfigArrayMapper();

    // Root schema / legacy scalar / empty section & nested empty subsection handling
    $mapped = $mapper->map([
        '$schema' => 'https://example.com/schema.json',
        'conformance' => true,
        'strict' => false,
        'http' => ['network' => []],
    ]);
    expect($mapped->document->validation->strict)->toBeFalse()
        ->and($mapped->document->validation->conformance)->toBeTrue();

    expect(fn () => $mapper->map(['profile' => 123]))->toThrow(CliConfigException::class)
        ->and(fn () => $mapper->map(['sources' => 'not-an-array']))->toThrow(CliConfigException::class)
        ->and(fn () => $mapper->map(['bogusSection' => []]))->toThrow(CliConfigException::class)
        ->and(fn () => $mapper->map(['http' => 'not-an-array']))->toThrow(CliConfigException::class);

    // SourceConfigMapper error paths
    $sources = new SourceConfigMapper();
    expect(fn () => $sources->mapAll(['   ' => []]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => 'invalid']))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['unknownProp' => true]]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['credentials' => 'invalid']]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['credentials' => ['' => []]]]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['credentials' => ['bearer' => ['type' => 'bearer']]]]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['extensions' => 'invalid']]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['extensions' => ['' => 'x']]]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['headers' => 'invalid']]))->toThrow(CliConfigException::class)
        ->and(fn () => $sources->mapAll(['api' => ['headers' => ['X-Test' => 42]]]))->toThrow(CliConfigException::class);

    // ConfigFileReader edge cases: null YAML, scalar YAML root, scalar JSON root, unreadable file
    $dir = makeEdgeConfigDir();
    $reader = new ConfigFileReader();
    try {
        file_put_contents($dir.'/empty.yaml', '');
        file_put_contents($dir.'/scalar.yaml', '"just a string"');
        file_put_contents($dir.'/scalar.json', '"just a string"');
        file_put_contents($dir.'/unreadable.yaml', "profile: local\n");
        file_put_contents($dir.'/disabled.php', "<?php return [];\n");

        expect($reader->read($dir.'/empty.yaml', null, false)->profile)->toBeNull()
            ->and(fn () => $reader->read($dir.'/disabled.php', null, true))->toThrow(CliConfigException::class)
            ->and(fn () => $reader->read($dir.'/scalar.yaml', null, false))->toThrow(CliConfigException::class)
            ->and(fn () => $reader->read($dir.'/scalar.json', null, false))->toThrow(CliConfigException::class);

        chmod($dir.'/unreadable.yaml', 0o000);
        if (!is_readable($dir.'/unreadable.yaml')) {
            expect(fn () => $reader->read($dir.'/unreadable.yaml', null, false))->toThrow(CliConfigException::class);
        }
        chmod($dir.'/unreadable.yaml', 0o644);
    } finally {
        cleanEdgeConfigDir($dir);
    }
});

it('covers PolicyValueParser, PolicyOverrideParser, binder rules, and ProtocolPolicyApplier edge branches', function (): void {
    $parser = new PolicyValueParser();
    expect($parser->parseTyped('list', 'a, b', 'p'))->toBe(['a', 'b'])
        ->and($parser->parseSeverity('WARN', 's'))->toBe(Severity::Warning)
        ->and($parser->parseBool(1, 'b'))->toBeTrue()
        ->and($parser->parseBool(0, 'b'))->toBeFalse()
        ->and(fn () => $parser->parseTyped('int', 1, 'p', ['min' => 5]))->toThrow(CliConfigException::class)
        ->and(fn () => $parser->parseFloat(0, 'p', true))->toThrow(CliConfigException::class)
        ->and(fn () => $parser->parseFloat([], 'p'))->toThrow(CliConfigException::class)
        ->and(fn () => $parser->parseStringList(123, 'p'))->toThrow(CliConfigException::class)
        ->and(fn () => $parser->parseStringList([123], 'p'))->toThrow(CliConfigException::class)
        ->and(fn () => $parser->parseString(123, 'p'))->toThrow(CliConfigException::class);

    // CliConfig & ProtocolConfig helpers + DocumentConfig applyDecodePolicy unknown wither fallback
    $cfg = CliConfig::default()->withProfile(CliProfile::Local);
    expect($cfg->profile)->toBe(CliProfile::Local)
        ->and($cfg->protocol->hasOverrides())->toBeFalse()
        ->and($cfg->document->applyDecodePolicy(Arazzo::make()->document(), 'missingWither'))
        ->not->toBeNull();

    // ObjectPolicyPathRule + PolicyObjectBinder reflection edge branches
    $objRule = new ObjectPolicyPathRule();
    expect($objRule->apply($cfg, 'nodot', 'x'))->toBeNull()
        ->and($objRule->isListPath('nodot'))->toBeFalse()
        ->and(fn () => $objRule->apply($cfg, 'validation.maxSteps', 1))->toThrow(CliConfigException::class);

    $fakeDocCfg = $cfg->withDocument($cfg->document->withDecode(new stdClass()));
    expect($objRule->apply($fakeDocCfg, 'decode.maxDepth', 5))->toBeNull();

    $objectBinder = new PolicyObjectBinder();
    expect(fn () => $objectBinder->apply($cfg->runtime->http, 'withIdempotency', 'not-scalar', 'http.idempotency'))
        ->toThrow(CliConfigException::class)
        ->and(fn () => $objectBinder->parseFieldValue($cfg->runtime->http, 'withIdempotency', 'x', 'http.idempotency'))
        ->toThrow(CliConfigException::class);

    // SpecialPolicyPathRule edge errors
    $specialRule = new SpecialPolicyPathRule();
    expect(fn () => $specialRule->apply($cfg, 'http.rateLimit.requestsPerSecond', -1))
        ->toThrow(CliConfigException::class)
        ->and(fn () => $specialRule->apply($cfg, 'sources.api', 'x'))
        ->toThrow(CliConfigException::class)
        ->and(fn () => $specialRule->apply($cfg, 'sources.api.headers.', 'x'))
        ->toThrow(CliConfigException::class)
        ->and(fn () => $specialRule->apply($cfg, 'sources.api.unknown', 'x'))
        ->toThrow(CliConfigException::class)
        ->and(fn () => $specialRule->apply($cfg, 'validation.severity.rule', 'invalid'))
        ->toThrow(CliConfigException::class);

    // PolicyOverrideParser syntax error without dot
    $binder = new PolicyPathBinder();
    expect(fn () => (new PolicyOverrideParser())->parseSpecs(['nodot=1']))->toThrow(CliConfigException::class);

    // OptionalProtocolPathRule + ProtocolPolicyApplier edge cases
    $optRule = new OptionalProtocolPathRule();
    expect(fn () => $optRule->apply($cfg, 'mqtt.', 1))->toThrow(CliConfigException::class)
        ->and($optRule->apply($cfg, 'soap.blockPrivateNetworks', false))->not->toBeNull()
        ->and($optRule->isListPath('soap.network.allowedSchemes'))->toBeTrue()
        ->and($optRule->isListPath('mqtt.network.allowedSchemes'))->toBeTrue()
        ->and($optRule->isListPath('mqtt.'))->toBeFalse();

    $soapAndRpc = $cfg->withProtocol(
        (new ProtocolConfig())
            ->withOverride('soap', 'blockPrivateNetworks', false)
            ->withOverride('soap', 'transfer.timeoutSeconds', 30.0)
            ->withOverride('soap', 'transfer.connectTimeout', 5.0)
            ->withOverride('soap', 'network.blockPrivateNetworks', false)
            ->withOverride('rpc', 'transfer.timeoutSeconds', 2.0)
            ->withOverride('rpc', 'transfer.connectTimeout', 1.0),
    );
    $applier = new ProtocolPolicyApplier();
    $factoryWithProtocols = $applier->applyToFactory(
        $binder->apply($soapAndRpc, 'asyncapi.defaultReceiveTimeoutMs', 2500),
        Arazzo::make(),
    );
    expect($factoryWithProtocols)->not->toBeNull();

    // Unrecognized nested protocol field inside ProtocolPolicyApplier
    $badProto = $cfg->withProtocol((new ProtocolConfig())->withOverride('soap', 'doesNotExist', true));
    expect(fn () => $applier->applyToFactory($badProto, Arazzo::make()))->toThrow(CliConfigException::class);

    // CliConfigLoader env fallback and STDERR warning path
    $dir = makeEdgeConfigDir('arazzo_loader_edge_');
    $prevCwd = getcwd() ?: '.';
    $prevProf = getenv('ARAZZO_PROFILE');
    $prevCfg = getenv('ARAZZO_CONFIG');
    try {
        file_put_contents($dir.'/alt.yaml', "http:\n  network:\n    blockPrivateNetworks: false\n");
        file_put_contents($dir.'/arazzo.config.php', "<?php return [];\n");
        chdir($dir);
        putenv('ARAZZO_PROFILE=local');
        putenv('ARAZZO_CONFIG='.$dir.'/alt.yaml');
        $_ENV['ARAZZO_PROFILE'] = 'local';
        $_ENV['ARAZZO_CONFIG'] = $dir.'/alt.yaml';

        $loader = new CliConfigLoader();
        $emptyDef = new InputDefinition([
            new InputOption('config', 'c', InputOption::VALUE_REQUIRED),
            new InputOption('profile', null, InputOption::VALUE_REQUIRED),
            new InputOption('policy', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('no-php-config', null, InputOption::VALUE_NONE),
        ]);
        $envLoaded = $loader->resolveFromInput(new ArrayInput([], $emptyDef));
        expect($envLoaded->profile)->toBe(CliProfile::Local)
            ->and($envLoaded->runtime->http->safety->network->blockPrivateNetworks)->toBeFalse();

        // Trigger default emitWarning (null callback -> STDERR) when skipping PHP config
        putenv('ARAZZO_CONFIG');
        putenv('ARAZZO_PHP_CONFIG=false');
        unset($_ENV['ARAZZO_CONFIG']);
        $_ENV['ARAZZO_PHP_CONFIG'] = 'false';
        $phpSkipped = $loader->resolveFromInput(new ArrayInput([], $emptyDef));
        expect($phpSkipped->runtime->http->safety->network->blockPrivateNetworks)->toBeFalse();
    } finally {
        chdir($prevCwd);
        cleanEdgeConfigDir($dir);
        $prevProf !== false ? putenv("ARAZZO_PROFILE={$prevProf}") : putenv('ARAZZO_PROFILE');
        $prevCfg !== false ? putenv("ARAZZO_CONFIG={$prevCfg}") : putenv('ARAZZO_CONFIG');
        putenv('ARAZZO_PHP_CONFIG');
        unset($_ENV['ARAZZO_PROFILE'], $_ENV['ARAZZO_CONFIG'], $_ENV['ARAZZO_PHP_CONFIG']);
    }
});
