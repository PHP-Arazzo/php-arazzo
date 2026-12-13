<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Ast;

use Alama\Arazzo\Contracts\Data\ExpressionReference;
use Alama\Arazzo\Contracts\Data\ReferenceKind;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class WorkflowRef extends ExpressionAst
{
    /**
     * @param  'inputs'|'outputs'  $partKind
     */
    public function __construct(
        public string $workflowId,
        public string $partKind,
        public string $name,
        public ?string $jsonPointer = null,
    ) {}

    public function mapToExpressionReference(): ExpressionReference
    {
        return new ExpressionReference(
            ReferenceKind::Workflow,
            $this->workflowId,
            $this->partKind,
            $this->name,
            jsonPointer: $this->jsonPointer,
        );
    }
}
