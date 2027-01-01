<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Resolver;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiResolutionException as BaseResolutionException;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException as BaseStepException;
use Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiOperationResolver as BaseOperationResolver;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiResolutionException;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Sources\Sources;

/**
 * Backward-compatible alias subclass for {@see BaseOperationResolver}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class AsyncApiOperationResolver extends BaseOperationResolver
{
    public static function make(
        ?SourceResolverInterface $sources = null,
        string $basePath = '',
        ?ExpressionInterface $expression = null,
    ): self {
        return new self(
            sources: $sources ?? Sources::make(),
            basePath: $basePath,
            expression: $expression,
        );
    }

    public function resolve(Step $step, ArazzoDocument $document): ResolvedOperation
    {
        try {
            return parent::resolve($step, $document);
        } catch (BaseResolutionException $e) {
            throw AsyncApiResolutionException::fromBase($e);
        } catch (BaseStepException $e) {
            throw AsyncApiStepException::fromBase($e);
        }
    }

    public function resolveTargetUrl(Step $step, ?WorkflowContext $context, ArazzoDocument $document): string
    {
        try {
            return parent::resolveTargetUrl($step, $context, $document);
        } catch (BaseResolutionException $e) {
            throw AsyncApiResolutionException::fromBase($e);
        } catch (BaseStepException $e) {
            throw AsyncApiStepException::fromBase($e);
        }
    }
}
