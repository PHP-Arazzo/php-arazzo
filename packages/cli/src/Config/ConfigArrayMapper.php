<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Enum\CliProfile;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Maps declarative YAML, JSON, or PHP array configurations onto {@see CliConfig},
 * preserving backward compatibility with legacy `arazzo.json` / `arazzo.validate.php`
 * validator configurations.
 *
 * @internal
 */
final readonly class ConfigArrayMapper
{
    /** @var list<string> */
    private const array LEGACY_VALIDATOR_KEYS = ['strict', 'conformance', 'disabled', 'severity'];

    /** @var list<string> */
    private const array POLICY_SECTIONS = [
        'validation',
        'validator',
        'decode',
        'yaml',
        'fetch',
        'execution',
        'retry',
        'http',
        'asyncapi',
        'soap',
        'rpc',
        'mqtt',
    ];

    public function __construct(
        private PolicyPathBinder $pathBinder = new PolicyPathBinder(),
        private SourceConfigMapper $sourceMapper = new SourceConfigMapper(),
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function map(array $data, ?CliProfile $explicitProfile = null, bool $noPhpConfig = false): CliConfig
    {
        $profile = $explicitProfile;
        if ($profile === null && array_key_exists('profile', $data)) {
            if (!is_string($data['profile'])) {
                throw CliConfigException::invalidValue('profile', 'expected profile string (strict, local, ci)');
            }
            $profile = CliProfile::parse($data['profile']);
        }

        $config = CliConfig::forProfile($profile);
        if ($noPhpConfig) {
            $config = $config->withNoPhpConfig(true);
        }

        foreach ($data as $key => $value) {
            $config = $this->applyRootSection($config, (string) $key, $value);
        }

        return $config;
    }

    private function applyRootSection(CliConfig $config, string $section, mixed $value): CliConfig
    {
        if ($section === 'profile' || $section === '$schema') {
            return $config;
        }

        if ($section === 'sources') {
            if (!is_array($value)) {
                throw CliConfigException::invalidValue('sources', 'expected an object mapping source names');
            }
            $sources = $this->sourceMapper->mapAll($value, $config->runtime->sources);

            return $config->withRuntime($config->runtime->withSources($sources));
        }

        if (in_array($section, self::LEGACY_VALIDATOR_KEYS, true)) {
            return $this->applySectionEntries($config, 'validation.'.$section, $value);
        }

        if (!in_array($section, self::POLICY_SECTIONS, true)) {
            throw CliConfigException::unknownPolicyPath($section);
        }

        if (!is_array($value)) {
            throw CliConfigException::invalidValue($section, 'expected a section object');
        }

        return $this->applySectionMap($config, $section, $value);
    }

    /**
     * @param  array<array-key, mixed>  $sectionData
     */
    private function applySectionMap(CliConfig $config, string $prefix, array $sectionData): CliConfig
    {
        if ($prefix === 'http.transfer') {
            $pairs = [];
            foreach ($sectionData as $key => $value) {
                $pairs[] = [$prefix.'.'.(string) $key, $value];
            }

            return $this->pathBinder->applyBatch($config, $pairs);
        }

        foreach ($sectionData as $key => $value) {
            $path = $prefix.'.'.(string) $key;
            $config = $this->applySectionEntries($config, $path, $value);
        }

        return $config;
    }

    private function applySectionEntries(CliConfig $config, string $path, mixed $value): CliConfig
    {
        if (is_array($value) && !$this->isListValuePath($path)) {
            if ($value === []) {
                return $config;
            }

            return $this->applySectionMap($config, $path, $value);
        }

        return $this->pathBinder->apply($config, $path, $value);
    }

    private function isListValuePath(string $path): bool
    {
        return in_array($path, [
            'validation.disabled',
            'validator.disabled',
            'validation.enabled',
            'validator.enabled',
            'fetch.allowedBaseDirs',
            'fetch.allowedSchemes',
            'fetch.allowedHosts',
            'fetch.deniedHosts',
            'http.network.allowedSchemes',
            'http.network.allowedHosts',
            'http.network.deniedHosts',
            'soap.network.allowedSchemes',
            'soap.network.allowedHosts',
            'soap.network.deniedHosts',
            'rpc.network.allowedSchemes',
            'rpc.network.allowedHosts',
            'rpc.network.deniedHosts',
            'mqtt.network.allowedSchemes',
            'mqtt.network.allowedHosts',
            'mqtt.network.deniedHosts',
        ], true);
    }
}
