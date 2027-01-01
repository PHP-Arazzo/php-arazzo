<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Unified immutable report model shared across `validate` and `run` so one set of
 * {@see CliOutputFormatter} implementations renders every CLI output format.
 *
 * @internal
 */
final readonly class CliReport
{
    public const string COMMAND_VALIDATE = 'validate';

    public const string COMMAND_RUN = 'run';

    public function __construct(
        public string $command,
        public string $sourceFile,
        public string $target,
        public string $status,
        public CliReportBody $body = new CliReportBody(),
    ) {}

    public function isSucceeded(): bool
    {
        return $this->status === 'valid' || $this->status === 'succeeded';
    }

    /**
     * @return list<CliReportItem>
     */
    public function errors(): array
    {
        return array_values(array_filter(
            $this->body->items,
            static fn (CliReportItem $item): bool => $item->isError(),
        ));
    }

    /**
     * @return list<CliReportItem>
     */
    public function warnings(): array
    {
        return array_values(array_filter(
            $this->body->items,
            static fn (CliReportItem $item): bool => $item->isWarning(),
        ));
    }

    /**
     * @return list<CliReportItem>
     */
    public function diagnostics(): array
    {
        return array_values(array_filter(
            $this->body->items,
            static fn (CliReportItem $item): bool => $item->isError() || $item->isWarning(),
        ));
    }
}
