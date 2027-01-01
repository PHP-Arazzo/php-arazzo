<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Cli\Console\Run\RunJsonRenderer;
use Alama\Arazzo\Cli\Console\Run\RunOutputRenderer;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Coordinates supported `arazzo run` output formatters (`stylish`, `json`, `junit`, `markdown`).
 *
 * @internal
 */
final readonly class RunFormatterRegistry
{
    /** @var list<string> */
    private const array SUPPORTED = ['stylish', 'json', 'junit', 'markdown'];

    public function __construct(
        private RunJsonRenderer $jsonRenderer = new RunJsonRenderer(),
        private JunitRunFormatter $junitFormatter = new JunitRunFormatter(),
        private MarkdownRunFormatter $markdownFormatter = new MarkdownRunFormatter(),
    ) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return self::SUPPORTED;
    }

    public function isRaw(string $format): bool
    {
        return $format !== 'stylish';
    }

    public function renderResult(
        string $format,
        WorkflowExecutionResult $result,
        RunOutputRenderer $stylishRenderer,
        bool $isParallel = false,
        bool $decorated = false,
    ): string {
        return match ($format) {
            'stylish' => $this->captureStylish($result, $stylishRenderer, $isParallel, $decorated),
            'json' => $this->captureJson($result),
            'junit' => $this->junitFormatter->renderResult($result),
            'markdown' => $this->markdownFormatter->renderResult($result),
            default => throw CliOutputException::unknownFormat($format, self::SUPPORTED),
        };
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    public function renderErrors(string $format, string $workflowId, array $errors): string
    {
        return match ($format) {
            'json' => $this->captureJsonErrors($workflowId, $errors),
            'junit' => $this->junitFormatter->renderErrors($workflowId, $errors),
            'markdown' => $this->markdownFormatter->renderErrors($workflowId, $errors),
            default => $this->formatPlainErrors($errors),
        };
    }

    private function captureStylish(
        WorkflowExecutionResult $result,
        RunOutputRenderer $stylishRenderer,
        bool $isParallel,
        bool $decorated,
    ): string {
        $buffer = new BufferedOutput(decorated: $decorated);
        $stylishRenderer->render($buffer, $result, $isParallel);

        return $buffer->fetch();
    }

    private function captureJson(WorkflowExecutionResult $result): string
    {
        $buffer = new BufferedOutput(decorated: false);
        $this->jsonRenderer->renderResult($buffer, $result);

        return $buffer->fetch();
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    private function captureJsonErrors(string $workflowId, array $errors): string
    {
        $buffer = new BufferedOutput(decorated: false);
        $this->jsonRenderer->renderErrors($buffer, $errors, $workflowId);

        return $buffer->fetch();
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    private function formatPlainErrors(array $errors): string
    {
        $lines = [];
        foreach ($errors as $error) {
            $lines[] = trim(sprintf('[%s] %s %s', $error['code'], $error['message'], $error['path']));
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }
}
