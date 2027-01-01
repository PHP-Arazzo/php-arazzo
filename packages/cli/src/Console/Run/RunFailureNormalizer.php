<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Cli\Exceptions\CliException;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Symfony\Component\Console\Command\Command;
use Throwable;

/**
 * Normalizes known execution exceptions into structured `[exitCode, errors]`
 * payloads for run report formatters without serialization roundtrips.
 *
 * @internal
 */
final readonly class RunFailureNormalizer
{
    /**
     * @return array{0: int, 1: list<array{code: string, message: string, path: string}>}|null Returns null for unexpected non-domain throwables.
     */
    public function normalize(RunExecutionContext $ctx, Throwable $exception): ?array
    {
        if ($exception instanceof CliException) {
            return [Command::INVALID, [$this->fromThrowable($exception, 'cli.config_error')]];
        }

        if ($exception instanceof PreflightFailureException) {
            return [$ctx->usageExit(), $this->fromPreflight($exception)];
        }

        if ($exception instanceof SchemaValidationException) {
            return [Command::FAILURE, $this->fromViolations($exception)];
        }

        if ($exception instanceof ArazzoException || $exception instanceof InvalidHttpPolicyException) {
            return [Command::FAILURE, [$this->fromThrowable($exception, 'cli.execution_error')]];
        }

        return null;
    }

    /**
     * @return list<array{code: string, message: string, path: string}>
     */
    private function fromPreflight(PreflightFailureException $exception): array
    {
        $errors = array_map(
            static fn (Error $error): array => [
                'code' => $error->code,
                'message' => $error->message,
                'path' => $error->path,
            ],
            $exception->result->errors,
        );

        if ($errors !== []) {
            return $errors;
        }

        return [[
            'code' => $exception->codeId !== '' ? $exception->codeId : 'runner.preflight_failed',
            'message' => $exception->getMessage(),
            'path' => $exception->path,
        ]];
    }

    /**
     * @return list<array{code: string, message: string, path: string}>
     */
    private function fromViolations(SchemaValidationException $exception): array
    {
        $errors = array_map(
            static fn (array $violation): array => [
                'code' => 'schema.validation_failed',
                'message' => $violation['message'],
                'path' => $violation['path'],
            ],
            $exception->violations,
        );

        if ($errors !== []) {
            return $errors;
        }

        return [[
            'code' => 'schema.validation_failed',
            'message' => $exception->getMessage(),
            'path' => '',
        ]];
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
