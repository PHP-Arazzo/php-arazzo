<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Execution;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\Execution\DefaultOpenApiExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\HttpStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\ResponseSchemaValidator;
use Alama\Arazzo\Protocol\Http\Execution\StepOutputExtractor;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationResolver;
use Alama\Arazzo\Runner\Sync\StepExecutor;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;
use Alama\Arazzo\Sources\Resolver\Interfaces\SourceResolver;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

it('executes a workflow end-to-end', function () {
    // 1. Mock PSR-7/18
    $requestFactory = new class() implements RequestFactoryInterface
    {
        public function createRequest(string $method, $uri): RequestInterface
        {
            return new class($method, (string) $uri) implements RequestInterface
            {
                private array $headers = [];

                public function __construct(public string $method, public string $uri) {}

                public function getProtocolVersion(): string
                {
                    return '1.1';
                }

                public function withProtocolVersion($version): RequestInterface
                {
                    return $this;
                }

                public function getHeaders(): array
                {
                    return $this->headers;
                }

                public function hasHeader($name): bool
                {
                    return isset($this->headers[$name]);
                }

                public function getHeader($name): array
                {
                    return $this->headers[$name] ?? [];
                }

                public function getHeaderLine($name): string
                {
                    return implode(', ', $this->getHeader($name));
                }

                public function withHeader($name, $value): RequestInterface
                {
                    $c = clone $this;
                    $c->headers[$name] = (array) $value;

                    return $c;
                }

                public function withAddedHeader($name, $value): RequestInterface
                {
                    return $this;
                }

                public function withoutHeader($name): RequestInterface
                {
                    return $this;
                }

                public function getBody(): StreamInterface
                {
                    return new class() implements StreamInterface
                    {
                        public function __toString(): string
                        {
                            return '';
                        }

                        public function close(): void {}

                        public function detach() {}

                        public function getSize(): ?int
                        {
                            return null;
                        }

                        public function tell(): int
                        {
                            return 0;
                        }

                        public function eof(): bool
                        {
                            return true;
                        }

                        public function isSeekable(): bool
                        {
                            return false;
                        }

                        public function seek($offset, $whence = \SEEK_SET): void {}

                        public function rewind(): void {}

                        public function isWritable(): bool
                        {
                            return false;
                        }

                        public function write($string): int
                        {
                            return 0;
                        }

                        public function isReadable(): bool
                        {
                            return true;
                        }

                        public function read($length): string
                        {
                            return '';
                        }

                        public function getContents(): string
                        {
                            return '';
                        }

                        public function getMetadata($key = null)
                        {
                            return null;
                        }
                    };
                }

                public function withBody(StreamInterface $body): RequestInterface
                {
                    return $this;
                }

                public function getRequestTarget(): string
                {
                    return '';
                }

                public function withRequestTarget($requestTarget): RequestInterface
                {
                    return $this;
                }

                public function getMethod(): string
                {
                    return $this->method;
                }

                public function withMethod($method): RequestInterface
                {
                    return $this;
                }

                public function getUri(): UriInterface
                {
                    return new class($this->uri) implements UriInterface
                    {
                        public function __construct(private string $uri) {}

                        public function getScheme(): string
                        {
                            return '';
                        }

                        public function getAuthority(): string
                        {
                            return '';
                        }

                        public function getUserInfo(): string
                        {
                            return '';
                        }

                        public function getHost(): string
                        {
                            return '';
                        }

                        public function getPort(): ?int
                        {
                            return null;
                        }

                        public function getPath(): string
                        {
                            return '';
                        }

                        public function getQuery(): string
                        {
                            $parts = explode('?', $this->uri, 2);

                            return isset($parts[1]) ? $parts[1] : '';
                        }

                        public function getFragment(): string
                        {
                            return '';
                        }

                        public function withScheme($scheme): UriInterface
                        {
                            return $this;
                        }

                        public function withUserInfo($user, $password = null): UriInterface
                        {
                            return $this;
                        }

                        public function withHost($host): UriInterface
                        {
                            return $this;
                        }

                        public function withPort($port): UriInterface
                        {
                            return $this;
                        }

                        public function withPath($path): UriInterface
                        {
                            return $this;
                        }

                        public function withQuery($query): UriInterface
                        {
                            return $this;
                        }

                        public function withFragment($fragment): UriInterface
                        {
                            return $this;
                        }

                        public function __toString(): string
                        {
                            return $this->uri;
                        }
                    };
                }

                public function withUri(UriInterface $uri, $preserveHost = false): RequestInterface
                {
                    return $this;
                }
            };
        }
    };

    $responseMock = new class() implements ResponseInterface
    {
        public function getStatusCode(): int
        {
            return 201;
        }

        public function withStatus($code, $reasonPhrase = ''): ResponseInterface
        {
            return $this;
        }

        public function getReasonPhrase(): string
        {
            return 'Created';
        }

        public function getProtocolVersion(): string
        {
            return '1.1';
        }

        public function withProtocolVersion($version): ResponseInterface
        {
            return $this;
        }

        public function getHeaders(): array
        {
            return [];
        }

        public function hasHeader($name): bool
        {
            return false;
        }

        public function getHeader($name): array
        {
            return [];
        }

        public function getHeaderLine($name): string
        {
            return '';
        }

        public function withHeader($name, $value): ResponseInterface
        {
            return $this;
        }

        public function withAddedHeader($name, $value): ResponseInterface
        {
            return $this;
        }

        public function withoutHeader($name): ResponseInterface
        {
            return $this;
        }

        public function getBody(): StreamInterface
        {
            return new class() implements StreamInterface
            {
                public function __toString(): string
                {
                    return '{"data": {"id": 99}}';
                }

                public function close(): void {}

                public function detach() {}

                public function getSize(): ?int
                {
                    return null;
                }

                public function tell(): int
                {
                    return 0;
                }

                public function eof(): bool
                {
                    return true;
                }

                public function isSeekable(): bool
                {
                    return false;
                }

                public function seek($offset, $whence = \SEEK_SET): void {}

                public function rewind(): void {}

                public function isWritable(): bool
                {
                    return false;
                }

                public function write($string): int
                {
                    return 0;
                }

                public function isReadable(): bool
                {
                    return true;
                }

                public function read($length): string
                {
                    return '';
                }

                public function getContents(): string
                {
                    return '{"data": {"id": 99}}';
                }

                public function getMetadata($key = null)
                {
                    return null;
                }
            };
        }

        public function withBody(StreamInterface $body): ResponseInterface
        {
            return $this;
        }
    };

    $httpClient = new class($responseMock) implements ClientInterface
    {
        public array $requests = [];

        public function __construct(private ResponseInterface $response) {}

        public function sendRequest(RequestInterface $request, ?float $timeoutSeconds = null): ResponseInterface
        {
            $this->requests[] = $request;

            return $this->response;
        }
    };

    // 2. Setup Document and Workflow
    $step = StepFactory::http(
        stepId: 'create-ride',
        description: 'Creates a ride',
        flow: new StepFlow(timeout: 5000),
        io: new StepIo(
            parameters: [
                new Parameter('customerId', ParameterIn::Query, new SpecExpression('{$inputs.customerId}')),
            ],
            successCriteria: [
                new SuccessCriterion(null, '$statusCode == 201', null),
            ],
            outputs: [
                'rideId' => new SpecExpression('{$steps.create-ride.response.body#/data/id}'),
            ],
        ),
        operationId: 'createRide',
    );

    $workflow = new Workflow(
        workflowId: 'test-flow',
        summary: 'Test',
        description: 'Test',
        inputs: null,
        dependsOn: [],
        steps: [$step],
        successActions: [],
        failureActions: [],
        outputs: ['finalRideId' => new SpecExpression('{$steps.create-ride.outputs.rideId}')],
        parameters: [],
    );

    // Create a dummy openapi file
    $openapiJson = '{"openapi":"3.0.0","servers":[{"url":"https://api.test"}],"paths":{"/rides":{"post":{"operationId":"createRide","responses":{"201":{"description":"Created"}}}}}}';
    $tmpFile = tempnam(sys_get_temp_dir(), 'openapi_').'.json';
    file_put_contents($tmpFile, $openapiJson);

    $doc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [
            new SourceDescription('test-api', $tmpFile, SourceType::Openapi),
        ],
        workflows: [$workflow],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $sourceResolver = new class() implements SourceResolver
    {
        public function resolve(SourceDescription $description, string $basePath): SourceDocument
        {
            $json = json_decode(file_get_contents($description->url), true);

            return new SourceDocument($description->name, $description->type, $description->url, $json);
        }
    };
    $engine = Expression::make();
    $operations = OpenApiOperationResolver::make(new Sources($sourceResolver));
    $outputExtractor = new StepOutputExtractor($operations, $engine);
    $schemaValidator = new ResponseSchemaValidator($operations);

    $hostResolver = new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };
    $httpPolicy = HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
    );
    $openApiExecutor = (new DefaultOpenApiExecutor($httpClient, $requestFactory, policy: $httpPolicy))->withHostResolver($hostResolver);
    $httpPlugin = new HttpStepExecutor($openApiExecutor, $operations, $engine, $outputExtractor, $schemaValidator);
    $stepExecutor = new StepExecutor($engine, localExecutors: [$httpPlugin]);

    $workflowExecutor = new WorkflowExecutor($stepExecutor, new WorkflowEngine(new TestExpression()));

    $result = $workflowExecutor->execute($workflow, $doc, ['customerId' => 12345]);

    expect($result->status)->toBe(ExecutionStatus::Succeeded);
    expect($result->stepResults['create-ride']->success)->toBeTrue();
    expect($result->stepResults['create-ride']->outputs['rideId'])->toBe(99);
    expect($httpClient->requests)->toHaveCount(1);

    /** @var RequestInterface $req */
    $req = $httpClient->requests[0];
    expect($req->getMethod())->toBe('POST');
    expect($req->uri)->toBe('https://api.test/rides?customerId=12345');
});
