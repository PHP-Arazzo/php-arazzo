<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolPolicies;
use Alama\Arazzo\Contracts\Composition\SourceContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcExecutionException;
use Alama\Arazzo\Protocol\Rpc\Plugins\Protocol\RpcProtocolExtension;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransfer;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class RpcIntegrationClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $bodies = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(private array $responses = []) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[] = (string) $request->getBody();

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'application/protobuf'], '');
    }
}

function rpcIntegrationContext(ClientInterface $client, array $protoFiles): ProtocolContext
{
    $factory = new HttpFactory();
    $fetcher = new class($protoFiles) implements SourceFetcherInterface, SourceResolverInterface
    {
        /** @param array<string, string> $files */
        public function __construct(private readonly array $files) {}

        public function fetch(string $urlOrPath, string $basePath = ''): string
        {
            if (isset($this->files[$urlOrPath])) {
                return $this->files[$urlOrPath];
            }

            if (is_file($urlOrPath)) {
                return (string) file_get_contents($urlOrPath);
            }

            throw new RuntimeException("Missing proto {$urlOrPath}");
        }

        public function resolve(SourceDescription $source, string $basePath = ''): SourceDocument
        {
            throw new RuntimeException('Not used by Protobuf fetcher.');
        }
    };

    return new ProtocolContext(
        expression: Expression::make(),
        sources: new SourceContext(resolver: $fetcher, fetcher: $fetcher),
        transport: TransportContext::fromPsrClient($client, $factory),
        observability: ObservabilityContext::make(),
        policies: ProtocolPolicies::empty()->with(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true)),
    );
}

function rpcGrpcFrame(string $binary): string
{
    return "\x00".pack('N', strlen($binary)).$binary;
}

