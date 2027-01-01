<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Enum\CliProfile;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Closure;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Unified CLI configuration loader (ADR-023) supporting auto-discovery across
 * `arazzo.config.php`, `.arazzo.{yaml,yml,json}`, and `arazzo.{yaml,yml,json}`,
 * `${ENV_VAR}` interpolation, `--profile`, repeatable `--policy` overrides,
 * and `--no-php-config` / `ARAZZO_PHP_CONFIG=false`.
 */
final readonly class CliConfigLoader
{
    /** @var list<array{file: string, php: bool}> */
    private const array DISCOVERY_ORDER = [
        ['file' => 'arazzo.config.php', 'php' => true],
        ['file' => '.arazzo.yaml', 'php' => false],
        ['file' => '.arazzo.yml', 'php' => false],
        ['file' => '.arazzo.json', 'php' => false],
        ['file' => 'arazzo.yaml', 'php' => false],
        ['file' => 'arazzo.yml', 'php' => false],
        ['file' => 'arazzo.json', 'php' => false],
    ];

    public function __construct(
        private ConfigFileReader $reader = new ConfigFileReader(),
        private PolicyPathBinder $pathBinder = new PolicyPathBinder(),
        private ProtocolPolicyApplier $protocolApplier = new ProtocolPolicyApplier(),
    ) {}

    /**
     * Config filenames checked during auto-discovery (protected against report overwrite).
     *
     * @return list<string>
     */
    public static function discoveryFilenames(): array
    {
        return array_column(self::DISCOVERY_ORDER, 'file');
    }

    /**
     * @param  ?Closure(string): void  $onWarning
     */
    public function resolveFromInput(InputInterface $input, ?Closure $onWarning = null): CliConfig
    {
        $profile = $this->resolveProfile($input);
        $explicitNoPhp = $this->isPhpConfigDisabled($input);
        $noPhpConfig = $explicitNoPhp || $profile === CliProfile::Ci;
        $explicitPath = $this->resolveExplicitPath($input);

        $config = $this->load($explicitPath, null, $profile, $noPhpConfig, $onWarning);
        $config = $this->pathBinder->applyEnvOverrides($config);

        /** @var list<string> $policyArgs */
        $policyArgs = $input->hasOption('policy') ? (array) $input->getOption('policy') : [];
        if ($policyArgs !== []) {
            $config = $this->pathBinder->applyOverrides($config, $policyArgs);
        }

        $this->protocolApplier->validateOptionalPolicies($config);

        return $config;
    }

    /**
     * @param  ?Closure(string): void  $onWarning
     */
    public function load(
        ?string $explicitPath = null,
        ?string $workingDir = null,
        ?CliProfile $profile = null,
        bool $noPhpConfig = false,
        ?Closure $onWarning = null,
    ): CliConfig {
        $phpDisabled = $noPhpConfig || $profile === CliProfile::Ci || $this->isPhpConfigEnvDisabled();

        if ($explicitPath !== null) {
            $loaded = $this->loadExplicitFile($explicitPath, $profile, $phpDisabled);
            $this->protocolApplier->validateOptionalPolicies($loaded);

            return $loaded;
        }

        $dir = rtrim($workingDir ?? (getcwd() ?: '.'), '/\\');
        $discovered = $this->discoverConfig($dir, $phpDisabled, $onWarning);

        if ($discovered === null) {
            return CliConfig::forProfile($profile);
        }

        $loaded = $this->reader->read($discovered, $profile, $phpDisabled);
        $this->protocolApplier->validateOptionalPolicies($loaded);

        return $loaded;
    }

    private function discoverConfig(string $dir, bool $phpDisabled, ?Closure $onWarning): ?string
    {
        foreach (self::DISCOVERY_ORDER as $entry) {
            $path = $dir.DIRECTORY_SEPARATOR.$entry['file'];
            if (!is_file($path)) {
                continue;
            }

            if ($entry['php'] && $phpDisabled) {
                $this->emitWarning(
                    sprintf("Warning: Skipping PHP configuration file '%s' because PHP config execution is disabled.", $path),
                    $onWarning,
                );

                continue;
            }

            return $path;
        }

        return null;
    }

    private function loadExplicitFile(string $path, ?CliProfile $profile, bool $phpDisabled): CliConfig
    {
        if (!is_file($path)) {
            throw CliConfigException::fileNotFound($path);
        }

        if ($this->reader->isPhpFile($path) && $phpDisabled) {
            throw CliConfigException::phpConfigDisabled($path);
        }

        return $this->reader->read($path, $profile, $phpDisabled);
    }

    private function resolveProfile(InputInterface $input): ?CliProfile
    {
        $cliProfile = $input->hasOption('profile') ? $input->getOption('profile') : null;
        if ($cliProfile !== null) {
            return CliProfile::parse(is_string($cliProfile) ? $cliProfile : '');
        }

        $envProfile = $this->lookupEnv('ARAZZO_PROFILE');
        if ($envProfile !== null && trim($envProfile) !== '') {
            return CliProfile::parse($envProfile);
        }

        return null;
    }

    private function resolveExplicitPath(InputInterface $input): ?string
    {
        $cliConfig = $input->hasOption('config') ? $input->getOption('config') : null;
        if (is_string($cliConfig)) {
            return $cliConfig;
        }

        $envConfig = $this->lookupEnv('ARAZZO_CONFIG');

        return ($envConfig !== null && trim($envConfig) !== '') ? $envConfig : null;
    }

    private function isPhpConfigDisabled(InputInterface $input): bool
    {
        $flag = $input->hasOption('no-php-config') && (bool) $input->getOption('no-php-config');

        return $flag || $this->isPhpConfigEnvDisabled();
    }

    private function isPhpConfigEnvDisabled(): bool
    {
        $envValue = $this->lookupEnv('ARAZZO_PHP_CONFIG');
        if ($envValue === null) {
            return false;
        }

        return in_array(strtolower(trim($envValue)), ['false', '0'], true);
    }

    private function lookupEnv(string $name): ?string
    {
        if (array_key_exists($name, $_ENV) && is_scalar($_ENV[$name])) {
            return (string) $_ENV[$name];
        }

        $value = getenv($name);

        return is_string($value) ? $value : null;
    }

    /**
     * @param  ?Closure(string): void  $onWarning
     */
    private function emitWarning(string $message, ?Closure $onWarning): void
    {
        if ($onWarning !== null) {
            $onWarning($message);

            return;
        }

        if (defined('STDERR')) {
            @fwrite(STDERR, $message.PHP_EOL);
        }
    }
}
