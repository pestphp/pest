<?php

declare(strict_types=1);

namespace Pest\Support;

use Closure;
use Pest\Exceptions\GitTimedOut;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
final readonly class Git
{
    private const float TIMEOUT = 5.0;

    private const int BATCH_BYTES = 8_388_608;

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
        $process = $this->process($arguments);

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

    /**
     * @param  array<int, string>  $arguments
     */
    private function process(array $arguments): Process
    {
        $process = new Process(['git', ...$arguments], $this->directory, ['GIT_LITERAL_PATHSPECS' => '0', 'LC_ALL' => 'C', 'LANGUAGE' => '']);
        $process->setTimeout($this->timeout);

        return $process;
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

    /**
     * @param  list<string>  $paths
     * @param  Closure(int, string|null): void  $receive
     */
    public function showEach(string $sha, array $paths, Closure $receive): bool
    {
        $batched = [];

        foreach ($paths as $position => $path) {
            if ($this->fitsBatchLine($path)) {
                $batched[] = $position;
            } else {
                $receive($position, $this->show($sha, $path));
            }
        }

        if ($batched === []) {
            return true;
        }

        $objects = $this->batchCheck($sha, array_map(static fn (int $position): string => $paths[$position], $batched));

        if ($objects === null) {
            return false;
        }

        $blobs = [];

        foreach ($objects as $line => $object) {
            $position = $batched[$line];

            if ($object === null) {
                $receive($position, null);
            } elseif ($object['type'] !== 'blob') {
                $receive($position, $this->show($sha, $paths[$position]));
            } else {
                $blobs[$position] = $object;
            }
        }

        return array_all($this->groupBlobs($blobs), fn (array $group): bool => $this->readBlobs($group, $receive));
    }

    /**
     * @param  list<string>  $paths
     * @return list<array{oid: string, type: string, bytes: int}|null>|null
     */
    private function batchCheck(string $sha, array $paths): ?array
    {
        $result = $this->result(['cat-file', '--batch-check'], implode('', array_map(static fn (string $path): string => $sha.':'.$path."\n", $paths)));
        $headers = $result['exitCode'] === 0 ? explode("\n", $result['output']) : [];

        if (array_pop($headers) !== '' || count($headers) !== count($paths)) {
            return null;
        }

        $objects = [];

        foreach ($headers as $header) {
            $object = $this->parseCheckLine($header);

            if ($object === false) {
                return null;
            }

            $objects[] = $object;
        }

        return $objects;
    }

    /**
     * @return array{oid: string, type: string, bytes: int}|false|null
     */
    private function parseCheckLine(string $header): array|false|null
    {
        if (preg_match('/^([0-9a-f]+) ([a-z]+) (\d+)$/', $header, $matches) !== 1) {
            return str_ends_with($header, ' missing') || str_ends_with($header, ' ambiguous') ? null : false;
        }

        return ['oid' => $matches[1], 'type' => $matches[2], 'bytes' => (int) $matches[3] + strlen($header) + 2];
    }

    /**
     * @param  array<int, array{oid: string, type: string, bytes: int}>  $blobs
     * @return list<non-empty-array<int, string>>
     */
    private function groupBlobs(array $blobs): array
    {
        $groups = [];
        $group = [];
        $groupBytes = 0;

        foreach ($blobs as $position => $blob) {
            if ($group !== [] && $groupBytes + $blob['bytes'] > self::BATCH_BYTES) {
                $groups[] = $group;
                $group = [];
                $groupBytes = 0;
            }

            $group[$position] = $blob['oid'];
            $groupBytes += $blob['bytes'];
        }

        if ($group !== []) {
            $groups[] = $group;
        }

        return $groups;
    }

    private function fitsBatchLine(string $path): bool
    {
        return ! str_contains($path, "\n") && ! str_ends_with($path, "\r");
    }

    /**
     * @param  non-empty-array<int, string>  $blobs
     * @param  Closure(int, string|null): void  $receive
     */
    private function readBlobs(array $blobs, Closure $receive): bool
    {
        $arguments = ['cat-file', '--batch'];
        $process = $this->process($arguments);
        $process->setInput(implode("\n", $blobs)."\n");
        $process->start();

        try {
            return $this->streamBlobs($process, $blobs, $receive);
        } catch (ProcessTimedOutException) {
            throw new GitTimedOut($arguments, $this->timeout);
        }
    }

    /**
     * @param  non-empty-array<int, string>  $blobs
     * @param  Closure(int, string|null): void  $receive
     */
    private function streamBlobs(Process $process, array $blobs, Closure $receive): bool
    {
        $positions = array_keys($blobs);
        $buffer = '';
        $next = 0;

        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
            $buffer .= $chunk;

            while ($next < count($positions) && ($blob = $this->takeBlob($buffer)) !== null) {
                $position = $positions[$next++];

                if ($blob === false || $blob['oid'] !== $blobs[$position]) {
                    $process->stop(0);

                    return false;
                }

                $receive($position, $blob['content']);
            }
        }

        $process->wait();

        return $next === count($positions) && $buffer === '' && $process->getExitCode() === 0;
    }

    /**
     * @return array{oid: string, content: string}|false|null
     */
    private function takeBlob(string &$buffer): array|false|null
    {
        $headerEnd = strpos($buffer, "\n");

        if ($headerEnd === false) {
            return null;
        }

        if (preg_match('/^([0-9a-f]+) blob (\d+)$/', substr($buffer, 0, $headerEnd), $matches) !== 1) {
            return false;
        }

        $end = $headerEnd + 1 + (int) $matches[2];

        if (strlen($buffer) <= $end) {
            return null;
        }

        if ($buffer[$end] !== "\n") {
            return false;
        }

        $content = substr($buffer, $headerEnd + 1, (int) $matches[2]);
        $buffer = substr($buffer, $end + 1);

        return ['oid' => $matches[1], 'content' => $content];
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