it('executes Protobuf RPC across all 4 wire profiles (grpc, grpc-web, twirp, connect) with metadata headers and response unwrapping', function (): void {
    $protoPath = realpath(__DIR__.'/../Fixtures/calculator.proto');
    expect($protoPath)->not->toBeFalse();

    $codec = new RpcMessageCodec();
    $rawResult = $codec->encodeBinary(
        [['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false]],
        ['result' => 99],
    );

    $client = new RpcIntegrationClient([
        // 1. grpc (5-byte length-prefixed frame + grpc-status: 0)
        new Response(200, ['Content-Type' => 'application/grpc', 'grpc-status' => '0'], rpcGrpcFrame($rawResult)),
        // 2. grpc-web (5-byte length-prefixed frame)
        new Response(200, ['Content-Type' => 'application/grpc-web+proto', 'grpc-status' => '0'], rpcGrpcFrame($rawResult)),
        // 3. twirp (raw protobuf binary)
        new Response(200, ['Content-Type' => 'application/protobuf'], $rawResult),
        // 4. connect (raw protobuf or JSON)
        new Response(200, ['Content-Type' => 'application/proto'], $rawResult),
    ]);

    $ctx = rpcIntegrationContext($client, []);
    $bindings = (new RpcProtocolExtension())->register($ctx, new ProtocolBindings());
    $executor = $bindings->executors[0];

    $doc = Document::make()->loadFromYaml(<<<YAML
        arazzo: "1.2.0"
        info: { title: All 4 RPC Wire Profiles, version: "1.0" }
        sourceDescriptions:
          - { name: calc, url: {$protoPath}, type: protobuf }
        workflows:
          - workflowId: profiles
            steps:
              - stepId: grpcStep
                rpcMethod: "\$sourceDescriptions.calc.CalculatorService/Add"
                rpcProtocol: grpc
                parameters:
                  - { name: x-tenant, in: metadata, value: "acme-rpc" }
                  - { name: a, value: 40 }
                  - { name: b, value: 59 }
              - stepId: grpcWebStep
                rpcMethod: "\$sourceDescriptions.calc.CalculatorService/Add"
                rpcProtocol: grpc-web
                parameters:
                  - { name: a, value: 40 }
                  - { name: b, value: 59 }
              - stepId: twirpStep
                rpcMethod: "\$sourceDescriptions.calc.CalculatorService/Add"
                rpcProtocol: twirp
                parameters:
                  - { name: a, value: 40 }
                  - { name: b, value: 59 }
              - stepId: connectStep
                rpcMethod: "\$sourceDescriptions.calc.CalculatorService/Add"
                rpcProtocol: connect
                parameters:
                  - { name: a, value: 40 }
                  - { name: b, value: 59 }
              - stepId: missingMethod
                rpcMethod: "\$sourceDescriptions.calc.CalculatorService/Nope"
                rpcProtocol: twirp
        YAML);

    $steps = $doc->firstWorkflow()->steps->all();

    // Preflight validates all 4 valid steps and rejects the unknown method with zero HTTP calls.
    for ($i = 0; $i < 4; $i++) {
        $executor->preflight($steps[$i], $doc);
    }
    expect(fn () => $executor->preflight($steps[4], $doc))->toThrow(RpcExecutionException::class);
    expect($client->requests)->toBeEmpty();

    $wfCtx = (new WorkflowContext('def-rpc', [], [], [], 'profiles', 'exec-rpc-1'))
        ->withActiveSourcePolicy(SourcePolicy::default()->withServer('https://rpc.example/demo.calculator.CalculatorService/Add'));
    $expectedTypes = ['application/grpc', 'application/grpc-web+proto', 'application/protobuf', 'application/proto'];

    $expr = Expression::make();
    for ($i = 0; $i < 4; $i++) {
        $outcome = $executor->execute($steps[$i], $wfCtx, $doc, 'exec-rpc-'.$i);
        $transfer = $outcome->responseBody['transfer'] ?? null;
        expect($outcome->isFailed())->toBeFalse()
            ->and($transfer)->toBeInstanceOf(RpcResponseTransfer::class)
            ->and($client->requests[$i]->getHeaderLine('Content-Type'))->toContain($expectedTypes[$i]);

        // Verify RpcResponseTransfer unwraps transparently for JSONPath and JSON Pointer expressions.
        $stepCtx = new WorkflowContext(
            definitionId: 'def-rpc',
            steps: [
                $steps[$i]->stepId => [
                    'response' => [
                        'statusCode' => $outcome->statusCode,
                        'headers' => $outcome->responseHeaders,
                        'body' => $transfer,
                    ],
                ],
            ],
        );
        $evalCtx = new EvaluationContext($stepCtx, $steps[$i]->stepId);
        expect($expr->resolveValue('$response.body#/result', $evalCtx))->toBe(99)
            ->and($expr->evaluateSelector(new Selector('$response.body', '$.result', ExpressionType::JsonPath), $evalCtx))->toBe(99);
    }

    // Metadata header propagated on gRPC request, and 5-byte gRPC frame prefix present on grpc & grpc-web bodies.
    expect($client->requests[0]->getHeaderLine('x-tenant'))->toBe('acme-rpc')
        ->and(strlen($client->bodies[0]))->toBeGreaterThan(5)
        ->and($client->bodies[0][0])->toBe("\x00")
        ->and(unpack('Nlen', substr($client->bodies[0], 1, 4))['len'])->toBe(strlen($client->bodies[0]) - 5)
        ->and($client->bodies[1][0])->toBe("\x00");
});

it('encodes repeated scalar protobuf fields and maps non-OK gRPC and Twirp error statuses to failed outcomes', function (): void {
    $customProto = <<<'PROTO'
        syntax = "proto3";
        package demo.tags;

        message TagRequest {
          string title = 1;
          repeated string tags = 2;
          bool published = 3;
        }

        message TagResponse {
          string id = 1;
          repeated string tags = 2;
        }

        service TagService {
          rpc Create (TagRequest) returns (TagResponse);
        }
        PROTO;

    $codec = new RpcMessageCodec();
    $respBytes = $codec->encodeBinary(
        [
            ['name' => 'id', 'type' => 'string', 'number' => 1, 'repeated' => false],
            ['name' => 'tags', 'type' => 'string', 'number' => 2, 'repeated' => true],
        ],
        ['id' => 'tag-7', 'tags' => ['php', 'arazzo']],
    );

    $client = new RpcIntegrationClient([
        // 1. Successful Twirp call with repeated fields.
        new Response(200, ['Content-Type' => 'application/protobuf'], $respBytes),
        // 2. gRPC PERMISSION_DENIED (grpc-status: 7).
        new Response(200, ['Content-Type' => 'application/grpc', 'grpc-status' => '7', 'grpc-message' => 'forbidden'], ''),
        // 3. Twirp 404 JSON error.
        new Response(404, ['Content-Type' => 'application/json'], '{"code":"not_found","msg":"tag missing"}'),
    ]);

    $ctx = rpcIntegrationContext($client, ['mem://tags.proto' => $customProto]);
    $bindings = (new RpcProtocolExtension())->register($ctx, new ProtocolBindings());
    $executor = $bindings->executors[0];

    $doc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.2.0"
        info: { title: Repeated & Errors, version: "1.0" }
        sourceDescriptions:
          - { name: tags, url: "mem://tags.proto", type: protobuf }
        workflows:
          - workflowId: tagFlow
            steps:
              - stepId: createTwirp
                rpcMethod: "$sourceDescriptions.tags.TagService/Create"
                rpcProtocol: twirp
                parameters:
                  - { name: title, value: "Hello" }
                  - { name: tags, value: ["php", "arazzo"] }
                  - { name: published, value: true }
              - stepId: createGrpc
                rpcMethod: "$sourceDescriptions.tags.TagService/Create"
                rpcProtocol: grpc
                parameters:
                  - { name: title, value: "Denied" }
        YAML);

    $steps = $doc->firstWorkflow()->steps->all();
    $wfCtx = (new WorkflowContext('def-tags', [], [], [], 'tagFlow', 'exec-tags'))
        ->withActiveSourcePolicy(SourcePolicy::default()->withServer('https://tags.example/demo.tags.TagService/Create'));

    $ok = $executor->execute($steps[0], $wfCtx, $doc, 'exec-tags-1');
    $decodedReq = $codec->decodeBinary(
        [
            ['name' => 'title', 'type' => 'string', 'number' => 1, 'repeated' => false],
            ['name' => 'tags', 'type' => 'string', 'number' => 2, 'repeated' => true],
            ['name' => 'published', 'type' => 'bool', 'number' => 3, 'repeated' => false],
        ],
        $client->bodies[0],
    );

    $tagTransfer = $ok->responseBody['transfer'] ?? null;
    expect($ok->isFailed())->toBeFalse()
        ->and($decodedReq)->toEqual(['title' => 'Hello', 'tags' => ['php', 'arazzo'], 'published' => true])
        ->and($tagTransfer)->toBeInstanceOf(RpcResponseTransfer::class)
        ->and($tagTransfer->view('proto'))->toBe(['id' => 'tag-7', 'tags' => ['php', 'arazzo']]);

    // Non-OK gRPC status maps to failed outcome.
    $grpcDenied = $executor->execute($steps[1], $wfCtx, $doc, 'exec-tags-2');
    expect($grpcDenied->isFailed())->toBeTrue();

    // Twirp HTTP 404 JSON error maps to failed rpc-error outcome with Twirp code and message.
    $twirpNotFound = $executor->execute($steps[0], $wfCtx, $doc, 'exec-tags-3');
    expect($twirpNotFound->isFailed())->toBeTrue()
        ->and($twirpNotFound->failureCategory)->toBe('rpc-error')
        ->and($twirpNotFound->responseBody['rpc.error'])->toBe('not_found')
        ->and($twirpNotFound->responseBody['rpc.message'])->toBe('tag missing');
});

it('executes a real-world proto3 vertical slice with option blocks, optional fields, nested enums, leading-dot types, payload, credentials, and step outputs', function (): void {
    $proto = <<<'PROTO'
        syntax = "proto3";

        package acme.orders.v1;

        import "google/protobuf/empty.proto";

        option (doc) = "Orders API with \"escaped\" quotes";

        service OrderService {
          rpc CreateOrder (CreateOrderRequest) returns (CreateOrderResponse) {
            option (google.api.http) = {
              post: "/v1/orders"
              body: "*"
            };
          }

          rpc Health (.google.protobuf.Empty) returns (.google.protobuf.Empty) {
            option deprecated = true;
          }
        }

        message CreateOrderRequest {
          enum Priority {
            PRIORITY_UNSPECIFIED = 0;
            PRIORITY_HIGH = 1;
          }

          string sku = 1;
          optional int32 quantity = 2;
        }

        message CreateOrderResponse {
          string order_id = 1;
          int32 total_cents = 2;
        }
        PROTO;

    $codec = new RpcMessageCodec();
    $respBytes = $codec->encodeBinary(
        [
            ['name' => 'order_id', 'type' => 'string', 'number' => 1, 'repeated' => false],
            ['name' => 'total_cents', 'type' => 'int32', 'number' => 2, 'repeated' => false],
        ],
        ['order_id' => 'ord-100', 'total_cents' => 2500],
    );

    $client = new RpcIntegrationClient([
        new Response(200, ['Content-Type' => 'application/grpc', 'grpc-status' => '0'], rpcGrpcFrame($respBytes)),
        new Response(200, ['Content-Type' => 'application/protobuf'], $respBytes),
    ]);

    $ctx = rpcIntegrationContext($client, ['mem://orders.proto' => $proto]);
    $bindings = (new RpcProtocolExtension())->register($ctx, new ProtocolBindings());
    $executor = $bindings->executors[0];

    $doc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.2.0"
        info: { title: Orders RPC Vertical Slice, version: "1.0" }
        sourceDescriptions:
          - { name: orders, url: "mem://orders.proto", type: protobuf }
        workflows:
          - workflowId: createOrders
            steps:
              - stepId: createGrpc
                rpcMethod: "$sourceDescriptions.orders.acme.orders.v1.OrderService/CreateOrder"
                rpcProtocol: grpc
                requestBody:
                  contentType: application/grpc
                  payload:
                    sku: "BOOK-1"
                    quantity: 1
                  replacements:
                    - target: /quantity
                      value: $inputs.qty
                outputs:
                  orderId: $response.body#/order_id
                  totalCents:
                    context: $response.body
                    selector: $.total_cents
                    type: jsonpath
              - stepId: createTwirp
                rpcMethod: "$sourceDescriptions.orders.OrderService/CreateOrder"
                rpcProtocol: twirp
                requestBody:
                  contentType: application/protobuf
                  payload:
                    sku: "BOOK-2"
                    quantity: 3
                outputs:
                  orderId: $response.body#/order_id
        YAML);

    $steps = $doc->firstWorkflow()->steps->all();
    $wfCtx = (new WorkflowContext('def-orders', inputs: ['qty' => 5], workflowId: 'createOrders', executionId: 'exec-ord'))
        ->withActiveSourcePolicy(
            SourcePolicy::default()
                ->withServer('https://198.51.100.20:8443')
                ->withHeader('X-Tenant', 'acme')
                ->withCredential('auth', Credential::bearer('live-token')),
        );

    $grpcOutcome = $executor->execute($steps[0], $wfCtx, $doc, 'exec-ord-1');
    $twirpOutcome = $executor->execute($steps[1], $wfCtx, $doc, 'exec-ord-2');

    expect($grpcOutcome->isFailed())->toBeFalse()
        ->and((string) $client->requests[0]->getUri())->toBe('https://198.51.100.20:8443/acme.orders.v1.OrderService/CreateOrder')
        ->and($client->requests[0]->getHeaderLine('Authorization'))->toBe('Bearer live-token')
        ->and($client->requests[0]->getHeaderLine('X-Tenant'))->toBe('acme')
        ->and($grpcOutcome->outputs)->toBe(['orderId' => 'ord-100', 'totalCents' => 2500]);

    $unframedGrpcReq = $codec->unframe($client->bodies[0]);
    expect($unframedGrpcReq)->not->toBeNull()
        ->and($codec->decodeBinary(
            [
                ['name' => 'sku', 'type' => 'string', 'number' => 1, 'repeated' => false],
                ['name' => 'quantity', 'type' => 'int32', 'number' => 2, 'repeated' => false],
            ],
            $unframedGrpcReq,
        ))->toBe(['sku' => 'BOOK-1', 'quantity' => 5]);

    expect($twirpOutcome->isFailed())->toBeFalse()
        ->and((string) $client->requests[1]->getUri())->toBe('https://198.51.100.20:8443/twirp/acme.orders.v1.OrderService/CreateOrder')
        ->and($client->requests[1]->getHeaderLine('Authorization'))->toBe('Bearer live-token')
        ->and($twirpOutcome->outputs)->toBe(['orderId' => 'ord-100']);
});
