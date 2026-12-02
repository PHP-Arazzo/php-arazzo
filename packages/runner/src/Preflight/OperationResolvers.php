<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Preflight;

use Alama\Arazzo\Contracts\Interfaces\OperationResolverInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Runner\Exceptions\OperationResolutionException;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class OperationResolvers
{
    /**
     * @param  iterable<OperationResolverInterface>  $resolvers
     */
    public function __construct(
        private iterable $resolvers,
    ) {}

    public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver->supportsStep($step, $document)) {
                return $resolver->resolve($step, $document);
            }
        }

        throw OperationResolutionException::unsupportedStep($step->stepId);
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver->supportsStep($step, $document)) {
                return true;
            }
        }

        return false;
    }
}
