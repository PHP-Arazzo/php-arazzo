<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Cli\Console\Format\CliReportItem;
use Alama\Arazzo\Cli\Exceptions\CliException;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Warning;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Symfony\Component\Console\Command\Command;
use Throwable;

/**
 * Normalizes known execution exceptions into structured payloads for unified
 * {@see CliReport} creation without serialization roundtrips.
 *
 * @internal
 */
final readonly class RunFailureNormalizer
{
    /**
     * @return array{exitCode: int, status: string, headline: string, items: list<CliReportItem>, jsonErrors: list<array{code: string, message: string, path: string}>}|null
     */
    public function normalize(RunExecutionContext $ctx, Throwable $exception): ?array
    {
        if ($exception instanceof CliException) {
            return $this->forCliException($exception);
        }

        if ($exception instanceof PreflightFailureException) {
            return $this->fromPreflight($ctx, $exception);
        }

        if ($exception instanceof SchemaValidationException) {
            return $this->fromViolations($exception);
        }

        if ($exception instanceof ArazzoException || $exception instanceof InvalidHttpPolicyException) {
            $err = $this->fromThrowable($exception, 'cli.execution_error');

            return [
                'exitCode' => Command::FAILURE,
                'status' => 'failed',
                'headline' => $exception->getMessage(),
                'items' => [CliReportItem::diagnostic($err['code'], CliReportItem::SEVERITY_ERROR, $err['message'], $err['path'])],
                'jsonErrors' => [$err],
            ];
        }

        return null;
    }

    /**
     * @return array{exitCode: int, status: string, headline: string, items: list<CliReportItem>, jsonErrors: list<array{code: string, message: string, path: string}>}
     */
    public function forCliException(CliException $exception): array
    {
        $isOutput = str_starts_with($exception->codeId, 'cli.output_')
            || str_contains($exception->codeId, 'format');
        $defaultCode = $isOutput ? 'cli.output_error' : 'cli.config_error';
        $err = $this->fromThrowable($exception, $defaultCode);

        return [
            'exitCode' => Command::INVALID,
            'status' => $isOutput ? 'FORMAT ERROR' : 'CONFIG ERROR',
            'headline' => $exception->getMessage(),
            'items' => [CliReportItem::diagnostic($err['code'], CliReportItem::SEVERITY_ERROR, $err['message'], $err['path'])],
            'jsonErrors' => [$err],
        ];
    }

    /**
     * @return array{exitCode: int, status: string, headline: string, items: list<CliReportItem>, jsonErrors: list<array{code: string, message: string, path: string}>}
     */
    private function fromPreflight(RunExecutionContext $ctx, PreflightFailureException $exception): array
    {
        $items = [];
        $jsonErrors = [];

        foreach ($exception->result->errors as $error) {
            $items[] = $this->diagnosticItem($error);
            $jsonErrors[] = ['code' => $error->code, 'message' => $error->message, 'path' => $error->path];
        }

        foreach ($exception->result->warnings as $warning) {
            $items[] = $this->diagnosticItem($warning);
        }

        if ($jsonErrors === []) {
            $code = $exception->codeId !== '' ? $exception->codeId : 'runner.preflight_failed';
            $jsonErrors[] = ['code' => $code, 'message' => $exception->getMessage(), 'path' => $exception->path];
            $items[] = CliReportItem::diagnostic($code, CliReportItem::SEVERITY_ERROR, $exception->getMessage(), $exception->path);
        }

        return [
            'exitCode' => $ctx->usageExit(),
            'status' => 'failed',
            'headline' => $exception->getMessage(),
            'items' => $items,
            'jsonErrors' => $jsonErrors,
        ];
    }

    /**
     * @return array{exitCode: int, status: string, headline: string, items: list<CliReportItem>, jsonErrors: list<array{code: string, message: string, path: string}>}
     */
    private function fromViolations(SchemaValidationException $exception): array
    {
        $items = [];
        $jsonErrors = [];

        foreach ($exception->violations as $violation) {
            $items[] = CliReportItem::diagnostic('schema.validation_failed', CliReportItem::SEVERITY_ERROR, $violation['message'], $violation['path']);
            $jsonErrors[] = ['code' => 'schema.validation_failed', 'message' => $violation['message'], 'path' => $violation['path']];
        }

        if ($jsonErrors === []) {
            $items[] = CliReportItem::diagnostic('schema.validation_failed', CliReportItem::SEVERITY_ERROR, $exception->getMessage());
            $jsonErrors[] = ['code' => 'schema.validation_failed', 'message' => $exception->getMessage(), 'path' => ''];
        }

        return [
            'exitCode' => Command::FAILURE,
            'status' => 'failed',
            'headline' => $exception->getMessage(),
            'items' => $items,
            'jsonErrors' => $jsonErrors,
        ];
    }

    private function diagnosticItem(Error|Warning $diagnostic): CliReportItem
    {
        return CliReportItem::diagnostic(
            $diagnostic->code,
            $diagnostic->severity->value,
            $diagnostic->message,
            $diagnostic->path,
            $diagnostic->line,
        );
    }

    /**
     * @return array{code: string, message: string, path: string}
     */
    private function fromThrowable(Throwable $exception, string $defaultCode): array
    {
        $code = $exception instanceof ArazzoException && $exception->codeId !== ''
            ? $exception->codeId
            : $defaultCode;
        $path = $exception instanceof ArazzoException ? $exception->path : '';

        return [
            'code' => $code,
            'message' => $exception->getMessage(),
            'path' => $path,
        ];
    }
}
