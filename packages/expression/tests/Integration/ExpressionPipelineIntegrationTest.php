<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\ResponseTransfer;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;

it('evaluates typed runtime expressions, braced/legacy interpolation, selectors, and payload replacements end-to-end', function (): void {
    $expr = Expression::make();

    $wfContext = new WorkflowContext(
        definitionId: 'def-expr',
        inputs: [
            'userId' => 42,
            'active' => false,
            'count' => 0,
            'tags' => ['alpha', 'beta'],
            'empty' => null,
            'tenant' => 'acme',
        ],
        steps: [
            'fetchOrder' => [
                'response' => [
                    'statusCode' => 200,
                    'headers' => ['X-Correlation-Id' => 'corr-99'],
                    'body' => [
                        'order' => [
                            'id' => 'ord-7',
                            'total' => 0,
                            'items' => [
                                ['sku' => 'A1', 'price' => 10],
                                ['sku' => 'B2', 'price' => 20],
                            ],
                        ],
                    ],
                ],
                'outputs' => [
                    'orderId' => 'ord-7',
                ],
            ],
        ],
        workflowId: 'checkout',
        executionId: 'exec-expr-1',
    );

    $evalCtx = new EvaluationContext($wfContext, 'fetchOrder');

    // Parse + reference projection + embedded segment splitting.
    $stepRef = $expr->expressionReferences('$steps.fetchOrder.outputs.orderId');
    expect($expr->parseExpression('$steps.fetchOrder.outputs.orderId'))->toBeNull()
        ->and($expr->parseExpression('$invalid..syntax'))->not->toBeNull()
        ->and($stepRef?->target)->toBe('fetchOrder')
        ->and($stepRef?->part)->toBe('outputs')
        ->and($stepRef?->name)->toBe('orderId')
        ->and($expr->parseEmbedded('tenant={$inputs.tenant}/order={$steps.fetchOrder.outputs.orderId}', SpecVersion::V1_1))->not->toBeEmpty();

    // resolveValue preserves native scalar/array/null types for bare expressions,
    // and interpolates braced {$...} and legacy ${...} templates.
    expect($expr->resolveValue('$inputs.userId', $evalCtx))->toBe(42)
        ->and($expr->resolveValue('$inputs.active', $evalCtx))->toBeFalse()
        ->and($expr->resolveValue('$inputs.count', $evalCtx))->toBe(0)
        ->and($expr->resolveValue('$inputs.tags', $evalCtx))->toBe(['alpha', 'beta'])
        ->and($expr->resolveValue('$inputs.empty', $evalCtx))->toBeNull()
        ->and($expr->resolveValue('https://{$inputs.tenant}.test/orders/{$steps.fetchOrder.outputs.orderId}', $evalCtx))
        ->toBe('https://acme.test/orders/ord-7')
        ->and($expr->resolveValue('order=${steps.fetchOrder.outputs.orderId}', $evalCtx))
        ->toBe('order=ord-7')
        ->and($expr->resolveValue(new Selector(
            context: '$response.body',
            selector: '$.order.items[1].sku',
            type: ExpressionType::JsonPath,
        ), $evalCtx))->toBe('B2');

    // replacePayload combines JSON Pointer targets with runtime expression resolution.
    $step = new Step(
        stepId: 'submitOrder',
        description: null,
        target: StepTarget::http(operationId: 'submit'),
        flow: new StepFlow(),
        io: new StepIo(
            requestBody: new RequestBody(
                contentType: 'application/json',
                payload: [
                    'orderId' => 'placeholder',
                    'userId' => 0,
                    'meta' => ['trace' => 'none'],
                    'items' => [
                        ['sku' => 'OLD'],
                    ],
                ],
                replacements: [
                    new PayloadReplacement(target: '/orderId', value: '$steps.fetchOrder.outputs.orderId'),
                    new PayloadReplacement(target: '/userId', value: '$inputs.userId'),
                    new PayloadReplacement(target: '/meta/trace', value: 'trace-{$inputs.tenant}'),
                    new PayloadReplacement(target: '/items/0/sku', value: 'NEW-SKU'),
                ],
            ),
        ),
    );

    $replaced = $expr->replacePayload(
        $step,
        $step->io->requestBody->payload,
        static fn (PayloadReplacement $r): mixed => $expr->resolveValue($r->value, $evalCtx),
        $wfContext,
    );

    expect($replaced)->toBe([
        'orderId' => 'ord-7',
        'userId' => 42,
        'meta' => ['trace' => 'trace-acme'],
        'items' => [
            ['sku' => 'NEW-SKU'],
        ],
    ]);
});

