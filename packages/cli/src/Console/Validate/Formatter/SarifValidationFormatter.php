<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Contracts\Validation\Severity;

/**
 * Emits SARIF 2.1.0 JSON for GitHub Code Scanning (`upload-sarif`) and static analysis viewers.
 *
 * @internal
 */
final readonly class SarifValidationFormatter implements ValidationFormatterInterface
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

    public function render(ValidationReportContext $context): string
    {
        $rules = [];
        $results = [];

        foreach ($context->allDiagnostics() as $diagnostic) {
            if (!isset($rules[$diagnostic->code])) {
                $rules[$diagnostic->code] = [
                    'id' => $diagnostic->code,
                    'shortDescription' => ['text' => $diagnostic->code],
                ];
            }

            $location = [
                'physicalLocation' => $this->physicalLocation($context->sourceFile, $diagnostic->line),
            ];
            if ($diagnostic->path !== '') {
                $location['logicalLocations'] = [['fullyQualifiedName' => $diagnostic->path]];
            }

            $results[] = [
                'ruleId' => $diagnostic->code,
                'level' => $diagnostic->severity === Severity::Error ? 'error' : 'warning',
                'message' => ['text' => $diagnostic->message],
                'locations' => [$location],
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
    private function physicalLocation(string $sourceFile, ?int $line): array
    {
        $loc = [
            'artifactLocation' => ['uri' => $sourceFile],
        ];
        if ($line !== null && $line > 0) {
            $loc['region'] = ['startLine' => $line];
        }

        return $loc;
    }
}
