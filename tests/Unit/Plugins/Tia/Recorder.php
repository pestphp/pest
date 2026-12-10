<?php

declare(strict_types=1);

use Pest\Plugins\Tia\Recorder;
use Tests\Fixtures\Tia\DatabaseTestCases\LazilyRefreshesDatabase;
use Tests\Fixtures\Tia\DatabaseTestCases\MigratesDatabase;
use Tests\Fixtures\Tia\DatabaseTestCases\RefreshesDatabase;
use Tests\Fixtures\Tia\DatabaseTestCases\RefreshesDatabaseWithoutQueries;
use Tests\Fixtures\Tia\DatabaseTestCases\UsesNoDatabase;
use Tests\Fixtures\Tia\DatabaseTestCases\WrapsDatabaseInTransactions;

require_once dirname(__DIR__, 3).'/Fixtures/Tia/DatabaseTestCases.php';
use Symfony\Component\Process\Process;

describe('activateLinkTracking()', function (): void {
    it('tracks tables without a coverage driver', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest('Some\Missing\TestClass', 'it does things', '/project/tests/Feature/OrderTest.php');
        $recorder->linkTable('orders');
        $recorder->linkTable('users');
        $recorder->endTest();

        expect($recorder->perTestTables())
            ->toBe(['/project/tests/Feature/OrderTest.php' => ['orders', 'users']]);
    });

    it('tracks inertia components without a coverage driver', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest('Some\Missing\TestClass', 'it renders', '/project/tests/Feature/DashboardTest.php');
        $recorder->linkInertiaComponent('Dashboard/Index');
        $recorder->endTest();

        expect($recorder->perTestInertiaComponents())
            ->toBe(['/project/tests/Feature/DashboardTest.php' => ['Dashboard/Index']]);
    });

    it('tracks linked sources across consecutive tests', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest('Some\Missing\TestClass', 'first', '/project/tests/Feature/FirstTest.php');
        $recorder->linkSource('/project/resources/views/welcome.blade.php');
        $recorder->endTest();

        $recorder->beginTest('Some\Missing\TestClass', 'second', '/project/tests/Feature/SecondTest.php');
        $recorder->linkSource('/project/resources/views/about.blade.php');
        $recorder->endTest();

        expect($recorder->perTestFiles())->toBe([
            '/project/tests/Feature/FirstTest.php' => ['/project/resources/views/welcome.blade.php'],
            '/project/tests/Feature/SecondTest.php' => ['/project/resources/views/about.blade.php'],
        ]);
    });

    it('records nothing while inactive', function (): void {
        $recorder = new Recorder;

        $recorder->beginTest('Some\Missing\TestClass', 'it does things', '/project/tests/Feature/OrderTest.php');
        $recorder->linkTable('orders');
        $recorder->endTest();

        expect($recorder->perTestTables())->toBeEmpty();
    });
});

describe('activate()', function (): void {
    it('keeps xdebug from tracing the vendor directory of the project', function (): void {
        $projectRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-tia-xdebug-filter-'.bin2hex(random_bytes(4));
        mkdir($projectRoot.'/app', 0755, true);
        mkdir($projectRoot.'/vendor/acme', 0755, true);
        file_put_contents($projectRoot.'/app/Inside.php', "<?php\nfunction pest_tia_inside(): int\n{\n    return 1;\n}\n");
        file_put_contents($projectRoot.'/vendor/acme/Outside.php', "<?php\nfunction pest_tia_outside(): int\n{\n    return 2;\n}\n");
        file_put_contents($projectRoot.'/record.php', sprintf(<<<'PHP'
            <?php
            require %s;
            \Pest\TestSuite::getInstance(%s, 'tests');
            (new \Pest\Plugins\Tia\Recorder)->activate(\Pest\Plugins\Tia\ConfigurationFile::projectDefault());
            require %s;
            require %s;
            \xdebug_start_code_coverage();
            pest_tia_inside();
            pest_tia_outside();
            echo json_encode(array_keys(\xdebug_get_code_coverage()));
            PHP,
            var_export(dirname(__DIR__, 4).'/vendor/autoload.php', true),
            var_export($projectRoot, true),
            var_export($projectRoot.'/app/Inside.php', true),
            var_export($projectRoot.'/vendor/acme/Outside.php', true),
        ));

        $process = new Process(
            [PHP_BINARY, '-d', 'pcov.enabled=0', $projectRoot.'/record.php'],
            $projectRoot,
            ['XDEBUG_MODE' => 'coverage'],
        );
        $process->run();

        $realRoot = (string) realpath($projectRoot);
        $traced = json_decode($process->getOutput(), true);

        foreach (['app/Inside.php', 'vendor/acme/Outside.php', 'record.php'] as $file) {
            unlink($projectRoot.'/'.$file);
        }

        rmdir($projectRoot.'/vendor/acme');
        rmdir($projectRoot.'/vendor');
        rmdir($projectRoot.'/app');
        rmdir($projectRoot);

        expect($traced)->toBeArray($process->getErrorOutput().$process->getOutput())
            ->toContain($realRoot.'/app/Inside.php')
            ->not->toContain($realRoot.'/vendor/acme/Outside.php');
    })->skip(! extension_loaded('xdebug'), 'Xdebug is not installed.')->skipOnWindows();
});

