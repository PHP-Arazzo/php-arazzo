<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\CliReportLocation;

/**
 * Emits SARIF 2.1.0 JSON for GitHub Code Scanning (`upload-sarif`) across
 * validation and execution diagnostics.
 *
 * @internal
 */
final readonly class SarifCliFormatter implements CliOutputFormatter
{
    private const string SCHEMA = 'https://json.schemastore.org/sarif-2.1.0.json';

    public function name(): string
    {
        return 'sarif';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        $rules = [];
        $results = [];
        $artifact = $report->sourceFile !== '' ? $report->sourceFile : $report->target;

        foreach ($report->diagnostics() as $item) {
            if (!isset($rules[$item->name])) {
                $rules[$item->name] = [
                    'id' => $item->name,
                    'shortDescription' => ['text' => $item->name],
                ];
            }

            $results[] = [
                'ruleId' => $item->name,
                'level' => $item->isError() ? 'error' : 'warning',
                'message' => ['text' => $item->message],
                'locations' => [$this->buildLocation($artifact, $item->location)],
            ];
        }

        $sarif = [
            '$schema' => self::SCHEMA,
            'version' => '2.1.0',
            'runs' => [[
                'tool' => [
                    'driver' => [
                        'name' => 'php-arazzo',
                        'rules' => array_values($rules),
                    ],
                ],
                'results' => $results,
            ]],
        ];

        return json_encode($sarif, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLocation(string $artifact, CliReportLocation $loc): array
    {
        $physical = ['artifactLocation' => ['uri' => $artifact]];
        if ($loc->line !== null && $loc->line > 0) {
            $physical['region'] = ['startLine' => $loc->line];
        }

        $entry = ['physicalLocation' => $physical];
        if ($loc->path !== '') {
            $entry['logicalLocations'] = [['fullyQualifiedName' => $loc->path]];
        }

        return $entry;
    }
}
