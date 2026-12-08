<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Data\ReferenceKind;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Expression\Interfaces\ParserInterface;
use Alama\Arazzo\Expression\Parser;
use Alama\Arazzo\Expression\Support\ExpressionWalker;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class ExpressionUnresolvedWorkflowRefRule implements ValidationRuleInterface
{
    public function __construct(
        private readonly ParserInterface $parser = new Parser(),
        private readonly ExpressionWalker $walker = new ExpressionWalker(),
    ) {}

    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        $invokedByWorkflow = $this->buildInvokedMap($doc, $symbols);

        foreach ($this->walker->walk($doc, $symbols) as $site) {
            $ref = $this->parser->projectReferences($site->expression->raw);
            if ($ref === null || $ref->kind !== ReferenceKind::Workflow) {
                continue;
            }

            $target = $symbols->workflows[$ref->target] ?? null;
            if ($target === null) {
                $errors->error($this->code(), "Expression references unknown workflow '{$ref->target}'.", $site->pointer);

                continue;
            }

            $invoked = $site->workflow !== null
                ? ($invokedByWorkflow[spl_object_id($site->workflow)] ?? [])
                : [];

            if (!isset($site->workflow->dependsOn[$ref->target]) && !isset($invoked[$ref->target])) {
                $errors->error($this->code(), "Expression references workflow '{$ref->target}' which is not in dependsOn.", $site->pointer);

                continue;
            }

            $bag = $ref->part === 'inputs' ? $target->inputs : $target->outputs;
            if (!isset($bag[$ref->name])) {
                $errors->error($this->code(), "Workflow '{$ref->target}' has no {$ref->part}.{$ref->name}.", $site->pointer);
            }
        }
    }

    /**
     * @return array<int, array<string, true>>
     */
    private function buildInvokedMap(ArazzoDocument $doc, SymbolTable $symbols): array
    {
        $invokedByWorkflow = [];
        foreach ($doc->workflows as $wf) {
            $workflowSymbols = $symbols->workflows[$wf->workflowId] ?? null;
            if ($workflowSymbols === null) {
                continue;
            }
            $invoked = [];
            foreach ($wf->steps as $s) {
                if ($s->target->workflowId !== null) {
                    $invoked[$s->target->workflowId] = true;
                }
            }
            $invokedByWorkflow[spl_object_id($workflowSymbols)] = $invoked;
        }

        return $invokedByWorkflow;
    }

    public function code(): string
    {
        return 'expr.unresolved_workflow_ref';
    }
}
