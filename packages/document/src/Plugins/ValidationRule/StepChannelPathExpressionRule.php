<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepChannelPathExpressionRule implements ValidationRuleInterface
{
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $wi => $w) {
            foreach ($w->steps as $si => $s) {
                $target = $s->target;

                // channelPath must be a valid runtime expression per the
                // Arazzo runtime-expression ABNF: either `$expression` or
                // `{$expression}` embedded form.
                if ($target->channelPath !== null
                    && !str_starts_with($target->channelPath, '$')
                    && !str_starts_with($target->channelPath, '{$')) {
                    $errors->error(
                        $this->code(),
                        "Step '{$s->stepId}' field 'channelPath' must be a runtime expression starting with '\$'.",
                        "/workflows/{$wi}/steps/{$si}/channelPath",
                    );
                }
            }
        }
    }

    public function code(): string
    {
        return 'step.channel_path_expression';
    }
}
