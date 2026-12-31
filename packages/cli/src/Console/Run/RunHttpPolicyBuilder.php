<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RateLimitPolicy;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Builds an optional {@see HttpPolicy} from CLI rate-limit and concurrency flags,
 * as well as the {@see ExecutionPolicy} for targeted step execution.
 *
 * @internal
 */
final readonly class RunHttpPolicyBuilder
{
    public function applyTo(InputInterface $input, ArazzoFactory $arazzo): ArazzoFactory
    {
        $policy = $this->build($input);

        return $policy !== null ? $arazzo->withProtocolPolicy($policy) : $arazzo;
    }

    public function executionPolicy(bool $noDeps): ExecutionPolicy
    {
        return ExecutionPolicy::default()->withNoDeps($noDeps);
    }

    public function build(InputInterface $input): ?HttpPolicy
    {
        $rateLimitPolicy = $this->mergeRateLimit($input, RateLimitPolicy::default());

        if ($this->isDefaultPolicy($rateLimitPolicy)) {
            return null;
        }

        return HttpPolicy::default()->withRateLimit($rateLimitPolicy);
    }

    public function mergeInto(InputInterface $input, HttpPolicy $base): HttpPolicy
    {
        $rateLimit = $this->mergeRateLimit($input, $base->rateLimit);

        if ($rateLimit == $base->rateLimit) {
            return $base;
        }

        return $base->withRateLimit($rateLimit);
    }

    private function mergeRateLimit(InputInterface $input, RateLimitPolicy $policy): RateLimitPolicy
    {
        /** @var string|null $rateLimit */
        $rateLimit = $input->getOption('rate-limit');
        /** @var string|null $rateBurst */
        $rateBurst = $input->getOption('rate-burst');
        /** @var string|null $maxConcurrency */
        $maxConcurrency = $input->getOption('max-concurrency');
        /** @var string|null $scope */
        $scope = $input->getOption('rate-limit-scope');
        $failFast = (bool) $input->getOption('rate-limit-fail-fast');

        if ($maxConcurrency !== null) {
            $policy = $policy->withMaxConcurrent((int) $maxConcurrency);
        }

        if ($scope !== null) {
            $policy = $policy->withScope($scope);
        }

        if ($failFast) {
            $policy = $policy->withFailFast(true);
        }

        if ($rateLimit !== null) {
            $burst = $rateBurst !== null ? (int) $rateBurst : $policy->burst;
            $policy = $policy->withRateLimit((float) $rateLimit, $burst);
        } elseif ($rateBurst !== null && $policy->requestsPerSecond !== null) {
            $policy = $policy->withRateLimit($policy->requestsPerSecond, (int) $rateBurst);
        }

        return $policy;
    }

    private function isDefaultPolicy(RateLimitPolicy $policy): bool
    {
        return $policy == RateLimitPolicy::default();
    }
}
