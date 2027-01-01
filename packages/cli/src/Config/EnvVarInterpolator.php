<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Recursively interpolates `${ENV_VAR}` and `${ENV_VAR:-default}` placeholders
 * inside declarative YAML/JSON configuration arrays.
 *
 * @internal
 */
final readonly class EnvVarInterpolator
{
    private const string PATTERN = '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\}/';

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function interpolateArray(array $data, string $prefix = ''): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.(string) $key;
            $result[$key] = $this->interpolateValue($value, $path);
        }

        return $result;
    }

    private function interpolateValue(mixed $value, string $path): mixed
    {
        if (is_array($value)) {
            return $this->interpolateArray($value, $path);
        }

        if (!is_string($value) || !str_contains($value, '${')) {
            return $value;
        }

        return (string) preg_replace_callback(
            self::PATTERN,
            function (array $matches) use ($path): string {
                $name = $matches[1];
                $hasDefault = array_key_exists(2, $matches);
                $default = $hasDefault ? $matches[2] : '';

                return $this->resolveEnvVar($name, $hasDefault, $default, $path);
            },
            $value,
        );
    }

    private function resolveEnvVar(string $name, bool $hasDefault, string $default, string $path): string
    {
        $resolved = $this->lookupEnv($name);

        if ($hasDefault) {
            return ($resolved === null || $resolved === '') ? $default : $resolved;
        }

        if ($resolved === null) {
            throw CliConfigException::missingEnvVar($name, $path);
        }

        return $resolved;
    }

    private function lookupEnv(string $name): ?string
    {
        if (array_key_exists($name, $_ENV) && is_scalar($_ENV[$name])) {
            return (string) $_ENV[$name];
        }

        $value = getenv($name);

        return is_string($value) ? $value : null;
    }
}
