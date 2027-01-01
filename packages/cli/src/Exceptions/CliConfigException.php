<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Exceptions;

/**
 * Typed configuration exception for CLI config loading, env interpolation,
 * profile selection, and `--policy` dot-path validation (exits code 2).
 */
final class CliConfigException extends CliException
{
    public static function fileNotFound(string $path): self
    {
        return new self(
            sprintf("Configuration file '%s' not found.", $path),
            $path,
            'cli.config_file_not_found',
        );
    }

    public static function unreadableFile(string $path): self
    {
        return new self(
            sprintf("Unable to read configuration file '%s'.", $path),
            $path,
            'cli.config_unreadable',
        );
    }

    public static function invalidFormat(string $path, string $reason): self
    {
        return new self(
            sprintf("Invalid configuration in '%s': %s", $path, $reason),
            $path,
            'cli.config_invalid_format',
        );
    }

    public static function phpConfigDisabled(string $path): self
    {
        return new self(
            sprintf("PHP configuration file '%s' cannot be executed while PHP config loading is disabled.", $path),
            $path,
            'cli.php_config_disabled',
        );
    }

    public static function missingEnvVar(string $name, string $path): self
    {
        return new self(
            sprintf("Environment variable '%s' referenced at '%s' is not set and has no default.", $name, $path),
            $path,
            'cli.config_missing_env_var',
        );
    }

    public static function invalidProfile(string $profile): self
    {
        return new self(
            sprintf("Invalid --profile '%s'. Expected one of: strict, local, ci.", $profile),
            'profile',
            'cli.config_invalid_profile',
        );
    }

    public static function invalidPolicySyntax(string $spec): self
    {
        return new self(
            sprintf("Invalid --policy override '%s'. Expected format <section>.<field>=<value>.", $spec),
            '',
            'cli.policy_invalid_syntax',
        );
    }

    public static function unknownPolicyPath(string $path): self
    {
        return new self(
            sprintf("Unknown policy path '%s'.", $path),
            $path,
            'cli.policy_unknown_path',
        );
    }

    public static function invalidValue(string $path, string $reason): self
    {
        return new self(
            sprintf("Invalid value for '%s': %s", $path, $reason),
            $path,
            'cli.policy_invalid_value',
        );
    }
}
