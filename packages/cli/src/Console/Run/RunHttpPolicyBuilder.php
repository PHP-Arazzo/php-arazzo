<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RateLimitPolicy;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Builds an optional {@see HttpPolicy} from CLI rate-limit and concurrency flags.
 *
 * @internal
 */
final readonly class RunHttpPolicyBuilder
{
    public function applyTo(InputInterface $input, Arazzo $arazzo): Arazzo
    {
        $policy = $this->build($input);

        return $policy !== null ? $arazzo->withProtocolPolicy($policy) : $arazzo;
    }

    public function build(InputInterface $input): ?HttpPolicy
    {
        $rateLimitPolicy = $this->parseRateLimitPolicy($input);

        if ($this->isDefaultPolicy($rateLimitPolicy)) {
            return null;
        }

        return HttpPolicy::default()->withRateLimit($rateLimitPolicy);
    }

    private function parseRateLimitPolicy(InputInterface $input): RateLimitPolicy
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

        $policy = RateLimitPolicy::default();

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
            $burst = $rateBurst !== null ? (int) $rateBurst : RateLimitPolicy::DEFAULT_BURST;
            $policy = $policy->withRateLimit((float) $rateLimit, $burst);
        }

        return $policy;
    }

    private function isDefaultPolicy(RateLimitPolicy $policy): bool
    {
        return $policy->requestsPerSecond === null
            && $policy->burst === RateLimitPolicy::DEFAULT_BURST
            && $policy->maxConcurrent === RateLimitPolicy::DEFAULT_MAX_CONCURRENT
            && $policy->scope === RateLimitPolicy::DEFAULT_SCOPE
            && $policy->failFast === RateLimitPolicy::DEFAULT_FAIL_FAST;
    }
}
