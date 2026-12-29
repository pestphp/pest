<?php

declare(strict_types=1);

namespace Illuminate\Foundation\Testing {
    trait DatabaseMigrations {}

    trait DatabaseTransactions {}

    trait DatabaseTruncation {}

    trait RefreshDatabase {}

    trait LazilyRefreshDatabase
    {
        use RefreshDatabase;
    }

    trait WithFaker {}
}

namespace Tests\Fixtures\Tia\DatabaseTestCases {
    use Illuminate\Foundation\Testing\DatabaseMigrations;
    use Illuminate\Foundation\Testing\DatabaseTransactions;
    use Illuminate\Foundation\Testing\DatabaseTruncation;
    use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Foundation\Testing\WithFaker;

    trait RefreshesTenantDatabase
    {
        use LazilyRefreshDatabase;
    }

    abstract class DatabaseTestCase
    {
        public static string $__filename = '/project/tests/Feature/OrderTest.php';
    }

    class UsesDatabaseMigrations extends DatabaseTestCase
    {
        use DatabaseMigrations;
    }

    class UsesDatabaseTransactions extends DatabaseTestCase
    {
        use DatabaseTransactions;
    }

    class UsesDatabaseTruncation extends DatabaseTestCase
    {
        use DatabaseTruncation;
    }

    class UsesLazilyRefreshDatabase extends DatabaseTestCase
    {
        use LazilyRefreshDatabase;
    }

    class UsesProjectTrait extends DatabaseTestCase
    {
        use RefreshesTenantDatabase;
    }

    class UsesRefreshDatabase extends DatabaseTestCase
    {
        use RefreshDatabase;
    }

    class InheritsDatabaseTrait extends UsesLazilyRefreshDatabase {}

    class UsesNoDatabaseTrait extends DatabaseTestCase
    {
        use WithFaker;
    }
}
