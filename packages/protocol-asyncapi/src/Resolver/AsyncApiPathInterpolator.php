<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Resolver;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\ReusableParameterResolver;
use Alama\Arazzo\Expression\Expression;
use Stringable;

/**
 * Interpolates `{param}` tokens in AsyncAPI channel paths.
 *
 * @internal
 */
final class AsyncApiPathInterpolator
{
    public function __construct(
        private readonly ?ExpressionInterface $expression = null,
    ) {}

    public function interpolate(string $path, Step $step, ?WorkflowContext $context, ArazzoDocument $document): string
    {
        if (!str_contains($path, '{')) {
            return $path;
        }

        $parameters = new ReusableParameterResolver()->resolve($step->io->parameters, $document);
        if ($parameters === []) {
            return $path;
        }

        $evalContext = $context !== null ? new EvaluationContext($context, $step, $document) : null;
        $resolver = $this->expression ?? Expression::make();

        $replacements = [];
        foreach ($parameters as $parameter) {
            $val = $parameter->value;
            if ($evalContext !== null) {
                $val = $resolver->resolveValue($val, $evalContext);
            }

            $stringVal = is_scalar($val) || $val instanceof Stringable ? (string) $val : '';
            $replacements['{'.$parameter->name.'}'] = $stringVal;
        }

        return strtr($path, $replacements);
    }
}
