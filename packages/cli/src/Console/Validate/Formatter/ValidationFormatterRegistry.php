<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Cli\Exceptions\CliOutputException;

/**
 * Registry of all supported `arazzo validate` output formatters.
 *
 * @internal
 */
final readonly class ValidationFormatterRegistry
{
    /** @var array<string, ValidationFormatterInterface> */
    private array $formatters;

    public function __construct()
    {
        $all = [
            new StylishValidationFormatter(),
            new TextValidationFormatter(),
            new JsonValidationFormatter(),
            new GithubActionsValidationFormatter(),
            new JunitValidationFormatter(),
            new SarifValidationFormatter(),
            new MarkdownValidationFormatter(),
        ];

        $map = [];
        foreach ($all as $formatter) {
            $map[$formatter->name()] = $formatter;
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

    public function get(string $name): ValidationFormatterInterface
    {
        return $this->formatters[$name] ?? throw CliOutputException::unknownFormat($name, $this->names());
    }
}