it('evaluates simple, regex, JSONPath RFC 9535, and namespaced XPath criteria over ResponseTransfer views including falsy values', function (): void {
    $expr = Expression::make();

    // 1. JSON ResponseTransfer with falsy fields (0, false, "").
    $jsonTransfer = new ResponseTransfer(
        status: 200,
        headers: ['Content-Type' => 'application/json', 'X-Env' => 'prod-eu-1'],
        rawBody: '{"errors":0,"blocked":false,"reason":"","status":"READY"}',
        views: [
            'json' => [
                'errors' => 0,
                'blocked' => false,
                'reason' => '',
                'status' => 'READY',
            ],
        ],
    );

    $jsonStep = new Step(
        stepId: 'jsonCheck',
        description: null,
        target: StepTarget::http(operationId: 'check'),
        flow: new StepFlow(),
        io: new StepIo(
            successCriteria: [
                new SuccessCriterion(context: null, condition: '$statusCode == 200', type: null),
                new SuccessCriterion(context: '$response.header.X-Env', condition: '^prod-[a-z]{2}-[0-9]+$', type: CriterionType::Regex),
                new SuccessCriterion(context: '$response.body', condition: '$.errors', type: CriterionType::JsonPath),
                new SuccessCriterion(context: '$response.body', condition: '$.blocked', type: CriterionType::JsonPath),
                new SuccessCriterion(context: '$response.body', condition: '$.reason', type: CriterionType::JsonPath),
                new SuccessCriterion(context: '$response.body', condition: '$.status', type: CriterionType::JsonPath),
            ],
        ),
    );

    $jsonCtx = new WorkflowContext(
        definitionId: 'def-crit',
        steps: [
            'jsonCheck' => [
                'response' => [
                    'statusCode' => 200,
                    'headers' => ['X-Env' => 'prod-eu-1'],
                    'body' => $jsonTransfer,
                ],
            ],
        ],
    );

    $jsonResults = $expr->evaluateCriteria($jsonStep->successCriteria(), $jsonStep, $jsonCtx);
    expect($jsonResults->criteriaMet())->toBeTrue()
        ->and($expr->evaluateSuccessCriteria($jsonStep, $jsonCtx))->toBeTrue();

    // 2. XML ResponseTransfer with XML namespaces and falsy numeric result.
    $xml = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><ns:CalcResponse xmlns:ns="urn:calc"><ns:result>0</ns:result><ns:ok>false</ns:ok></ns:CalcResponse></soap:Body></soap:Envelope>';
    $xmlTransfer = new ResponseTransfer(
        status: 200,
        headers: ['Content-Type' => 'text/xml'],
        rawBody: $xml,
        views: ['xml' => $xml],
    );

    $xpathStep = new Step(
        stepId: 'xmlCheck',
        description: null,
        target: StepTarget::http(operationId: 'calc'),
        flow: new StepFlow(),
        io: new StepIo(
            successCriteria: [
                new SuccessCriterion(context: null, condition: '$statusCode == 200', type: null),
                new SuccessCriterion(
                    context: '$response.body',
                    condition: "//*[local-name()='CalcResponse']/*[local-name()='result']",
                    type: CriterionType::XPath,
                    version: 'xpath-10',
                ),
                new SuccessCriterion(
                    context: '$response.body',
                    condition: "//*[local-name()='CalcResponse']/*[local-name()='result'] = 0",
                    type: CriterionType::XPath,
                    version: 'xpath-10',
                ),
            ],
        ),
    );

    $xmlCtx = new WorkflowContext(
        definitionId: 'def-xml',
        steps: [
            'xmlCheck' => [
                'response' => [
                    'statusCode' => 200,
                    'body' => $xmlTransfer,
                ],
            ],
        ],
    );

    $xmlEvalCtx = new EvaluationContext($xmlCtx, 'xmlCheck');
    $nsSelector = new Selector(
        context: '$response.body',
        selector: 'string(//ns:CalcResponse/ns:ok)',
        type: ExpressionType::XPath,
        version: 'xpath-10',
        namespaces: ['ns' => 'urn:calc'],
    );

    expect($expr->evaluateSuccessCriteria($xpathStep, $xmlCtx))->toBeTrue()
        ->and($expr->evaluateSelector($nsSelector, $xmlEvalCtx))->toBe('false')
        ->and($expr->xpath('string(//ns:CalcResponse/ns:ok)', $xml, 'xpath-10', ['ns' => 'urn:calc']))->toBe('false');
});

