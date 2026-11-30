<?php

declare(strict_types=1);

namespace Pest\Plugins\Tia;

use PHPUnit\TextUI\Configuration\Registry;
use PHPUnit\TextUI\Configuration\Source;
use Throwable;

/**
 * @internal
 */
final class SourceScope
{
    /** @var array<string, bool> */
    private array $containsCache = [];

    private const array TOP_LEVEL_NOISE = [
        'vendor',
        'node_modules',
        '.git',
        '.idea',
        '.vscode',
        '.github',
        '.pest',
        '.phpunit.cache',
        '.cache',
    ];

    private const array NESTED_NOISE = [
        'storage/framework',
        'storage/logs',
        'bootstrap/cache',
    ];

    /**
     * @return list<string>
     */
    public static function noiseDirectories(): array
    {
        return [...self::TOP_LEVEL_NOISE, ...self::NESTED_NOISE];
    }

    /**
     * @param  list<string>  $includes  Absolute, normalised directory paths.
     * @param  list<array{path: string, prefix: string, suffix: string}>  $excludes  Absolute, normalised directory paths with the file name prefix and suffix they apply to.
     */
    public function __construct(
        private readonly array $includes,
        private readonly array $excludes,
    ) {}

    public static function fromProjectRoot(string $projectRoot): self
    {
        try {
            $source = Registry::get()->source();
        } catch (Throwable) {
            return self::build($projectRoot, [], []);
        }

        return self::fromSource($projectRoot, $source, []);
    }

    /**
     * @param  list<string>  $coverageFilter
     */
    public static function fromSource(string $projectRoot, Source $source, array $coverageFilter): self
    {
        $phpunitIncludes = array_map(self::normalise(...), $coverageFilter);
        $phpunitExcludes = [];

        foreach ($source->includeDirectories() as $dir) {
            $phpunitIncludes[] = self::normalise($dir->path());
        }

        foreach ($source->excludeDirectories() as $dir) {
            $phpunitExcludes[] = [
                'path' => self::normalise(@realpath($dir->path()) ?: $dir->path()),
                'prefix' => $dir->prefix(),
                'suffix' => $dir->suffix(),
            ];
        }

        return self::build($projectRoot, $phpunitIncludes, $phpunitExcludes);
    }

    /**
     * @param  list<string>  $phpunitIncludes
     * @param  list<array{path: string, prefix: string, suffix: string}>  $phpunitExcludes
     */
    private static function build(string $projectRoot, array $phpunitIncludes, array $phpunitExcludes): self
    {
        $rootIncludes = self::topLevelProjectDirs($projectRoot);

        $includes = array_values(array_unique([...$phpunitIncludes, ...$rootIncludes]));
        $excludes = [
            ...$phpunitExcludes,
            ...self::nestedNoiseDirs($projectRoot),
        ];

        if ($includes === []) {
            $includes = [self::normalise($projectRoot)];
        }

        return new self($includes, $excludes);
    }

    /**
     * @return list<string> Absolute, normalised paths to testsuite directories and files declared in phpunit.xml.
     */
    public static function testPaths(): array
    {
        try {
            $suites = Registry::get()->testSuite();
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($suites as $suite) {
            foreach ($suite->directories() as $directory) {
                $out[] = self::normalise($directory->path());
            }

            foreach ($suite->files() as $file) {
                $out[] = self::normalise($file->path());
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return list<string>
     */
    public function coverageExcludePaths(string $projectRoot): array
    {
        $out = [];

        foreach (self::noiseDirectories() as $relative) {
            $real = @realpath($projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative));

            if ($real === false || ! is_dir($real)) {
                continue;
            }

            $directory = self::normalise($real);

            if ($this->rejectsEveryFileIn($directory) && ! $this->hasCaseTwin($directory)) {
                $out[] = $directory.DIRECTORY_SEPARATOR;
            }
        }

        return $out;
    }

    public function contains(string $absoluteFile): bool
    {
        if (isset($this->containsCache[$absoluteFile])) {
            return $this->containsCache[$absoluteFile];
        }

        $real = @realpath($absoluteFile);
        $candidate = $real === false ? $absoluteFile : $real;
        $candidate = self::normalise($candidate);

        foreach ($this->excludes as $excluded) {
            if ($this->startsWithDir($candidate, $excluded['path'])
                && str_starts_with(basename($candidate), $excluded['prefix'])
                && str_ends_with(basename($candidate), $excluded['suffix'])) {
                return $this->containsCache[$absoluteFile] = false;
            }
        }

        foreach ($this->includes as $included) {
            if ($this->startsWithDir($candidate, $included)) {
                return $this->containsCache[$absoluteFile] = true;
            }
        }

        return $this->containsCache[$absoluteFile] = false;
    }

    /**
     * @return list<string>
     */
    private static function topLevelProjectDirs(string $projectRoot): array
    {
        $entries = @scandir($projectRoot);

        if ($entries === false) {
            return [];
        }

        $out = [];

        foreach ($entries as $entry) {
            if ($entry === '.') {
                continue;
            }
            if ($entry === '..') {
                continue;
            }
            if (in_array($entry, self::TOP_LEVEL_NOISE, true)) {
                continue;
            }

            if ($entry !== '' && $entry[0] === '.') {
                continue;
            }

            $abs = $projectRoot.DIRECTORY_SEPARATOR.$entry;

            if (! is_dir($abs)) {
                continue;
            }

            $out[] = self::normalise(@realpath($abs) ?: $abs);
        }

        return $out;
    }

    /**
     * @return list<array{path: string, prefix: string, suffix: string}>
     */
    private static function nestedNoiseDirs(string $projectRoot): array
    {
        $out = [];

        foreach (self::NESTED_NOISE as $relative) {
            $abs = $projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $out[] = ['path' => self::normalise(@realpath($abs) ?: $abs), 'prefix' => '', 'suffix' => ''];
        }

        return $out;
    }

    private function rejectsEveryFileIn(string $directory): bool
    {
        foreach ($this->includes as $included) {
            if ($this->overlapsIgnoringCase($directory, $included) && ! $this->overlaps($directory, $included)) {
                return false;
            }
        }

        foreach ($this->excludes as $excluded) {
            if ($excluded['prefix'] === '' && $excluded['suffix'] === '' && $this->startsWithDir($directory, $excluded['path'])) {
                return true;
            }
        }

        return array_all($this->includes, fn (string $included): bool => ! $this->overlapsIgnoringCase($directory, $included));
    }

    private function hasCaseTwin(string $directory): bool
    {
        $segments = explode(DIRECTORY_SEPARATOR, $directory);
        $parent = array_shift($segments).DIRECTORY_SEPARATOR;

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            $entries = @scandir($parent);

            if ($entries === false) {
                return true;
            }

            foreach ($entries as $entry) {
                if ($entry !== $segment && strtolower($entry) === strtolower($segment)) {
                    return true;
                }
            }

            $parent = rtrim($parent, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$segment;
        }

        return false;
    }

    private function overlaps(string $first, string $second): bool
    {
        return $this->startsWithDir($first, $second) || $this->startsWithDir($second, $first);
    }

    private function overlapsIgnoringCase(string $first, string $second): bool
    {
        return $this->overlaps(strtolower($first), strtolower($second));
    }

    private static function normalise(string $path): string
    {
        return rtrim($path, '/\\');
    }

    private function startsWithDir(string $candidate, string $dir): bool
    {
        if ($candidate === $dir) {
            return true;
        }

        return str_starts_with($candidate, $dir.DIRECTORY_SEPARATOR);
    }
}
