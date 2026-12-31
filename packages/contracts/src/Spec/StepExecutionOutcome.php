<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Spec;

use Throwable;

final readonly class StepExecutionOutcome
{
    public ?string $rawBody;

    public ?string $contentType;

    public int $stepsSpent;

    private mixed $payloadBody;

    /**
     * @param  array<string, mixed>  $outputs
     * @param  array<string, mixed>  $responseBody
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>|null  $request
     * @param  array<string, string>  $responseHeaders
     * @param  array{rawBody?: ?string, contentType?: ?string, stepsSpent?: int, payloadBody?: mixed}  $meta
     */
    private function __construct(
        public bool $suspended,
        public ?int $statusCode = null,
        public array $outputs = [],
        public array $responseBody = [],
        public array $inputs = [],
        public ?array $request = null,
        public array $responseHeaders = [],
        public ?string $failureCategory = null,
        public ?Throwable $exception = null,
        array $meta = [],
    ) {
        $this->rawBody = $meta['rawBody'] ?? null;
        $this->contentType = $meta['contentType'] ?? null;
        $this->stepsSpent = $meta['stepsSpent'] ?? 0;
        $this->payloadBody = $meta['payloadBody'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $outputs
     * @param  array<string, mixed>  $responseBody
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>|null  $request
     * @param  array<string, string>  $responseHeaders
     */
    public static function resolved(
        int $statusCode,
        array $outputs,
        array $responseBody,
        array $inputs = [],
        ?array $request = null,
        array $responseHeaders = [],
        ?string $rawBody = null,
        ?string $contentType = null,
        ?string $failureCategory = null,
    ): self {
        return new self(
            false,
            $statusCode,
            $outputs,
            $responseBody,
            $inputs,
            $request,
            $responseHeaders,
            $failureCategory,
            null,
            ['rawBody' => $rawBody, 'contentType' => $contentType],
        );
    }

    /**
     * @param  array<string, mixed>|null  $request
     * @param  array<string, string>  $responseHeaders
     * @param  array{rawBody?: ?string, contentType?: ?string}  $meta
     */
    public static function failed(
        Throwable $exception,
        string $failureCategory = 'transport',
        ?array $request = null,
        array $responseHeaders = [],
        array $meta = [],
    ): self {
        return new self(
            suspended: false,
            statusCode: null,
            outputs: [],
            responseBody: ['error' => $exception->getMessage()],
            inputs: [],
            request: $request,
            responseHeaders: $responseHeaders,
            failureCategory: $failureCategory,
            exception: $exception,
            meta: $meta,
        );
    }

    public static function suspended(): self
    {
        return new self(true);
    }

    public function withStepsSpent(int $stepsSpent): self
    {
        return $this->withMeta(['stepsSpent' => max(0, $stepsSpent)]);
    }

    /**
     * Attach a raw scalar or non-associative payload alongside the canonical
     * array `$responseBody` contract without breaking array consumers.
     */
    public function withPayload(mixed $payload): self
    {
        return $this->withMeta(['payloadBody' => $payload]);
    }

    public function effectiveResponseBody(): mixed
    {
        return $this->payloadBody ?? $this->responseBody;
    }

    /**
     * @param  array{rawBody?: ?string, contentType?: ?string, stepsSpent?: int, payloadBody?: mixed}  $overrides
     */
    private function withMeta(array $overrides): self
    {
        $meta = array_merge([
            'rawBody' => $this->rawBody,
            'contentType' => $this->contentType,
            'stepsSpent' => $this->stepsSpent,
            'payloadBody' => $this->payloadBody,
        ], $overrides);

        return new self(
            suspended: $this->suspended,
            statusCode: $this->statusCode,
            outputs: $this->outputs,
            responseBody: $this->responseBody,
            inputs: $this->inputs,
            request: $this->request,
            responseHeaders: $this->responseHeaders,
            failureCategory: $this->failureCategory,
            exception: $this->exception,
            meta: $meta,
        );
    }

    public function isFailed(): bool
    {
        return $this->failureCategory !== null || $this->exception !== null;
    }

    public function isResolved(): bool
    {
        return !$this->suspended && !$this->isFailed();
    }

    public function targetUrl(): string
    {
        return is_array($this->request) && is_string($this->request['url'] ?? null)
            ? $this->request['url']
            : '';
    }

    public function requestMethod(): string
    {
        return is_array($this->request) && is_string($this->request['method'] ?? null)
            ? $this->request['method']
            : '';
    }
}
