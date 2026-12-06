<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\RunnerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Coordinates preflight validation, policy assembly, runner dispatch, and
 * output rendering for `arazzo run`.
 *
 * @internal
 */
final class RunExecutor
{
    public function __construct(
        private readonly RunPreflight $preflight = new RunPreflight(),
        private readonly RunOutputRenderer $renderer = new RunOutputRenderer(),
        private readonly RunHttpPolicyBuilder $policyBuilder = new RunHttpPolicyBuilder(),
    ) {}

    public function execute(
        InputInterface $input,
        OutputInterface $output,
        ?RunnerInterface $runner = null,
        ?DocumentInterface $document = null,
        ?ArazzoFactory $arazzo = null,
    ): int {
        /** @var string|null $stepId */
        $stepId = $input->getOption('step');
        $noDeps = (bool) $input->getOption('no-deps');

        if ($noDeps && $stepId === null) {
            $output->writeln('<error>The "--no-deps" option requires "--step" to be specified.</error>');

            return Command::FAILURE;
        }

        $app = $arazzo ?? arazzo();
        $documentFacade = $document ?? $app->document();
        /** @var string $file */
        $file = $input->getArgument('file');
        $arazzoDoc = $this->preflight->load($documentFacade, $file, $output);
        if ($arazzoDoc === null) {
            return Command::FAILURE;
        }

        /** @var string|null $workflowId */
        $workflowId = $input->getOption('workflow');
        $workflow = $this->preflight->resolveWorkflow($arazzoDoc, $stepId, $workflowId, $output);
        if ($workflow === null) {
            return Command::FAILURE;
        }

        $inputs = $this->preflight->resolveInputs($documentFacade, $arazzoDoc, $workflow, $input, $output);
        if ($inputs === null) {
            return Command::FAILURE;
        }

        try {
            $activeRunner = $runner ?? $this->policyBuilder->applyTo($input, $app)->runner();

            $result = $stepId !== null
                ? $activeRunner->runStep($arazzoDoc, $stepId, $inputs, (string) $workflow->workflowId, ExecutionPolicy::default()->withNoDeps($noDeps))
                : $activeRunner->run($arazzoDoc, (string) $workflow->workflowId, $inputs);
        } catch (SchemaValidationException $exception) {
            $this->renderer->renderViolation($output, $exception);

            return Command::FAILURE;
        } catch (ArazzoException|InvalidHttpPolicyException $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        $this->renderer->render($output, $result, (bool) $input->getOption('parallel'));

        return $result->isSucceeded() ? Command::SUCCESS : Command::FAILURE;
    }
}
