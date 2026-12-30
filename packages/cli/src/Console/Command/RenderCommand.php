<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Command;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Console\DocumentLoader;
use Alama\Arazzo\Cli\Renderer\Renderer;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'render', description: 'Render an Arazzo document as Markdown docs or a Mermaid flowchart')]
final class RenderCommand extends Command
{
    public function __construct(
        private readonly ?ArazzoFactory $arazzo = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to an Arazzo YAML/JSON document')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: markdown or mermaid', 'markdown')
            ->addOption('workflow', 'w', InputOption::VALUE_REQUIRED, 'Restrict Mermaid output to one workflowId')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write to file instead of stdout');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $file */
        $file = $input->getArgument('file');

        $document = DocumentLoader::load($this->arazzo, $file, $output);
        if ($document === null) {
            return Command::FAILURE;
        }

        $format = $this->resolveFormat($input);
        $workflow = $this->resolveWorkflow($input);

        // Validate the workflow before rendering so an unknown workflow never
        // produces output or writes to --output.
        $workflowRejection = $this->rejectUnknownWorkflow($document, $workflow, $output);
        if ($workflowRejection !== null) {
            return $workflowRejection;
        }

        $content = $this->resolveContent($document, $format, $workflow);
        if ($content === null) {
            $output->writeln("<error>unknown format</error> '{$format}' (expected markdown|mermaid)");

            return Command::FAILURE;
        }

        $outputPath = $this->resolveOutputPath($input);
        if ($outputPath !== null) {
            return $this->writeOutput($outputPath, $content, $output);
        }

        $output->write($content);

        return Command::SUCCESS;
    }

    private function resolveFormat(InputInterface $input): string
    {
        $raw = $input->getOption('format');

        return strtolower(is_string($raw) ? $raw : 'markdown');
    }

    private function resolveWorkflow(InputInterface $input): ?string
    {
        $raw = $input->getOption('workflow');

        return is_string($raw) ? $raw : null;
    }

    private function resolveOutputPath(InputInterface $input): ?string
    {
        $raw = $input->getOption('output');

        return is_string($raw) ? $raw : null;
    }

    /**
     * Select rendered content by format; returns null for an unknown format.
     */
    private function resolveContent(ArazzoDocument $document, string $format, ?string $workflow): ?string
    {
        $renderer = new Renderer();

        return match ($format) {
            'markdown', 'md' => $renderer->toMarkdown($document),
            'mermaid', 'mmd' => $renderer->toMermaid($document, $workflow),
            default => null,
        };
    }

    /**
     * Fail fast when a supplied --workflow does not match any workflowId in the document.
     *
     * @return int|null Returns Command::FAILURE when the workflow is unknown, otherwise null.
     */
    private function rejectUnknownWorkflow(ArazzoDocument $document, ?string $workflow, OutputInterface $output): ?int
    {
        if ($workflow === null || $document->findWorkflow($workflow) !== null) {
            return null;
        }

        $ids = $document->workflows->allIds();
        $available = $ids === [] ? '(none)' : implode(', ', $ids);

        $output->writeln(
            '<error>Workflow "'.$workflow.'" not found. Available workflows: '.$available.'</error>',
        );

        return Command::FAILURE;
    }

    /**
     * Validate the --output path before writing so invalid or unwritable targets fail cleanly
     * without triggering PHP warnings or ValueErrors.
     */
    private function validateOutputPath(string $outputPath): ?string
    {
        if ($outputPath === '') {
            return 'Output path must not be empty.';
        }

        if (str_contains($outputPath, "\0")) {
            return 'Output path must not contain null bytes.';
        }

        if (is_dir($outputPath)) {
            return 'Output path is a directory: '.$outputPath;
        }

        $parent = dirname($outputPath);
        if (!is_dir($parent) || !is_writable($parent)) {
            return 'Output parent directory is not writable: '.$parent;
        }

        if (file_exists($outputPath) && !is_writable($outputPath)) {
            return 'Output path is not writable: '.$outputPath;
        }

        return null;
    }

    /**
     * Write rendered content to --output, surfacing write failures as a clean error instead of
     * an unhandled PHP warning or a silent success.
     *
     * @return int Command::SUCCESS or Command::FAILURE
     */
    private function writeOutput(string $outputPath, string $content, OutputInterface $output): int
    {
        $error = $this->validateOutputPath($outputPath);
        if ($error !== null) {
            $output->writeln('<error>'.$error.'</error>');

            return Command::FAILURE;
        }

        $written = @file_put_contents($outputPath, $content);
        if ($written === false || $written !== strlen($content)) {
            $output->writeln('<error>Failed to write output to: '.$outputPath.'</error>');

            return Command::FAILURE;
        }

        $output->writeln('<info>written</info> '.$outputPath);

        return Command::SUCCESS;
    }
}
