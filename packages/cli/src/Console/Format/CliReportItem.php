<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Single finding, diagnostic, or executed step in a unified {@see CliReport}.
 *
 * @internal
 */
final readonly class CliReportItem
{
    public const string SEVERITY_OK = 'ok';

    public const string SEVERITY_WARNING = 'warning';

    public const string SEVERITY_ERROR = 'error';

    public function __construct(
        public string $name,
        public string $severity,
        public string $message,
        public CliReportLocation $location = new CliReportLocation(),
    ) {}

    public static function diagnostic(
        string $code,
        string $severity,
        string $message,
        string $path = '',
        ?int $line = null,
    ): self {
        return new self($code, $severity, $message, new CliReportLocation($path, $line));
    }

    public static function step(
        string $stepId,
        bool $success,
        string $message = '',
        string $role = '',
    ): self {
        return new self(
            $stepId,
            $success ? self::SEVERITY_OK : self::SEVERITY_ERROR,
            $message,
            new CliReportLocation(role: $role),
        );
    }

    public function isError(): bool
    {
        return $this->severity === self::SEVERITY_ERROR;
    }

    public function isWarning(): bool
    {
        return $this->severity === self::SEVERITY_WARNING;
    }
}
