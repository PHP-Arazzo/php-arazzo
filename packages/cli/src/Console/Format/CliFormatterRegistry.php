<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Alama\Arazzo\Cli\Console\Format\Formatter\GithubActionsCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\JsonCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\JunitCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\MarkdownCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\SarifCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\StylishCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\TextCliFormatter;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;

/**
 * Open-closed registry mapping `--format` names to {@see CliOutputFormatter}
 * implementations across all CLI commands (`validate`, `run`).
 *
 * @internal
 */
final readonly class CliFormatterRegistry
{
    /** @var array<string, CliOutputFormatter> */
    private array $formatters;

    /**
     * @param  iterable<CliOutputFormatter>  $formatters
     */
    public function __construct(iterable $formatters = [])
    {
        $map = [];
        foreach ($formatters as $formatter) {
            $map[$formatter->name()] = $formatter;
        }

        if ($map === []) {
            foreach (self::defaults() as $formatter) {
                $map[$formatter->name()] = $formatter;
            }
        }

        $this->formatters = $map;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->formatters);
    }

    public function get(string $name): CliOutputFormatter
    {
        $formatter = $this->formatters[$name] ?? null;
        if ($formatter === null) {
            throw CliOutputException::unknownFormat($name, $this->names());
        }

        return $formatter;
    }

    /**
     * @return list<CliOutputFormatter>
     */
    private static function defaults(): array
    {
        return [
            new StylishCliFormatter(),
            new TextCliFormatter(),
            new JsonCliFormatter(),
            new GithubActionsCliFormatter(),
            new JunitCliFormatter(),
            new SarifCliFormatter(),
            new MarkdownCliFormatter(),
        ];
    }
}
