<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Cli\Exceptions\CliOutputException;

/**
 * Open/closed registry of `arazzo run` output formatters.
 *
 * @internal
 */
final readonly class RunFormatterRegistry
{
    /** @var array<string, RunFormatterInterface> */
    private array $formatters;

    /**
     * @param  iterable<RunFormatterInterface>  $formatters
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

    public function get(string $name): RunFormatterInterface
    {
        return $this->formatters[$name] ?? throw CliOutputException::unknownFormat($name, $this->names());
    }

    /**
     * @return list<RunFormatterInterface>
     */
    private static function defaults(): array
    {
        return [
            new StylishRunFormatter(),
            new JsonRunFormatter(),
            new JunitRunFormatter(),
            new MarkdownRunFormatter(),
        ];
    }
}
