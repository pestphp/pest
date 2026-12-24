<?php

declare(strict_types=1);

use Pest\Plugins\Tia\TestPaths;

describe('isTestFile()', function (): void {
    it('matches a standard test file under a configured directory', function (): void {
        $paths = new TestPaths(
            directories: ['tests/Unit', 'tests/Feature'],
            files: [],
            suffixes: ['Test.php'],
        );

        expect($paths->isTestFile('tests/Unit/ExampleTest.php'))->toBeTrue()
            ->and($paths->isTestFile('tests/Feature/UserTest.php'))->toBeTrue();
    });

    it('does not match a non-test file that shares the directory', function (): void {
        $paths = new TestPaths(
            directories: ['tests/Unit'],
            files: [],
            suffixes: ['Test.php'],
        );

        expect($paths->isTestFile('tests/Unit/Helper.php'))->toBeFalse();
    });

    it('does not match files outside the configured directories', function (): void {
        $paths = new TestPaths(
            directories: ['tests/Unit'],
            files: [],
            suffixes: ['Test.php'],
        );

        expect($paths->isTestFile('app/Models/UserTest.php'))->toBeFalse();
    });

    it('matches an explicitly listed file', function (): void {
        $paths = new TestPaths(
            directories: [],
            files: ['tests/Pest.php'],
            suffixes: ['Test.php'],
        );

        expect($paths->isTestFile('tests/Pest.php'))->toBeTrue();
    });

    it('honours a bare .php suffix', function (): void {
        $paths = new TestPaths(
            directories: ['tests'],
            files: [],
            suffixes: ['.php'],
        );

        expect($paths->isTestFile('tests/Unit/ExampleTest.php'))->toBeTrue()
            ->and($paths->isTestFile('tests/Unit/Helper.php'))->toBeTrue();
    });

    it('does not require a dot before the suffix', function (): void {
        $paths = new TestPaths(
            directories: ['tests/Unit'],
            files: [],
            suffixes: ['.Test.php'],
        );

        expect($paths->isTestFile('tests/Unit/ExampleTest.php'))->toBeFalse();
    });
});

describe('outside()', function (): void {
    it('returns the suites outside the test path', function (): void {
        $paths = new TestPaths(
            directories: ['tests/Unit', 'tests-external', 'tests'],
            files: ['tests/SmokeTest.php', 'src/SmokeTest.php'],
            suffixes: ['Test.php'],
        );

        expect($paths->outside('tests'))->toBe(['tests-external', 'src/SmokeTest.php']);
    });

    it('returns the test directory of a module once for all of its suites', function (): void {
        $paths = new TestPaths(
            directories: ['modules/billing/tests/Unit', 'modules/billing/tests/Feature', 'Modules/Blog/Tests/Unit'],
            files: ['modules/shop/tests/SmokeTest.php'],
            suffixes: ['Test.php'],
        );

        expect($paths->outside('tests'))->toBe(['modules/billing/tests', 'Modules/Blog/Tests', 'modules/shop/tests']);
    });

    it('returns nothing when every suite is inside the test path', function (): void {
        $paths = new TestPaths(
            directories: ['tests/Unit', 'tests/Feature'],
            files: ['tests/SmokeTest.php'],
            suffixes: ['Test.php'],
        );

        expect($paths->outside('tests'))->toBeEmpty();
    });
});
