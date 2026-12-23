<?php

declare(strict_types=1);

namespace Pest\Support;

/**
 * @internal
 */
final class LocalSchemaLoader
{
    /**
     * @var list<string>
     */
    private array $unresolved = [];

    public function __construct(private readonly string $directory) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function __invoke(?string $publicId, string $systemId, array $context): ?string
    {
        $path = $this->localPath($systemId);

        if ($path === null) {
            $this->unresolved[] = self::isRemote($systemId) ? $systemId : $this->filePath($systemId);
        }

        return $path;
    }

    /**
     * @return list<string>
     */
    public function unresolved(): array
    {
        return $this->unresolved;
    }

    public static function isRemote(string $systemId): bool
    {
        return preg_match('~^[a-z][a-z\d+.-]+://~i', $systemId) === 1 && stripos($systemId, 'file://') !== 0;
    }

    private function localPath(string $systemId): ?string
    {
        if (self::isRemote($systemId)) {
            $copy = $this->directory.DIRECTORY_SEPARATOR.basename((string) parse_url($systemId, PHP_URL_PATH));

            return is_file($copy) ? $copy : null;
        }

        $path = $this->filePath($systemId);

        return is_file($path) ? $path : null;
    }

    private function filePath(string $systemId): string
    {
        $path = stripos($systemId, 'file:') === 0
            ? rawurldecode((string) preg_replace('~^file:(//)?~i', '', $systemId))
            : $systemId;

        if (preg_match('~^/[a-z]:~i', $path) === 1) {
            $path = substr($path, 1);
        }

        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }
}
