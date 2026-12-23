<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToHavePublicMethodsBesides;

class StaticMethods
{
    public static function publicMethod(): string
    {
        return '';
    }

    protected static function protectedMethod(): string
    {
        return '';
    }

    private static function privateMethod(): string
    {
        return '';
    }
}
