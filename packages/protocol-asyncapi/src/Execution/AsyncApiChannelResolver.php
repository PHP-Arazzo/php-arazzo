<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiResolutionException;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiOperationResolver;
use Throwable;

/**
 * Resolves AsyncAPI step channel targets into transport-neutral {@see AsyncChannelTarget} DTOs.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncApiChannelResolver
{
    private AsyncApiOperationResolver $operationResolver;

    private AsyncApiSourcePolicyApplicator $policyApplicator;

    public function __construct(
        ?AsyncApiOperationResolver $operationResolver = null,
        ?AsyncApiSourcePolicyApplicator $policyApplicator = null,
    ) {
        $this->operationResolver = $operationResolver ?? AsyncApiOperationResolver::make();
        $this->policyApplicator = $policyApplicator ?? new AsyncApiSourcePolicyApplicator();
    }

    public function assertSpecVersion(Step $step, ArazzoDocument $document): void
    {
        if ($document->specVersion === SpecVersion::V1_0) {
            throw AsyncApiStepException::unsupportedSpecVersion($step->stepId);
        }
    }

    public function preflight(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        return $this->operationResolver->resolve($step, $document);
    }

    public function extractProtocolFromResolved(ResolvedOperation $resolved, Step $step): string
    {
        $candidate = $resolved->normalized->resolvedServerUrl ?? $step->target->channelPath ?? '';

        return self::extractScheme($candidate);
    }

    public function resolve(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        ?SourcePolicy $sourcePolicy,
    ): AsyncChannelTarget {
        $channelPath = $step->target->channelPath;
        if ($channelPath === null || $channelPath === '') {
            throw $step->isReceiveAction()
                ? AsyncApiStepException::missingReceiveChannelPath($step->stepId)
                : AsyncApiStepException::missingSendChannelPath($step->stepId);
        }

        [$targetUrl, $resolvedServer, $sourceName, $channelAddress] = $this->resolveParts(
            $step,
            $context,
            $document,
            $channelPath,
        );

        $finalUrl = $this->policyApplicator->resolveTargetUrl($targetUrl, $resolvedServer, $sourcePolicy);
        $protocol = self::extractScheme($finalUrl);
        $brokerUri = $this->resolveBrokerUri($finalUrl, $resolvedServer, $sourcePolicy);
        $finalAddress = $resolvedServer === $channelPath
            ? ltrim((string) parse_url($finalUrl, PHP_URL_PATH), '/')
            : $channelAddress;

        return new AsyncChannelTarget(
            protocol: $protocol,
            targetUrl: $finalUrl,
            channelAddress: $finalAddress,
            brokerUri: $brokerUri,
            sourceName: $sourceName,
        );
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string, 3: string}
     */
    private function resolveParts(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        string $channelPath,
    ): array {
        $resolvedServer = null;
        $sourceName = null;
        $channelAddress = $channelPath;

        try {
            $resolved = $this->operationResolver->resolve($step, $document);
            $resolvedServer = $resolved->normalized->resolvedServerUrl;
            $channelAddress = $this->operationResolver->interpolatePath(
                $resolved->normalized->path,
                $step,
                $context,
                $document,
            );
            if ($document->findSource($resolved->source->name) !== null) {
                $sourceName = $resolved->source->name;
            }
            $targetUrl = match (true) {
                preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $channelPath) === 1 => $channelAddress,
                $resolvedServer === null || $resolvedServer === '' => $channelAddress,
                default => rtrim($resolvedServer, '/').'/'.ltrim($channelAddress, '/'),
            };
        } catch (AsyncApiResolutionException $e) {
            throw $e;
        } catch (Throwable) {
            $targetUrl = $channelPath;
        }

        return [$targetUrl, $resolvedServer, $sourceName, $channelAddress];
    }

    private function resolveBrokerUri(
        string $finalUrl,
        ?string $resolvedServer,
        ?SourcePolicy $sourcePolicy,
    ): ?string {
        $override = $sourcePolicy?->server();
        if ($sourcePolicy !== null && $override !== null && trim($override) !== '') {
            return rtrim(
                $this->policyApplicator->substituteServerVariables(trim($override), $sourcePolicy->serverVariables()),
                '/',
            );
        }

        $authority = self::extractAuthorityUri($finalUrl);
        if ($authority !== null) {
            return $authority;
        }

        if ($resolvedServer !== null && $resolvedServer !== '') {
            return $this->policyApplicator->substituteServerVariables($resolvedServer, $sourcePolicy?->serverVariables() ?? []);
        }

        return null;
    }

    private static function extractAuthorityUri(string $url): ?string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($scheme) || $scheme === '' || !is_string($host) || $host === '') {
            return null;
        }

        $port = parse_url($url, PHP_URL_PORT);

        return strtolower($scheme).'://'.$host.(is_int($port) ? ':'.$port : '');
    }

    private static function extractScheme(string $url): string
    {
        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*)://#', $url, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return '';
    }
}
