<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Cli\CliExecutionStore;
use Alama\Arazzo\Cli\Console\Cli\CliRunner;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runtime\State\FileStateStore;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;

class CliFakeExecutor implements OperationExecutorPluginInterface
{
    public function __construct(private readonly int $statusCode = 200) {}

    public function name(): string
    {
        return 'cli-fake';
    }

    public function priority(): int
    {
        return 0;
    }

    public function protocol(): ?OperationProtocol
    {
        return null;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return true;
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        return StepExecutionOutcome::resolved($this->statusCode, ['from' => $step->stepId], [], inputs: []);
    }
}

function cliDocument(): ArazzoDocument
{
    $workflow = new Workflow('cli_wf', null, null, null, [], [
        new Step('one', null, new StepTarget(), new StepFlow(), new StepIo()),
        new Step('two', null, new StepTarget(), new StepFlow(dependsOn: ['one']), new StepIo()),
    ], [], [], [], []);

    return new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('CLI', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [$workflow],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
}

/**
 * @return array{0: CliRunner, 1: InMemoryDefinitionStore, 2: string}
 */
function cliRunner(FileStateStore $stateStore): array
{
    $definitions = new InMemoryDefinitionStore();
    $definitionId = $definitions->save(cliDocument());

    $runner = new CliRunner(
        expression: new TestExpression(),
        store: new CliExecutionStore($stateStore),
        definitions: $definitions,
        protocolExecutors: [new CliFakeExecutor()],
    );

    return [$runner, $definitions, $definitionId];
}

it('runs a linear workflow to completion in-process and persists final state to files', function (): void {
    $store = new FileStateStore(tempStateDir());
    [$runner] = cliRunner($store);

    $result = $runner->run(cliDocument(), 'cli_wf', ['k' => 'v'], 'cli_exec_1');

    expect($result->executionId)->toBe('cli_exec_1')
        ->and($result->status)->toBe('succeeded')
        ->and($result->succeeded())->toBeTrue()
        ->and($result->failed())->toBeFalse();

    $persisted = $store->load('cli_exec_1');
    expect($persisted)->not->toBeNull()
        ->and($persisted['workflowId'])->toBe('cli_wf');
});

it('resumes a run from persisted file state without re-running completed steps', function (): void {
    $store = new FileStateStore(tempStateDir());
    [$runner, $definitions, $definitionId] = cliRunner($store);

    $store->save('cli_resume_1', [
        'definitionId' => $definitionId,
        'workflowId' => 'cli_wf',
        'steps' => ['one' => ['statusCode' => 200, 'status' => 'succeeded']],
        'inputs' => [],
        'components' => [],
    ]);

    $result = $runner->resume(cliDocument(), 'cli_resume_1');

    expect($result->status)->toBe('succeeded');
});

beforeEach(function (): void {
    OperationExecutorRegistry::reset();
});

afterEach(function (): void {
    OperationExecutorRegistry::reset();
});
