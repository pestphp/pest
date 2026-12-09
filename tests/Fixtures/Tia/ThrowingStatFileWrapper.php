<?php

declare(strict_types=1);

namespace Tests\Fixtures\Tia;

use RuntimeException;

/**
 * @internal
 */
final class ThrowingStatFileWrapper
{
    public const string BLOCKED = '/pest-read-capture-blocked-path';

    /**
     * @var resource|null
     */
    public mixed $context = null;

    /**
     * @var resource
     */
    private mixed $resource;

    public static function enable(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    public static function disable(): void
    {
        stream_wrapper_restore('file');
    }

    public function stream_open(string $path, string $mode, int $options): bool
    {
        self::disable();

        try {
            $resource = @fopen($path, $mode, ($options & STREAM_USE_PATH) !== 0);
        } finally {
            self::enable();
        }

        if ($resource === false) {
            return false;
        }

        $this->resource = $resource;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->resource, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return feof($this->resource);
    }

    public function stream_close(): void
    {
        fclose($this->resource);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return fstat($this->resource);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        if ($path === self::BLOCKED) {
            throw new RuntimeException('Blocked by the wrapper.');
        }

        self::disable();

        try {
            return ($flags & STREAM_URL_STAT_QUIET) !== 0 ? @stat($path) : stat($path);
        } finally {
            self::enable();
        }
    }
}
