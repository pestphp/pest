<?php

declare(strict_types=1);

namespace Illuminate\Foundation\Testing {
    trait RefreshDatabase {}

    trait LazilyRefreshDatabase
    {
        use RefreshDatabase;
    }

    trait DatabaseMigrations {}

    trait DatabaseTransactions {}
}

namespace Tests\Fixtures\Tia\DatabaseTestCases {
    use Illuminate\Foundation\Testing\DatabaseMigrations;
    use Illuminate\Foundation\Testing\DatabaseTransactions;
    use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
    use Illuminate\Foundation\Testing\RefreshDatabase;

    final class RefreshesDatabase
    {
        use RefreshDatabase;

        public static string $__filename = '/project/tests/Feature/RefreshesDatabaseTest.php';
    }

    final class RefreshesDatabaseWithoutQueries
    {
        use RefreshDatabase;

        public static string $__filename = '/project/tests/Feature/RefreshesDatabaseWithoutQueriesTest.php';
    }

    final class LazilyRefreshesDatabase
    {
        use LazilyRefreshDatabase;

        public static string $__filename = '/project/tests/Feature/LazilyRefreshesDatabaseTest.php';
    }

    final class MigratesDatabase
    {
        use DatabaseMigrations;

        public static string $__filename = '/project/tests/Feature/MigratesDatabaseTest.php';
    }

    final class WrapsDatabaseInTransactions
    {
        use DatabaseTransactions;

        public static string $__filename = '/project/tests/Feature/WrapsDatabaseInTransactionsTest.php';
    }

    final class UsesNoDatabase
    {
        public static string $__filename = '/project/tests/Unit/UsesNoDatabaseTest.php';
    }
}
