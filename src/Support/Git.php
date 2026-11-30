<?php

declare(strict_types=1);

namespace Pest\Support;

use Pest\Exceptions\GitTimedOut;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
final readonly class Git
{
    private const float TIMEOUT = 5.0;

    public function __construct(
        private ?string $directory = null,
        private float $timeout = self::TIMEOUT,
    ) {}

    public function withTimeout(float $timeout): self
    {
        return new self($this->directory, $timeout);
    }

    /**
     * @param  array<int, string>  $arguments
     */
    public function raw(array $arguments): ?string
    {
        $result = $this->result($arguments);

        return $result['exitCode'] === 0 ? $result['output'] : null;
    }

    /**
     * @param  array<int, string>  $arguments
     */
    public function output(array $arguments): ?string
    {
        $output = $this->raw($arguments);

        if ($output === null) {
            return null;
        }

        $output = trim($output);

        return $output === '' ? null : $output;
    }

    /**
     * @param  array<int, string>  $arguments
     */
    private function outputLine(array $arguments): ?string
    {
        $output = $this->raw($arguments);

        if ($output === null) {
            return null;
        }

        $line = str_ends_with($output, "\n") ? substr($output, 0, -1) : $output;

        return $line === '' ? null : $line;
    }

    /**
     * @param  array<int, string>  $arguments
     */
    public function succeeds(array $arguments): bool
    {
        return $this->result($arguments)['exitCode'] === 0;
    }

    /**
     * @param  array<int, string>  $paths
     * @return array{exitCode: int, ignored: array<int, string>, errorOutput: string}
     */
    public function checkIgnore(array $paths): array
    {
        $result = $this->result(
            ['check-ignore', '-z', '--stdin'],
            implode("\x00", array_map(static fn (string $path): string => './'.$path, $paths)),
        );

        $ignored = [];

        foreach (explode("\x00", rtrim($result['output'], "\x00")) as $path) {
            if ($path !== '') {
                $ignored[] = str_starts_with($path, './') ? substr($path, 2) : $path;
            }
        }

        return ['exitCode' => $result['exitCode'], 'ignored' => $ignored, 'errorOutput' => $result['errorOutput']];
    }

    /**
     * @param  array<int, string>  $arguments
     * @return array{exitCode: int, output: string, errorOutput: string}
     */
    public function result(array $arguments, ?string $input = null): array
    {
        $process = new Process(['git', ...$arguments], $this->directory, ['GIT_LITERAL_PATHSPECS' => '0', 'LC_ALL' => 'C', 'LANGUAGE' => '']);
        $process->setTimeout($this->timeout);

        if ($input !== null) {
            $process->setInput($input);
        }

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new GitTimedOut($arguments, $this->timeout);
        }

        return [
            'exitCode' => $process->getExitCode() ?? 1,
            'output' => $process->getOutput(),
            'errorOutput' => $process->getErrorOutput(),
        ];
    }

    public function isRepository(): bool
    {
        return $this->succeeds(['rev-parse', '--git-dir']);
    }

    public function hasCommits(): bool
    {
        return $this->succeeds(['rev-parse', '--verify', '--quiet', 'HEAD']);
    }

    public function hasRemote(): bool
    {
        return $this->output(['remote']) !== null;
    }

    public function hasRef(string $ref): bool
    {
        return $this->output(['rev-parse', '--verify', '--quiet', $ref]) !== null;
    }

    public function show(string $sha, string $path): ?string
    {
        return $this->raw(['show', $sha.':'.$path]);
    }

    public function repositoryRoot(): ?string
    {
        $root = $this->outputLine(['rev-parse', '--show-toplevel']);

        return $root === null ? null : rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/');
    }

    public function pathPrefix(): string
    {
        $prefix = $this->outputLine(['rev-parse', '--show-prefix']);

        if ($prefix === null) {
            return '';
        }

        $prefix = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $prefix), '/');

        return $prefix === '' ? '' : $prefix.'/';
    }

    public function originUrl(): ?string
    {
        return $this->output(['config', '--get', 'remote.origin.url']);
    }
}
