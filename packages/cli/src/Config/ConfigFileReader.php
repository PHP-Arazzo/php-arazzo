<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Enum\CliProfile;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use JsonException;
use Throwable;

/**
 * Reads and decodes `.php`, `.yaml`/`.yml`, and `.json` configuration files into
 * {@see CliConfig} with `${ENV_VAR}` interpolation.
 *
 * @internal
 */
final readonly class ConfigFileReader
{
    private const string YAML_CLASS = 'Symfony\Component\Yaml\Yaml';

    public function __construct(
        private EnvVarInterpolator $interpolator = new EnvVarInterpolator(),
        private ConfigArrayMapper $arrayMapper = new ConfigArrayMapper(),
    ) {}

    public function read(string $path, ?CliProfile $profile, bool $phpDisabled): CliConfig
    {
        if ($this->isPhpFile($path)) {
            return $this->loadPhp($path, $profile, $phpDisabled);
        }

        $lower = strtolower($path);
        if (str_ends_with($lower, '.yaml') || str_ends_with($lower, '.yml')) {
            return $this->loadYaml($path, $profile, $phpDisabled);
        }

        if (str_ends_with($lower, '.json')) {
            return $this->loadJson($path, $profile, $phpDisabled);
        }

        throw CliConfigException::invalidFormat($path, 'unsupported config extension (expected .php, .yaml, .yml, or .json)');
    }

    public function isPhpFile(string $path): bool
    {
        return str_ends_with(strtolower($path), '.php');
    }

    private function loadPhp(string $path, ?CliProfile $profile, bool $phpDisabled): CliConfig
    {
        $result = require $path;

        if ($result instanceof CliConfig) {
            $config = $profile !== null && $result->profile === null ? $result->withProfile($profile) : $result;

            return $phpDisabled ? $config->withNoPhpConfig(true) : $config;
        }

        if ($result instanceof ValidatorPolicy) {
            $base = CliConfig::forProfile($profile)->withNoPhpConfig($phpDisabled);

            return $base->withDocument($base->document->withValidation($result));
        }

        if (is_array($result)) {
            return $this->arrayMapper->map($result, $profile, $phpDisabled);
        }

        throw CliConfigException::invalidFormat(
            $path,
            'PHP config file must return a CliConfig, ValidatorPolicy, or array.',
        );
    }

    private function loadYaml(string $path, ?CliProfile $profile, bool $phpDisabled): CliConfig
    {
        $content = $this->readContents($path);
        $yamlClass = self::YAML_CLASS;

        if (!class_exists($yamlClass)) {
            throw CliConfigException::invalidFormat($path, 'YAML parser (symfony/yaml) is not installed.');
        }

        try {
            $flags = constant($yamlClass.'::PARSE_EXCEPTION_ON_INVALID_TYPE');
            $parsed = [$yamlClass, 'parse']($content, $flags);
        } catch (Throwable $e) {
            throw CliConfigException::invalidFormat($path, $e->getMessage());
        }

        if ($parsed === null) {
            $parsed = [];
        }

        if (!is_array($parsed)) {
            throw CliConfigException::invalidFormat($path, 'YAML root must be a mapping.');
        }

        return $this->arrayMapper->map($this->interpolator->interpolateArray($parsed), $profile, $phpDisabled);
    }

    private function loadJson(string $path, ?CliProfile $profile, bool $phpDisabled): CliConfig
    {
        $content = $this->readContents($path);

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw CliConfigException::invalidFormat($path, $e->getMessage());
        }

        if (!is_array($decoded)) {
            throw CliConfigException::invalidFormat($path, 'JSON root must be an object.');
        }

        return $this->arrayMapper->map($this->interpolator->interpolateArray($decoded), $profile, $phpDisabled);
    }

    private function readContents(string $path): string
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            throw CliConfigException::unreadableFile($path);
        }

        return $content;
    }
}
