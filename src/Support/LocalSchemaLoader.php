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
            $this->unresolved[] = $systemId;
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

    private function localPath(string $systemId): ?string
    {
        $path = str_starts_with($systemId, 'file://') ? substr($systemId, strlen('file://')) : $systemId;

        if (is_file($path)) {
            return $path;
        }

        $sibling = $this->directory.DIRECTORY_SEPARATOR.basename((string) parse_url($systemId, PHP_URL_PATH));

        return is_file($sibling) ? $sibling : null;
    }
}