it('isolates custom selector, expression, and criterion plugins per Expression instance and preserves them across rebinding', function (): void {
    $customExprPlugin = new class() implements ExpressionEvaluatorPluginInterface
    {
        public function name(): string
        {
            return 'custom_magic_expr';
        }

        public function priority(): int
        {
            return 100;
        }

        public function supports(SpecExpression $expression): bool
        {
            return $expression->raw === '$custom.magic';
        }

        public function evaluate(SpecExpression $expression, mixed $context): mixed
        {
            return 'MAGIC-42';
        }
    };

    $customCriterionPlugin = new class() implements CriterionEvaluatorPluginInterface
    {
        public function name(): string
        {
            return 'custom_magic_criterion';
        }

        public function priority(): int
        {
            return 100;
        }

        public function supports(CriterionType|SuccessCriterion $criterion): bool
        {
            return $criterion instanceof SuccessCriterion && $criterion->condition === 'ALWAYS_MAGIC';
        }

        public function evaluate(SuccessCriterion $criterion, mixed $context, Step $step, WorkflowContextInterface $workflowContext): bool
        {
            return true;
        }
    };

    $customSelectorPlugin = new class() implements SelectorPluginInterface
    {
        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return 'OVERRIDDEN:'.$expression;
        }

        public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool
        {
            return $expression === '$.exists';
        }

        public function supportedVersions(): array
        {
            return ['custom-1'];
        }
    };

    $base = Expression::make();
    // Register expression + criterion plugins first, then rebind selector plugin to verify preservation!
    $customized = $base
        ->withExpressionPlugin($customExprPlugin)
        ->withCriterionPlugin($customCriterionPlugin)
        ->withSelectorPlugin($customSelectorPlugin, ExpressionType::JsonPath);

    $ctx = new WorkflowContext('def-iso');
    $evalCtx = new EvaluationContext($ctx);
    $step = new Step(
        stepId: 's1',
        description: null,
        target: StepTarget::http(operationId: 'op'),
        flow: new StepFlow(),
        io: new StepIo(
            successCriteria: [new SuccessCriterion(context: null, condition: 'ALWAYS_MAGIC', type: null)],
        ),
    );

    expect($customized->evaluate(new SpecExpression('$custom.magic'), $evalCtx))->toBe('MAGIC-42')
        ->and($customized->evaluateSuccessCriteria($step, $ctx))->toBeTrue()
        ->and($customized->jsonPath('$.foo', ['foo' => 'bar']))->toBe('OVERRIDDEN:$.foo')
        ->and($customized->supportedSelectorVersions(ExpressionType::JsonPath))->toBe(['custom-1']);

    // Base instance remains completely untouched.
    expect($base->jsonPath('$.foo', ['foo' => 'bar']))->toBe('bar')
        ->and($base->evaluateSuccessCriteria($step, $ctx))->toBeFalse();
});
