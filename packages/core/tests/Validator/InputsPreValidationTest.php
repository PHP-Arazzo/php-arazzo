<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\SimpleEventDispatcher;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Runner\Events\RunStartedEvent;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Preflight\Preflight;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Sync\StepExecutor;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;
use Alama\Arazzo\Sources\Resolver\DefaultSourceResolver;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

const INPUTS_SCHEMA_DOC = __DIR__.'/../fixtures/inputs-schema/workflow.arazzo.yaml';

it('accepts inputs matching the declared schema', function (): void {
    $document = Document::create()->load(INPUTS_SCHEMA_DOC);
    $validator = preflightForInputsDoc();

    $result = $validator->validateInputs($document, 'bookRide', ['rideId' => 42, 'rider' => 'sam']);

    expect($result->isValid())->toBeTrue(json_encode($result->errors));
});

it('rejects missing required and wrong-typed inputs before execution', function (): void {
    $document = Document::create()->load(INPUTS_SCHEMA_DOC);
    $validator = preflightForInputsDoc();

    // rideId as string violates the integer type; rider is not required.
    $result = $validator->validateInputs($document, 'bookRide', ['rideId' => 'not-an-int']);

    expect($result->isValid())->toBeFalse()
        ->and($result->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($result->errors[0]->path)->toStartWith('/workflows/bookRide/inputs');
});

it('treats documents without an inputs schema as unconstrained', function (): void {
    $document = Document::create()->load(__DIR__.'/../fixtures/loader/minimal.yaml');
    $validator = preflightForInputsDoc();

    $result = $validator->validateInputs($document, 'wf', ['anything' => ['goes' => true]]);

    expect($result->isValid())->toBeTrue();
});

it('blocks executor runs on invalid inputs before any event fires', function (): void {
    $events = new SimpleEventDispatcher();
    $fired = [];
    $events->subscribe(RunStartedEvent::class, function (object $e) use (&$fired): void {
        $fired[] = $e::class;
    });

    $document = Document::create()->load(INPUTS_SCHEMA_DOC);

    $engine = Expression::create();
    $documents = Document::create();
    $sources = new Sources(new DefaultSourceResolver([]));
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };
    $registry = OperationExecutorRegistry::create();
    $registry->register(HttpProtocol::create($client, new HttpFactory(), $sources)->executor());

    $executor = new WorkflowExecutor(
        new StepExecutor($engine, $registry),
        workflowEngine: new WorkflowEngine($engine),
        events: $events,
        preflight: new Preflight($registry),
        document: $documents,
    );

    try {
        $executor->execute(
            $document->firstWorkflow(),
            $document,
            ['rideId' => 'wrong-type'],
        );

        $this->fail('expected PreflightFailureException');
    } catch (PreflightFailureException $e) {
        expect($e->result->errors[0]->code)->toBe('preflight.inputs_schema')
            ->and($fired)->toBe([]); // nothing executed, not even RunStartedEvent
    }
});

function preflightForInputsDoc(): DocumentInterface
{
    return Document::create();
}
