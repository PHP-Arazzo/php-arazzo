<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Data;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Step;

final readonly class EvaluationContext
{
    public ?Step $step;

    public ?string $currentStepId;

    public function __construct(
        public WorkflowContextInterface $workflowContext,
        Step|string|null $step = null,
        public ?ArazzoDocument $document = null,
    ) {
        if ($step instanceof Step) {
            $this->step = $step;
            $this->currentStepId = $step->stepId;
        } else {
            $this->step = null;
            $this->currentStepId = $step;
        }
    }

    public function getWorkflowContext(): WorkflowContextInterface
    {
        return $this->workflowContext;
    }

    public function getStep(): ?Step
    {
        return $this->step;
    }

    public function getCurrentStepId(): ?string
    {
        return $this->currentStepId;
    }

    public function getDocument(): ?ArazzoDocument
    {
        return $this->document;
    }

    /**
     * Default expression root when a selector omits its context: the current
     * step's response body, or an empty array when unavailable.
     *
     * The raw body is returned as-is so XML/plain-text payloads survive; only
     * a genuinely absent body falls back to an empty array.
     *
     * Encapsulates the step-record array shape so callers do not reach into
     * getSteps()[$stepId]['response']['body'] themselves (Tell, Don't Ask).
     */
    public function defaultRootBody(): mixed
    {
        if ($this->currentStepId === null) {
            return [];
        }

        $response = $this->workflowContext->getStepResponse($this->currentStepId);
        if ($response === null) {
            return [];
        }

        return $response['body'] ?? [];
    }

    /** @return array<mixed, mixed>|null */
    public function stepResponse(string $stepId): ?array
    {
        return $this->workflowContext->getStepResponse($stepId);
    }

    /** @return array<mixed, mixed>|null */
    public function stepRequest(string $stepId): ?array
    {
        return $this->workflowContext->getStepRequest($stepId);
    }

    public function responseBodyForStep(string $stepId): mixed
    {
        $response = $this->stepResponse($stepId);
        if ($response === null) {
            return [];
        }

        return $response['body'] ?? [];
    }

    public function requestBodyForStep(string $stepId): mixed
    {
        $request = $this->stepRequest($stepId);
        if ($request === null) {
            return [];
        }

        return $request['body'] ?? [];
    }

    /**
     * HTTP metadata for a step: statusCode, method, or url. Returns null when
     * the step or the requested field is unavailable.
     */
    public function httpMetaForStep(string $stepId, string $field): mixed
    {
        $stepData = $this->workflowContext->getStepRecord($stepId);
        if ($stepData === null) {
            return null;
        }

        return match ($field) {
            'statusCode' => $this->responseField($stepData, 'statusCode'),
            'method' => $this->requestField($stepData, 'method'),
            'url' => $this->requestField($stepData, 'url'),
            default => null,
        };
    }

    /** @return array<mixed, mixed> */
    public function stepOutputs(string $stepId): array
    {
        return $this->workflowContext->getStepOutputs($stepId);
    }

    /** @return array<mixed, mixed> */
    public function stepInputs(string $stepId): array
    {
        return $this->workflowContext->getStepInputs($stepId);
    }

    /**
     * Case-insensitive (RFC 9110) header lookup on a step's response. PSR-7
     * array header values are comma-joined; non-scalars are ignored. Returns
     * null when unavailable.
     */
    public function stepResponseHeader(string $stepId, string $name): ?string
    {
        $response = $this->stepResponse($stepId);
        if ($response === null) {
            return null;
        }

        $headers = $response['headers'] ?? null;
        if (!is_array($headers)) {
            return null;
        }

        foreach ($headers as $key => $value) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                return self::headerValue($value);
            }
        }

        return null;
    }

    /**
     * Normalise a single header value to its wire representation. PSR-7
     * exposes headers as `array<string>`; multiple values are comma-joined.
     */
    private static function headerValue(mixed $value): ?string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $part = self::headerValue($item);
                if ($part !== null) {
                    $parts[] = $part;
                }
            }

            return $parts === [] ? null : implode(', ', $parts);
        }

        if (!is_scalar($value)) {
            return null;
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /** @param array<mixed, mixed> $stepData */
    private function responseField(array $stepData, string $field): mixed
    {
        $response = $stepData['response'] ?? null;
        if (!is_array($response)) {
            return null;
        }

        return $response[$field] ?? null;
    }

    /** @param array<mixed, mixed> $stepData */
    private function requestField(array $stepData, string $field): mixed
    {
        $request = $stepData['request'] ?? null;
        if (!is_array($request)) {
            return null;
        }

        return $request[$field] ?? null;
    }
}
