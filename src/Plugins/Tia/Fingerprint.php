<?php

declare(strict_types=1);

namespace Pest\Plugins\Tia;

use Pest\Exceptions\GitTimedOut;
use Pest\Plugins\Tia\Contracts\Lockfile;
use Pest\Support\Git;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;

/**
 * @internal
 */
final readonly class Fingerprint
{
    private const int SCHEMA_VERSION = 19;

    /**
     * @var array<int, class-string<Lockfile>>
     */
    private const array LOCKFILES = [
        Lockfiles\PackageLock::class,
    ];

    /**
     * @param  array<int, string>  $arguments
     * @return array{
     *     structural: array<string, int|string|null>,
     *     environmental: array<string, int|string|null>,
     * }
     */
    public static function compute(string $projectRoot, ?ConfigurationFile $configuration = null, array $arguments = []): array
    {
        $configuration ??= ConfigurationFile::projectDefault();

        $structural = [
            'schema' => self::SCHEMA_VERSION,
            'composer_lock' => self::composerLockHash($projectRoot),
            'phpunit_configuration' => $configuration->fingerprint($projectRoot),
            'vite_config' => self::viteConfigHash($projectRoot),
            'package_lock' => self::packageLockHash($projectRoot),
            'js_config' => self::jsConfigHash($projectRoot),
            ...self::commandLineOverrides($projectRoot, $configuration),
        ];

        $prefix = self::projectPrefix($projectRoot);

        if ($prefix !== '') {
            $structural['project_prefix'] = $prefix;
        }

        $externalRoots = ExternalSources::rootsFor($projectRoot, $arguments);

        if ($externalRoots !== []) {
            $structural['external_roots'] = hash('xxh128', serialize($externalRoots));
        }

        $includePaths = ExternalSources::includePaths($projectRoot, $arguments);

        if ($includePaths !== []) {
            $structural['include_path'] = hash('xxh128', serialize($includePaths));
        }

        return [
            'structural' => $structural,
            'environmental' => [
                'php_minor' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,

            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function commandLineOverrides(string $projectRoot, ConfigurationFile $configuration): array
    {
        return array_filter([
            'phpunit_bootstrap' => $configuration->bootstrapFingerprint($projectRoot),
            'phpunit_include_path' => $configuration->includePathFingerprint($projectRoot),
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function structuralMatches(array $a, array $b): bool
    {
        $aStructural = self::structuralOnly($a);
        $bStructural = self::structuralOnly($b);

        ksort($aStructural);
        ksort($bStructural);

        return $aStructural === $bStructural;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $current
     */
    public static function onlyNodeLockfileDrifted(array $stored, array $current): bool
    {
        $storedStructural = self::structuralOnly($stored);
        $currentStructural = self::structuralOnly($current);

        if (! array_key_exists('package_lock', $storedStructural) || ! array_key_exists('package_lock', $currentStructural)) {
            return false;
        }

        if ($storedStructural['package_lock'] === $currentStructural['package_lock']) {
            return false;
        }

        unset($storedStructural['package_lock'], $currentStructural['package_lock']);

        ksort($storedStructural);
        ksort($currentStructural);

        return $storedStructural === $currentStructural;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $current
     * @return list<string>
     */
    public static function structuralDrift(array $stored, array $current): array
    {
        return self::detectDrift(
            self::structuralOnly($stored),
            self::structuralOnly($current),
            'schema',
        );
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $current
     * @return list<string>
     */
    public static function environmentalDrift(array $stored, array $current): array
    {
        return self::detectDrift(
            self::environmentalOnly($stored),
            self::environmentalOnly($current),
        );
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return list<string>
     */
    private static function detectDrift(array $a, array $b, ?string $skipKey = null): array
    {
        $drifts = [];

        foreach ($a as $key => $value) {
            if ($key === $skipKey) {
                continue;
            }
            if (($b[$key] ?? null) !== $value) {
                $drifts[] = $key;
            }
        }

        foreach ($b as $key => $value) {
            if ($key === $skipKey) {
                continue;
            }
            if (! array_key_exists($key, $a) && $value !== null) {
                $drifts[] = $key;
            }
        }

        return array_values(array_unique($drifts));
    }

    /**
     * @param  array<string, mixed>  $fingerprint
     * @return array<string, mixed>
     */
    private static function structuralOnly(array $fingerprint): array
    {
        return self::bucket($fingerprint, 'structural');
    }

    /**
     * @param  array<string, mixed>  $fingerprint
     * @return array<string, mixed>
     */
    private static function environmentalOnly(array $fingerprint): array
    {
        return self::bucket($fingerprint, 'environmental');
    }

    /**
     * @param  array<string, mixed>  $fingerprint
     * @return array<string, mixed>
     */
    private static function bucket(array $fingerprint, string $key): array
    {
        $raw = $fingerprint[$key] ?? null;

        if (! is_array($raw)) {
            return [];
        }

        $normalised = [];

        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $normalised[$k] = $v;
            }
        }

        return $normalised;
    }

    private static function viteConfigHash(string $projectRoot): ?string
    {
        $parts = [];

        foreach (JsModuleGraph::VITE_CONFIG_NAMES as $name) {
            if (! self::isTrackedByGit($projectRoot, $name)) {
                continue;
            }

            $hash = self::contentHashOrNull($projectRoot.'/'.$name);

            if ($hash !== null) {
                $parts[] = $name.':'.$hash;
            }
        }

        return $parts === [] ? null : hash('xxh128', implode("\n", $parts));
    }

    private static function jsConfigHash(string $projectRoot): ?string
    {
        $parts = [];

        foreach (['tsconfig.json', 'tsconfig.app.json', 'jsconfig.json'] as $name) {
            if (! self::isTrackedByGit($projectRoot, $name)) {
                continue;
            }

            $hash = self::hashIfExists($projectRoot.'/'.$name);

            if ($hash !== null) {
                $parts[] = $name.':'.$hash;
            }
        }

        return $parts === [] ? null : hash('xxh128', implode("\n", $parts));
    }

    private static function composerLockHash(string $projectRoot): ?string
    {
        return self::trackedHash($projectRoot, 'composer.lock');
    }

    private static function packageLockHash(string $projectRoot): ?string
    {
        $parts = [];

        foreach (['package-lock.json', 'pnpm-lock.yaml', 'yarn.lock', 'bun.lock', 'bun.lockb'] as $name) {
            if (! self::isTrackedByGit($projectRoot, $name)) {
                continue;
            }

            $hash = self::lockfileHash($projectRoot.'/'.$name, $name);

            if ($hash !== null) {
                $parts[] = $name.':'.$hash;
            }
        }

        return $parts === [] ? null : hash('xxh128', implode("\n", $parts));
    }

    private static function lockfileHash(string $path, string $name): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        foreach (self::LOCKFILES as $class) {
            $handler = new $class;

            if (! $handler->applies($name)) {
                continue;
            }

            $fingerprint = $handler->fingerprint($contents);

            if ($fingerprint !== null) {
                return $fingerprint;
            }

            break;
        }

        return hash('xxh128', $contents);
    }

    private static function trackedHash(string $projectRoot, string $relativePath): ?string
    {
        if (! self::isTrackedByGit($projectRoot, $relativePath)) {
            return null;
        }

        return self::hashIfExists($projectRoot.'/'.$relativePath);
    }

    private static function isTrackedByGit(string $projectRoot, string $relativePath): bool
    {
        if (! is_file($projectRoot.'/'.$relativePath)) {
            return false;
        }

        static $cache = [];

        $key = $projectRoot."\0".$relativePath;

        if (isset($cache[$key])) {
            return $cache[$key];
        }

        if (! self::isGitRepository($projectRoot)) {
            return $cache[$key] = true;
        }

        try {
            $result = new Git($projectRoot)->checkIgnore([$relativePath]);
        } catch (ProcessException|GitTimedOut) {
            return $cache[$key] = true;
        }

        return $cache[$key] = $result['exitCode'] !== 0;
    }

    private static function projectPrefix(string $projectRoot): string
    {
        static $cache = [];

        return $cache[$projectRoot] ??= new Git($projectRoot)->pathPrefix();
    }

    private static function isGitRepository(string $projectRoot): bool
    {
        static $cache = [];

        return $cache[$projectRoot] ??= new Git($projectRoot)->isRepository();
    }

    private static function contentHashOrNull(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $hash = ContentHash::of($path);

        return $hash === false ? null : $hash;
    }

    private static function hashIfExists(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $hash = @hash_file('xxh128', $path);

        return $hash === false ? null : $hash;
    }
}
