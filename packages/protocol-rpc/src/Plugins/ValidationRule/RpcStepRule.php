<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * rpc-step rules (PR #556):
 *  - rpcMethod must be source-qualified: $sourceDescriptions.<name>.<service>/<method>
 *  - the named source must exist in the document
 *  - rpcProtocol must be set whenever rpcMethod is set
 *  - request content-type must be allowed for the declared protocol
 *  - when source operations are resolved, rpcMethod must exist in the protobuf source
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class RpcStepRule implements ValidationRuleInterface
{
    private const RPC_METHOD_PATTERN = '/^\$sourceDescriptions\.[A-Za-z0-9_-]+(?:\.[A-Za-z_][A-Za-z0-9_]*)+\/[A-Za-z_][A-Za-z0-9_]*$/';

    /** @var array<string, list<string>> */
    private const CONTENT_TYPES = [
        'grpc' => ['application/grpc'],
        'grpc-web' => ['application/grpc-web+proto', 'application/grpc-web-text'],
        'twirp' => ['application/protobuf', 'application/json'],
        'connect' => ['application/json', 'application/proto', 'application/connect+json', 'application/connect+proto'],
    ];

    public function code(): string
    {
        return 'step.rpc_step';
    }

    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $i => $w) {
            foreach ($w->steps as $j => $s) {
                if ($s->target->rpcMethod !== null) {
                    $this->checkStep($s, "/workflows/{$i}/steps/{$j}", $symbols, $errors);
                }
            }
        }
    }

    private function checkStep(Step $step, string $path, SymbolTable $symbols, ErrorCollector $errors): void
    {
        /** @var string $rpcMethod */
        $rpcMethod = $step->target->rpcMethod;

        if (preg_match(self::RPC_METHOD_PATTERN, $rpcMethod) !== 1) {
            $errors->error(
                'step.rpc_step',
                "Step '{$step->stepId}' rpcMethod must be source-qualified as "
                .'$sourceDescriptions.<name>.<service>/<method>.',
                $path,
            );

            return;
        }

        $sourceName = explode('.', $rpcMethod)[1];
        if ($step->target->rpcProtocol === null) {
            $errors->error('step.rpc_step', "Step '{$step->stepId}' rpcMethod requires rpcProtocol to be set.", $path);
        } elseif (!isset($symbols->sourceDescriptions[$sourceName])) {
            $errors->error('step.rpc_step', "Step '{$step->stepId}' rpcMethod references unknown source '{$sourceName}'.", $path);
        } elseif (($type = $step->io->requestBody?->contentType) !== null
            && !in_array($type, self::CONTENT_TYPES[$step->target->rpcProtocol->value], true)) {
            $errors->error(
                'step.rpc_step',
                "Step '{$step->stepId}' content type '{$type}' is not allowed for {$step->target->rpcProtocol->value} RPC.",
                $path,
            );
        } elseif ($symbols->knownOperations->covers($sourceName)
            && !$this->isKnownMethod($symbols, $sourceName, $rpcMethod)) {
            $errors->error(
                'step.rpc_step',
                "Step '{$step->stepId}' uses unresolved rpcMethod '{$rpcMethod}' in protobuf source '{$sourceName}'.",
                $path.'/rpcMethod',
            );
        }
    }

    private function isKnownMethod(SymbolTable $symbols, string $sourceName, string $rpcMethod): bool
    {
        if ($symbols->knownOperations->has($sourceName, $rpcMethod)) {
            return true;
        }

        $prefix = '$sourceDescriptions.'.$sourceName.'.';
        if (str_starts_with($rpcMethod, $prefix)) {
            return $symbols->knownOperations->has($sourceName, substr($rpcMethod, strlen($prefix)));
        }

        return false;
    }
}
