<?php

declare(strict_types=1);

use Pest\Plugins\Tia\Recorder;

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

describe('restrictCoverageToSourceScope()', function (): void {
    it('does not trace a file outside the source scope with xdebug', function (): void {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-tia-xdebug-filter-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $outsideFile = $directory.DIRECTORY_SEPARATOR.'outside.php';
        $function = 'pest_tia_outside_'.bin2hex(random_bytes(4));
        file_put_contents($outsideFile, "<?php\nfunction {$function}(): int\n{\n    return 1;\n}\n");
        $outsideFile = (string) realpath($outsideFile);

        $recorder = new Recorder;
        $recorder->activate();
        $recorder->restrictCoverageToSourceScope();

        try {
            require $outsideFile;

            \xdebug_start_code_coverage();
            $function();
            $traced = array_keys(\xdebug_get_code_coverage());
            \xdebug_stop_code_coverage();
        } finally {
            $recorder->reset();
            unlink($outsideFile);
            rmdir($directory);
        }

        expect($traced)
            ->not->toContain($outsideFile)
            ->toContain(__FILE__);
    })->skip(
        ! function_exists('xdebug_info') || ! in_array('coverage', (array) \xdebug_info('mode'), true),
        'Xdebug in coverage mode is not loaded.',
    );
});
