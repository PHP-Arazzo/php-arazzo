<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression;

use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Expression\Data\EvaluationContext;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;

/**
 * @internal stays out of the advertised contract; consumed by the Expression facade.
 */
final class SelectorEvaluator
{
    public function __construct(
        private SelectorPluginRegistry $plugins,
        private ExpressionEvaluator $expressions,
    ) {}

    public function evaluate(Selector $sel, EvaluationContext $context): mixed
    {
        // Spec default when context is omitted: the current step's response body.
        $root = $sel->context !== null
            ? $this->expressions->evaluate(new Expression($sel->context), $context)
            : $context->defaultRootBody();

        $plugin = $this->plugins->get($sel->type);

        $location = 'workflows/'.($context->getWorkflowContext()->getWorkflowId() ?? 'unknown').'/steps/'.($context->getCurrentStepId() ?? '');

        if ($plugin === null) {
            throw SelectorEvaluationException::noPluginRegistered($sel->type->value, $location);
        }

        try {
            return $plugin->evaluate($root, $sel->selector, $sel->version, $sel->namespaces);
        } catch (SelectorEvaluationException $e) {
            // Enrich capability errors with the document location.
            throw SelectorEvaluationException::atLocation($e, $location);
        }
    }
}