describe('recordOnly()', function (): void {
    it('records only the test files it accepts', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();
        $recorder->recordOnly(fn (string $testFile): bool => $testFile === '/project/tests/Feature/NewTest.php');

        $recorder->beginTest('Some\Missing\TestClass', 'known', '/project/tests/Feature/KnownTest.php');
        $recorder->linkSource('/project/app/Known.php');
        $recorder->linkTable('known');
        $recorder->endTest();

        $recorder->beginTest('Some\Missing\TestClass', 'new', '/project/tests/Feature/NewTest.php');
        $recorder->linkSource('/project/app/New.php');
        $recorder->endTest();

        expect($recorder->perTestFiles())->toBe(['/project/tests/Feature/NewTest.php' => ['/project/app/New.php']])
            ->and($recorder->perTestTables())->toBeEmpty();
    });

    it('records each test file again after a reset', function (): void {
        $recorder = new Recorder;
        $recorder->recordOnly(fn (string $testFile): bool => false);
        $recorder->reset();
        $recorder->activateLinkTracking();

        $recorder->beginTest('Some\Missing\TestClass', 'known', '/project/tests/Feature/KnownTest.php');
        $recorder->linkSource('/project/app/Known.php');
        $recorder->endTest();

        expect($recorder->perTestFiles())->toBe(['/project/tests/Feature/KnownTest.php' => ['/project/app/Known.php']]);
    });
});

describe('database tests', function (): void {
    it('links the tables of the one-time database setup to every database test of the process', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest(RefreshesDatabase::class, 'seeds', '');
        $recorder->linkTable('categories', duringProcessDatabaseSetup: true);
        $recorder->linkTable('posts');
        $recorder->endTest();

        $recorder->beginTest(WrapsDatabaseInTransactions::class, 'reads', '');
        $recorder->linkTable('comments');
        $recorder->endTest();

        $recorder->beginTest(RefreshesDatabaseWithoutQueries::class, 'queries nothing', '');
        $recorder->endTest();

        $recorder->beginTest(UsesNoDatabase::class, 'computes', '');
        $recorder->endTest();

        expect($recorder->perTestTables())->toBe([
            '/project/tests/Feature/RefreshesDatabaseTest.php' => ['categories', 'migrations', 'posts'],
            '/project/tests/Feature/WrapsDatabaseInTransactionsTest.php' => ['categories', 'comments'],
            '/project/tests/Feature/RefreshesDatabaseWithoutQueriesTest.php' => ['categories', 'migrations'],
        ]);
    });

    it('keeps the setup tables of a test that migrates its own database to that test', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest(MigratesDatabase::class, 'seeds', '');
        $recorder->linkTable('categories', duringProcessDatabaseSetup: true);
        $recorder->endTest();

        $recorder->beginTest(WrapsDatabaseInTransactions::class, 'reads', '');
        $recorder->linkTable('comments');
        $recorder->endTest();

        expect($recorder->perTestTables())->toBe([
            '/project/tests/Feature/MigratesDatabaseTest.php' => ['categories', 'migrations'],
            '/project/tests/Feature/WrapsDatabaseInTransactionsTest.php' => ['comments'],
        ]);
    });

    it('links the one-time database setup of a test it does not record', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();
        $recorder->recordOnly(fn (string $testFile): bool => $testFile !== RefreshesDatabase::$__filename);

        $recorder->beginTest(RefreshesDatabase::class, 'seeds', '');
        $recorder->linkTable('categories', duringProcessDatabaseSetup: true);
        $recorder->linkTable('posts');
        $recorder->endTest();

        $recorder->beginTest(RefreshesDatabaseWithoutQueries::class, 'queries nothing', '');
        $recorder->endTest();

        expect($recorder->perTestTables())->toBe([
            '/project/tests/Feature/RefreshesDatabaseWithoutQueriesTest.php' => ['categories', 'migrations'],
        ]);
    });

    it('detects a database trait that another trait uses', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest(LazilyRefreshesDatabase::class, 'seeds', '');
        $recorder->linkTable('categories', duringProcessDatabaseSetup: true);
        $recorder->endTest();

        expect($recorder->perTestTables())->toBe([
            '/project/tests/Feature/LazilyRefreshesDatabaseTest.php' => ['categories', 'migrations'],
        ]);
    });
});
