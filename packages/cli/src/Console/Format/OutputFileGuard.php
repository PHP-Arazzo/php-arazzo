<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Verifies report destination paths before validation or workflow execution so
 * duplicate targets, non-regular files, and overwrites of input/config files
 * fail fast with exit code 2 (`Command::INVALID`).
 *
 * @internal
 */
final readonly class OutputFileGuard
{
    /**
     * @param  list<FormatSpec>  $specs
     */
    public function assertSafe(array $specs, InputInterface $input): void
    {
        if ($specs === []) {
            return;
        }

        $protected = $this->protectedPaths($input);
        $seen = [];

        foreach ($specs as $spec) {
            $file = $spec->file;
            if ($file === null) {
                continue;
            }

            $this->assertTargetWritable($file);
            $identity = $this->pathIdentity($file);
            $this->assertNotDuplicate($file, $identity, $seen);
            $seen[] = $identity;
            $this->assertNotProtected($file, $identity, $protected);
        }
    }

    private function assertTargetWritable(string $path): void
    {
        if (str_contains($path, "\0")) {
            throw CliOutputException::unwritableOutputFile($path, 'path contains null bytes.');
        }

        if (is_dir($path)) {
            throw CliOutputException::unwritableOutputFile($path, 'target path is a directory.');
        }

        if (file_exists($path) && !is_file($path)) {
            throw CliOutputException::unwritableOutputFile($path, 'target path is not a regular file.');
        }

        $parent = dirname($path);
        if (!is_dir($parent) || !is_writable($parent)) {
            throw CliOutputException::unwritableOutputFile($path, 'parent directory does not exist or is not writable.');
        }

        if (file_exists($path) && !is_writable($path)) {
            throw CliOutputException::unwritableOutputFile($path, 'file is not writable.');
        }
    }

    /**
     * @param  array{canonical: string, inode: ?string}  $identity
     * @param  list<array{canonical: string, inode: ?string}>  $seen
     */
    private function assertNotDuplicate(string $rawPath, array $identity, array $seen): void
    {
        foreach ($seen as $existing) {
            if ($this->sameIdentity($identity, $existing)) {
                throw CliOutputException::duplicateOutputFile($rawPath);
            }
        }
    }

    /**
     * @param  array{canonical: string, inode: ?string}  $identity
     * @param  list<array{label: string, identity: array{canonical: string, inode: ?string}}>  $protected
     */
    private function assertNotProtected(string $rawPath, array $identity, array $protected): void
    {
        foreach ($protected as $entry) {
            if ($this->sameIdentity($identity, $entry['identity'])) {
                throw CliOutputException::wouldOverwriteInput($rawPath, $entry['label']);
            }
        }
    }

    /**
     * @return list<array{label: string, identity: array{canonical: string, inode: ?string}}>
     */
    private function protectedPaths(InputInterface $input): array
    {
        $paths = [];
        $this->addArgumentPath($paths, $input, 'file', 'input document');
        $this->addAtInputPath($paths, $input);
        $this->addConfigPath($paths, $input);

        $cwd = getcwd() ?: '.';
        foreach (CliConfigLoader::discoveryFilenames() as $filename) {
            $paths[] = [
                'label' => 'configuration file',
                'identity' => $this->pathIdentity(rtrim($cwd, '/\\').DIRECTORY_SEPARATOR.$filename),
            ];
        }

        return $paths;
    }

    /**
     * @param  list<array{label: string, identity: array{canonical: string, inode: ?string}}>  $paths
     */
    private function addArgumentPath(array &$paths, InputInterface $input, string $argument, string $label): void
    {
        $val = $input->hasArgument($argument) ? $input->getArgument($argument) : null;
        if (is_string($val) && $val !== '' && !preg_match('#^https?://#i', $val)) {
            $paths[] = ['label' => $label, 'identity' => $this->pathIdentity($val)];
        }
    }

    /**
     * @param  list<array{label: string, identity: array{canonical: string, inode: ?string}}>  $paths
     */
    private function addAtInputPath(array &$paths, InputInterface $input): void
    {
        $raw = $input->hasOption('input') ? $input->getOption('input') : null;
        if (is_string($raw) && str_starts_with($raw, '@')) {
            $paths[] = ['label' => 'inputs file', 'identity' => $this->pathIdentity(substr($raw, 1))];
        }
    }

    /**
     * @param  list<array{label: string, identity: array{canonical: string, inode: ?string}}>  $paths
     */
    private function addConfigPath(array &$paths, InputInterface $input): void
    {
        $config = $input->hasOption('config') ? $input->getOption('config') : null;
        if (is_string($config) && $config !== '') {
            $paths[] = ['label' => 'configuration file', 'identity' => $this->pathIdentity($config)];
        }
    }

    /**
     * @return array{canonical: string, inode: ?string}
     */
    private function pathIdentity(string $path): array
    {
        $real = realpath($path);
        if ($real !== false) {
            $stat = @stat($real);
            $inode = is_array($stat) ? sprintf('%s:%s', (string) $stat['dev'], (string) $stat['ino']) : null;

            return ['canonical' => $real, 'inode' => $inode];
        }

        $parent = realpath(dirname($path));
        $canonical = $parent !== false
            ? rtrim($parent, '/\\').DIRECTORY_SEPARATOR.basename($path)
            : $path;

        return ['canonical' => $canonical, 'inode' => null];
    }

    /**
     * @param  array{canonical: string, inode: ?string}  $a
     * @param  array{canonical: string, inode: ?string}  $b
     */
    private function sameIdentity(array $a, array $b): bool
    {
        if ($a['canonical'] === $b['canonical']) {
            return true;
        }

        return $a['inode'] !== null && $a['inode'] === $b['inode'];
    }
}
