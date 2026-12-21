<?php

use Pest\Exceptions\InvalidOption;
use Pest\Plugins\Parallel\Support\SlowestFirst;
use Pest\Plugins\Shard;
use Pest\Subscribers\EnsureShardTimingsAreCollected;
use Pest\Support\Arr;
use Pest\TestSuite;
use SebastianBergmann\CliParser\Parser;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

describe('getShard', function (): void {
    it('parses valid shard format', function (string $format, int $expectedIndex, int $expectedTotal): void {
        $input = new ArgvInput(['test', '--shard', $format]);

        $result = Shard::getShard($input);

        expect($result)->toBe([
            'index' => $expectedIndex,
            'total' => $expectedTotal,
        ]);
    })->with([
        ['1/2', 1, 2],
        ['2/2', 2, 2],
        ['1/4', 1, 4],
        ['4/4', 4, 4],
        ['1/10', 1, 10],
        ['10/10', 10, 10],
        ['5/100', 5, 100],
    ]);

    it('throws exception for invalid format', function (array $arguments): void {
        $input = new ArgvInput($arguments);

        Shard::getShard($input);
    })->with([
        [['test', '--shard', 'invalid']],
        [['test', '--shard', '1']],
        [['test', '--shard', '1/']],
        [['test', '--shard', '/2']],
        [['test', '--shard', 'a/b']],
        [['test', '--shard', '1.5/2']],
    ])->throws(InvalidOption::class);

    it('throws exception for invalid index or total values', function (array $arguments): void {
        $input = new ArgvInput($arguments);

        Shard::getShard($input);
    })->with([
        [['test', '--shard', '0/2']],
        [['test', '--shard', '1/0']],
        [['test', '--shard', '3/2']],
        [['test', '--shard', '5/4']],
    ])->throws(InvalidOption::class);
});

describe('buildFilterArgument', function (): void {
    it('generates compact filter for single test', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, ['Tests\\Unit\\ExampleTest']);

        expect($filter)->toBe('Tests\\\\Unit\\\\ExampleTest::');
    });

    it('generates compact filter for multiple tests with common prefix', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, [
            'Tests\\Unit\\Foo\\BarTest',
            'Tests\\Unit\\Foo\\BazTest',
        ]);

        expect($filter)->toBe('Tests\\\\Unit\\\\Foo\\\\(BarTest::|BazTest::)');
    });

    it('generates compact filter for tests with different namespaces', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, [
            'Tests\\Unit\\FooTest',
            'Tests\\Feature\\BarTest',
        ]);

        expect($filter)->toBe('Tests\\\\(Unit\\\\FooTest::|Feature\\\\BarTest::)');
    });

    it('generates a filter that selects no tests for an empty test list', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, []);

        expect('Tests\\Unit\\ExampleTest::testExample')->not->toMatch('/'.$filter.'/');
    });

    it('generates compact filter for deeply nested namespaces', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, [
            'Tests\\Unit\\Plugins\\Concerns\\Foo',
            'Tests\\Unit\\Plugins\\Concerns\\Bar',
            'Tests\\Unit\\Plugins\\Concerns\\Baz',
        ]);

        expect($filter)->toBe('Tests\\\\Unit\\\\Plugins\\\\Concerns\\\\(Foo::|Bar::|Baz::)');
    });

    it('handles mix of nested and flat namespaces', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $tests = [
            'Tests\\Unit\\SimpleTest',
            'Tests\\Unit\\Plugins\\Concerns\\HandleArguments',
            'Tests\\Unit\\Plugins\\Concerns\\Validation',
            'Tests\\Unit\\Another\\Deep\\Nested\\Test',
        ];

        $filter = $method->invoke($shard, $tests);

        expect($filter)
            ->toBe(addslashes('Tests\\Unit\\(SimpleTest::|Plugins\\Concerns\\(HandleArguments::|Validation::)|Another\\Deep\\Nested\\Test::)'));
    });

    it('does not match a class outside of the shard when another class name is its prefix', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, ['Tests\\Feature\\After']);

        expect(preg_match('{'.$filter.'}i', 'P\Tests\Feature\AfterAll::deletes file after all'))->toBe(0)
            ->and('P\Tests\Feature\After::it runs')->toMatch('{'.$filter.'}i');
    });

    it('still matches dataset variants after the class boundary', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, ['Tests\\Feature\\After']);

        expect('P\Tests\Feature\After::it runs with data set "foo"')->toMatch('{'.$filter.'}i');
    });

    it('keeps a class matchable when another class nests below its namespace', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, ['Tests\\Unit\\After', 'Tests\\Unit\\After\\AfterAll']);

        expect($filter)->toBe('Tests\\\\Unit\\\\(?:After::|After\\\\AfterAll::)')
            ->and('P\Tests\Unit\After::x')->toMatch('{'.$filter.'}i')
            ->and('P\Tests\Unit\After\AfterAll::y')->toMatch('{'.$filter.'}i');
    });

    it('keeps the filter whole when the parallel runner passes it as --filter=VALUE', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, ['Tests\\Unit\\AlphaTest', 'Tests\\Unit\\After', 'Tests\\Unit\\After\\AfterAll']);

        [$options] = new Parser()->parse(['--filter='.$filter], '', ['filter=']);

        expect($options)->toBe([['--filter', $filter]]);
    });

    it('matches a class-based test of the shard', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildFilterArgument');

        $filter = $method->invoke($shard, ['Tests\\Unit\\AlphaTest']);

        expect('Tests\Unit\AlphaTest::test_it_runs')->toMatch('{'.$filter.'}i')
            ->and('Tests\Unit\AlphaTestTwo::test_it_runs')->not->toMatch('{'.$filter.'}i');
    });
});

describe('ensureFilterLengthIsSafe', function (): void {
    it('accepts filter within length limit', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('ensureFilterLengthIsSafe');

        $filter = str_repeat('a', 1000);

        $method->invoke($shard, $filter);

        expect(true)->toBeTrue();
    });

    it('throws exception when filter exceeds default limit', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('ensureFilterLengthIsSafe');

        $filter = str_repeat('a', 32769);

        $method->invoke($shard, $filter);
    })->throws(InvalidOption::class, 'The generated filter for this shard is too long');

    it('respects custom limit from environment variable', function (): void {
        putenv('PEST_SHARD_MAX_FILTER_LENGTH=1000');

        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('ensureFilterLengthIsSafe');

        $filter = str_repeat('a', 1001);

        try {
            $method->invoke($shard, $filter);
            expect(false)->toBeTrue('Should have thrown exception');
        } catch (InvalidOption $e) {
            expect($e->getMessage())->toContain('1001 characters')
                ->and($e->getMessage())->toContain('limit is 1000 characters');
        } finally {
            putenv('PEST_SHARD_MAX_FILTER_LENGTH');
        }
    });

    it('accepts filter within custom limit', function (): void {
        putenv('PEST_SHARD_MAX_FILTER_LENGTH=1000');

        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('ensureFilterLengthIsSafe');

        $filter = str_repeat('a', 999);

        try {
            $method->invoke($shard, $filter);
            expect(true)->toBeTrue();
        } catch (InvalidOption) {
            expect(false)->toBeTrue('Should not have thrown exception');
        } finally {
            putenv('PEST_SHARD_MAX_FILTER_LENGTH');
        }
    });
});

describe('handleArguments', function (): void {
    it('returns original arguments when shard option is not present', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $arguments = ['bin/pest', 'tests/', '--parallel'];

        $result = $shard->handleArguments($arguments);

        expect($result)->toBe($arguments);
    });

    it('removes parallel arguments from test discovery', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('removeParallelArguments');

        $arguments = ['bin/pest', '--parallel', '--processes=4', 'tests/', '-p'];

        $result = $method->invoke($shard, $arguments);

        expect($result)->toBe(['bin/pest', 'tests/']);
    });
});

describe('parseListTestsOutput', function (): void {
    it('parses Tests\\ namespaced classes from --list-tests output', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        $listOutput = <<<'OUT'
 INFO  Available tests:

 - P\Tests\Features\After::__pest_evaluable_it_runs
 - P\Tests\Features\After::__pest_evaluable_it_runs_twice
 - P\Tests\Unit\Foo::test_bar
OUT;

        expect($method->invoke($shard, $listOutput))->toBe([
            'Tests\\Features\\After',
            'Tests\\Unit\\Foo',
        ]);
    });

    it('deduplicates repeated class names from multiple test methods', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        $listOutput = <<<'OUT'
 - P\Tests\Same::method_a
 - P\Tests\Same::method_b
 - P\Tests\Same::method_c
OUT;

        expect($method->invoke($shard, $listOutput))->toBe(['Tests\\Same']);
    });

    it('returns an empty list for output with no matching lines', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        expect($method->invoke($shard, ''))->toBeEmpty()
            ->and($method->invoke($shard, 'some random text'))->toBeEmpty();
    });

    it('parses non-Tests namespaced classes', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        $listOutput = <<<'OUT'
 - P\Acme\Sharding\OneTest::test_foo
 - P\Acme\Sharding\TwoTest::test_bar
 - App\Suite\BazTest::test_qux
OUT;

        expect($method->invoke($shard, $listOutput))->toBe([
            'Acme\\Sharding\\OneTest',
            'Acme\\Sharding\\TwoTest',
            'App\\Suite\\BazTest',
        ]);
    });

    it('parses module test classes living outside the tests directory', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        $listOutput = <<<'OUT'
 INFO  Available tests:

 - P\Tests\Unit\Foo::__pest_evaluable_it_works
 - P\Modules\Example\tests\ShardModuleExample::__pest_evaluable_module_test_is_listed
 - P\Modules\Billing\Tests\Feature\InvoiceTest::__pest_evaluable_it_creates_invoices
OUT;

        expect($method->invoke($shard, $listOutput))->toBe([
            'Tests\\Unit\\Foo',
            'Modules\\Example\\tests\\ShardModuleExample',
            'Modules\\Billing\\Tests\\Feature\\InvoiceTest',
        ]);
    });

    it('parses unnamespaced top-level classes', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        expect($method->invoke($shard, ' - P\FooTest::test_bar'))->toBe(['FooTest']);
    });

    it('strips the P\\ Pest prefix but keeps the rest of the FQCN', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        $listOutput = <<<'OUT'
 - P\Acme\OneTest::a
 - Acme\TwoTest::b
OUT;

        expect($method->invoke($shard, $listOutput))->toBe([
            'Acme\\OneTest',
            'Acme\\TwoTest',
        ]);
    });

    it('ignores junk lines that lack the " - …::" framing', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('parseListTestsOutput');

        $listOutput = <<<'OUT'
 INFO  Available tests:

There were errors:
garbage ::: not a test
 - P\Acme\RealTest::method
OUT;

        expect($method->invoke($shard, $listOutput))->toBe(['Acme\\RealTest']);
    });
});

describe('buildListTestsCommand', function (): void {
    it('builds the list-tests command with the forwarded --test-directory', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--update-shards'], 'custom/suite');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=custom/suite',
            '--list-tests',
        ]);
    });

    it('strips --parallel and -p when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--parallel', '--update-shards', '-p'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('forwards --test-directory even when input arguments include one', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest'], 'suites');

        expect($command)->toContain('--test-directory=suites');
    });

    it('strips --processes=N when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--parallel', '--processes=4', '--update-shards'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('strips --processes N (space-separated) when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--parallel', '--processes', '4', '--update-shards'], 'tests');

        expect($command)->not->toContain('--processes')
            ->and($command)->toContain('--update-shards')
            ->and($command)->toContain('--test-directory=tests');
    });

    it('strips --runner when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['artisan', 'test', '--runner=\\Illuminate\\Testing\\ParallelRunner', '--shard=1/3'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'artisan',
            'test',
            '--shard=1/3',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('strips a space-separated --runner and its value when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['artisan', 'test', '--runner', '\\Illuminate\\Testing\\ParallelRunner', '--shard=1/3'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'artisan',
            'test',
            '--shard=1/3',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('strips paratest-only options when building the list-tests command', function (array $arguments): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $method = $reflection->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['vendor/bin/pest', '--parallel', ...$arguments, '--stop-on-failure', '--update-shards'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'vendor/bin/pest',
            '--stop-on-failure',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    })->with([
        '--max-batch-size=N' => [['--max-batch-size=100']],
        '--max-batch-size N' => [['--max-batch-size', '100']],
        '-m N' => [['-m', '100']],
        '-mN' => [['-m100']],
        '-m=N' => [['-m=100']],
        '--processes N' => [['--processes', '8']],
        '--max-processes=N' => [['--max-processes=8']],
        '--passthru-php' => [['--passthru-php=-d memory_limit=1G']],
        '--tmp-dir' => [['--tmp-dir', '/tmp/paratest']],
        '--functional' => [['--functional']],
        '--no-test-tokens' => [['--no-test-tokens']],
    ]);
});

describe('addOutput', function (): void {
    it('displays shard information after test execution', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $property = $reflection->getProperty('shard');
        $property->setValue(null, [
            'index' => 2,
            'total' => 4,
            'testsRan' => 25,
            'testsCount' => 100,
        ]);

        $exitCode = $shard->addOutput(0);
        $outputText = $output->fetch();

        expect($exitCode)->toBe(0)
            ->and($outputText)->toContain('Shard:')
            ->and($outputText)->toContain('2 of 4')
            ->and($outputText)->toContain('25 files ran')
            ->and($outputText)->toContain('out of 100');
    });

    it('uses singular form for single test file', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $property = $reflection->getProperty('shard');
        $property->setValue(null, [
            'index' => 1,
            'total' => 4,
            'testsRan' => 1,
            'testsCount' => 100,
        ]);

        $shard->addOutput(0);
        $outputText = $output->fetch();

        expect($outputText)->toContain('1 file ran')
            ->and($outputText)->not->toContain('1 files');
    });

    it('returns original exit code when shard is not set', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $property = $reflection->getProperty('shard');
        $property->setValue(null, null);

        $exitCode = $shard->addOutput(1);
        $outputText = $output->fetch();

        expect($exitCode)->toBe(1)
            ->and($outputText)->not->toContain('Shard:');
    });
});

describe('timings file', function (): void {
    afterEach(function (): void {
        $reflection = new ReflectionClass(Shard::class);
        $reflection->getProperty('timingsFilename')->setValue(null, null);
        $reflection->getProperty('externalTimings')->setValue(null, null);
        $reflection->getProperty('collectedTimings')->setValue(null, null);
        $reflection->getProperty('knownTests')->setValue(null, null);
        $reflection->getProperty('updateShards')->setValue(null, false);
        $reflection->getProperty('shard')->setValue(null, null);

        new ReflectionClass(EnsureShardTimingsAreCollected::class)
            ->getProperty('timings')
            ->setValue(null, []);
    });

    it('reads and writes shards.json until a plugin overrides the filename', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('shardsPath');

        expect($method->invoke($shard))->toEndWith('.pest'.DIRECTORY_SEPARATOR.'shards.json');

        Shard::useTimingsFile('mutation-shards.json');

        expect($method->invoke($shard))->toEndWith('.pest'.DIRECTORY_SEPARATOR.'mutation-shards.json');
    });

    it('prefers timings supplied by a plugin over the ones collected from the test run', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        new ReflectionClass(EnsureShardTimingsAreCollected::class)
            ->getProperty('timings')
            ->setValue(null, ['Tests\\Unit\\CollectedTest' => 9.0]);

        Shard::useTimings(['Tests\\Unit\\SuppliedTest' => 1.5]);

        $method = new ReflectionClass($shard)->getMethod('collectTimings');

        expect($method->invoke($shard))->toBe(['Tests\\Unit\\SuppliedTest' => 1.5]);
    });

    it('records known tests without supplied timings as zero', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $reflection->getProperty('knownTests')->setValue(null, ['Tests\\Unit\\MutatedTest', 'Tests\\Unit\\PlainTest']);

        Shard::useTimingsFile('shards-fixture.json');
        Shard::useTimings($timings = ['Tests\\Unit\\MutatedTest' => 4.5]);

        $path = $reflection->getMethod('shardsPath')->invoke($shard);

        try {
            $reflection->getMethod('writeTimings')->invoke($shard, $timings);

            expect(json_decode((string) file_get_contents($path), true)['timings'])->toEqual([
                'Tests\\Unit\\MutatedTest' => 4.5,
                'Tests\\Unit\\PlainTest' => 0.0,
            ]);
        } finally {
            @unlink($path);
        }
    });

    it('keeps timings supplied by a plugin even when the test suite did not pass', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        new ReflectionClass($shard)->getProperty('updateShards')->setValue(null, true);

        Shard::useTimingsFile('mutation-shards.json');
        Shard::useTimings(['Tests\\Unit\\SuppliedTest' => 1.5]);

        $paratest = Arr::get($_SERVER, 'PARATEST');
        unset($_SERVER['PARATEST']);

        try {
            expect($shard->addOutput(1))->toBe(1)
                ->and($output->fetch())->toContain('mutation-shards.json updated with timings for 1 test class.');
        } finally {
            if ($paratest !== null) {
                $_SERVER['PARATEST'] = $paratest;
            }
        }
    });

    it('strips coverage arguments when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--coverage-php=/tmp/coverage.php', '--update-shards'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('strips the separate path of a coverage argument when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--coverage-php', '/tmp/coverage.php', '--update-shards'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('strips the separate value of a coverage option when building the list-tests command', function (string $option): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', $option, '/tmp/value', '--update-shards'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    })->with(['--coverage-jsonl', '--coverage-filter', '--min', '--exactly']);

    it('strips the separate value of the parallel processes option when building the list-tests command', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('buildListTestsCommand');

        $command = $method->invoke($shard, ['bin/pest', '--parallel', '--processes', '4', '--update-shards'], 'tests');

        expect($command)->toBe([
            PHP_BINARY,
            'bin/pest',
            '--update-shards',
            '--test-directory=tests',
            '--list-tests',
        ]);
    });

    it('keeps a unit saved with no test classes, but drops one emptied by removed classes', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('withoutRemovedTests');

        $units = [
            'src/Explicit.php' => ['time' => 1.0, 'tests' => []],
            'src/Emptied.php' => ['time' => 2.0, 'tests' => ['Tests\\Unit\\RemovedTest']],
        ];

        expect($method->invoke($shard, $units, ['Tests\\Unit\\AliveTest']))->toBe([
            'src/Explicit.php' => ['time' => 1.0, 'tests' => []],
        ]);
    });

    it('drops test classes that no longer exist from the stored units', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('withoutRemovedTests');

        $units = [
            'Tests\\Unit\\AliveTest' => ['time' => 1.0, 'tests' => ['Tests\\Unit\\AliveTest']],
            'Tests\\Unit\\RemovedTest' => ['time' => 100.0, 'tests' => ['Tests\\Unit\\RemovedTest']],
            'src/Bundle.php' => ['time' => 2.0, 'tests' => ['Tests\\Unit\\AliveTest', 'Tests\\Unit\\RemovedTest']],
        ];

        expect($method->invoke($shard, $units, ['Tests\\Unit\\AliveTest']))->toBe([
            'Tests\\Unit\\AliveTest' => ['time' => 1.0, 'tests' => ['Tests\\Unit\\AliveTest']],
            'src/Bundle.php' => ['time' => 2.0, 'tests' => ['Tests\\Unit\\AliveTest']],
        ]);
    });
});

describe('units', function (): void {
    afterEach(function (): void {
        $reflection = new ReflectionClass(Shard::class);
        $reflection->getProperty('timingsFilename')->setValue(null, null);
        $reflection->getProperty('externalTimings')->setValue(null, null);
        $reflection->getProperty('collectedTimings')->setValue(null, null);
        $reflection->getProperty('knownTests')->setValue(null, null);
        $reflection->getProperty('ownership')->setValue(null, null);
        $reflection->getProperty('shardsOutdated')->setValue(null, false);
    });

    it('treats a bare timing as a unit bundling only its own test class', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('normaliseUnits');

        expect($method->invoke($shard, ['Tests\\Unit\\FooTest' => 1.5]))->toBe([
            'Tests\\Unit\\FooTest' => ['time' => 1.5, 'tests' => ['Tests\\Unit\\FooTest']],
        ]);
    });

    it('keeps the test classes a unit bundles together in one shard', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('partitionByTime');

        $partitions = $method->invoke($shard, [
            'app/Heavy.php' => ['time' => 10.0, 'tests' => ['Tests\\Unit\\OneTest', 'Tests\\Unit\\TwoTest']],
            'app/Light.php' => ['time' => 1.0, 'tests' => ['Tests\\Unit\\ThreeTest']],
            'app/Medium.php' => ['time' => 4.0, 'tests' => ['Tests\\Unit\\FourTest']],
        ], 2);

        expect(array_keys($partitions[0]))->toBe(['app/Heavy.php'])
            ->and(array_keys($partitions[1]))->toBe(['app/Medium.php', 'app/Light.php']);
    });

    it('owns every unit when the run is not time-balanced', function (): void {
        expect(Shard::owns('app/Anything.php'))->toBeTrue();
    });

    it('owns only the units allocated to the current shard', function (): void {
        new ReflectionClass(Shard::class)->getProperty('ownership')->setValue(null, [
            'app/Mine.php' => true,
            'app/Theirs.php' => false,
        ]);

        expect(Shard::owns('app/Mine.php'))->toBeTrue()
            ->and(Shard::owns('app/Theirs.php'))->toBeFalse()
            ->and(new ReflectionClass(Shard::class)->getProperty('shardsOutdated')->getValue())->toBeFalse();
    });

    it('owns a unit the timings file does not know in every shard, and reports the file as out of date', function (): void {
        $reflection = new ReflectionClass(Shard::class);
        $reflection->getProperty('ownership')->setValue(null, ['app/Theirs.php' => false]);

        expect(Shard::owns('app/New.php'))->toBeTrue()
            ->and($reflection->getProperty('shardsOutdated')->getValue())->toBeTrue();
    });

    it('keeps a unit that bundles no test class when writing', function (): void {
        $shard = new Shard(new BufferedOutput);

        $reflection = new ReflectionClass($shard);
        $reflection->getProperty('knownTests')->setValue(null, ['Tests\\Unit\\FooTest']);

        expect(array_keys($reflection->getMethod('unitsToWrite')->invoke($shard, [
            'app/Uncovered.php' => ['time' => 0.0, 'tests' => []],
            'app/Gone.php' => ['time' => 1.0, 'tests' => ['Tests\\Unit\\GoneTest']],
        ])))->toBe(['app/Uncovered.php', 'Tests\\Unit\\FooTest']);
    });

    it('collects every test class the given units bundle', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $method = new ReflectionClass($shard)->getMethod('testsOf');

        expect($method->invoke($shard, [
            'app/One.php' => ['time' => 1.0, 'tests' => ['Tests\\Unit\\FooTest', 'Tests\\Unit\\BarTest']],
            'app/Two.php' => ['time' => 1.0, 'tests' => ['Tests\\Unit\\BarTest']],
        ]))->toBe(['Tests\\Unit\\FooTest', 'Tests\\Unit\\BarTest']);
    });

    it('writes bundled units, and reads back both shapes', function (): void {
        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $reflection->getProperty('knownTests')->setValue(null, ['Tests\\Unit\\FooTest', 'Tests\\Unit\\BarTest']);

        Shard::useTimingsFile('units-fixture.json');
        Shard::useTimings($units = [
            'app/One.php' => ['time' => 4.5, 'tests' => ['Tests\\Unit\\FooTest']],
        ]);

        $path = $reflection->getMethod('shardsPath')->invoke($shard);

        try {
            $reflection->getMethod('writeTimings')->invoke($shard, $units);

            expect(json_decode((string) file_get_contents($path), true))->toHaveKey('units')
                ->and($reflection->getMethod('loadShardsFile')->invoke($shard))->toEqual([
                    'app/One.php' => ['time' => 4.5, 'tests' => ['Tests\\Unit\\FooTest']],
                    'Tests\\Unit\\BarTest' => ['time' => 0.0, 'tests' => ['Tests\\Unit\\BarTest']],
                ]);
        } finally {
            @unlink($path);
        }
    });

    it('gives the time of each test class to the parallel runner, splits a bundled unit between its classes, and adds the shares of a class in several units', function (): void {
        $shard = new Shard(new BufferedOutput);
        $reflection = new ReflectionClass($shard);

        Shard::useTimingsFile('parallel-fixture.json');

        $path = $reflection->getMethod('shardsPath')->invoke($shard);

        try {
            file_put_contents($path, json_encode([
                'units' => [
                    'Tests\\Unit\\FooTest' => ['time' => 3.0, 'tests' => ['Tests\\Unit\\FooTest']],
                    'app/Bundle.php' => ['time' => 4.0, 'tests' => ['Tests\\Unit\\BarTest', 'Tests\\Unit\\BazTest']],
                    'app/Empty.php' => ['time' => 1.0, 'tests' => []],
                    'app/Shared.php' => ['time' => 6.0, 'tests' => ['Tests\\Unit\\FooTest', 'Tests\\Unit\\BazTest']],
                ],
                'metadata' => ['source' => 'fixture'],
            ]));

            expect($shard->timingsByClass())->toBe([
                'Tests\\Unit\\FooTest' => 6.0,
                'Tests\\Unit\\BarTest' => 2.0,
                'Tests\\Unit\\BazTest' => 5.0,
            ])->and(Shard::metadata())->toBeEmpty();
        } finally {
            @unlink($path);
        }
    });

    it('gives no timings to the parallel runner when the shards file is missing or corrupt', function (): void {
        $shard = new Shard(new BufferedOutput);
        $reflection = new ReflectionClass($shard);

        Shard::useTimingsFile('parallel-corrupt-fixture.json');

        $path = $reflection->getMethod('shardsPath')->invoke($shard);

        expect($shard->timingsByClass())->toBeEmpty();

        try {
            file_put_contents($path, '{not json');

            expect($shard->timingsByClass())->toBeEmpty();
        } finally {
            @unlink($path);
        }
    });

    it('keeps the suite order when the shards file names a numeric test class', function (): void {
        $shard = new Shard(new BufferedOutput);

        Shard::useTimingsFile('parallel-numeric-class-fixture.json');

        $path = new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard);

        try {
            file_put_contents($path, json_encode(['timings' => ['123' => 1.0]]));

            $groups = [['/a/FirstTest.php'], ['/b/SecondTest.php']];

            expect(SlowestFirst::fromClassTimings($shard->timingsByClass())->order($groups))->toBe($groups);
        } finally {
            @unlink($path);
        }
    });

    it('gives no timings and raises no notice when the shards path is a directory', function (): void {
        $shard = new Shard(new BufferedOutput);

        Shard::useTimingsFile('parallel-directory-fixture.json');

        $path = new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard);
        $notices = [];

        mkdir($path);
        set_error_handler(function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $timings = $shard->timingsByClass();
        } finally {
            restore_error_handler();
            rmdir($path);
        }

        expect($timings)->toBeEmpty()
            ->and($notices)->toBeEmpty();
    });

    it('gives no timings and raises no notice when the shards file cannot be read', function (): void {
        $shard = new Shard(new BufferedOutput);

        Shard::useTimingsFile('parallel-unreadable-fixture.json');

        $path = new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard);
        $notices = [];

        file_put_contents($path, json_encode(['timings' => ['Tests\\FirstTest' => 1.0]]));
        chmod($path, 0000);

        if (is_readable($path)) {
            chmod($path, 0644);
            unlink($path);

            $this->markTestSkipped('The file system ignores the permissions of this file.');
        }

        set_error_handler(function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $timings = $shard->timingsByClass();
        } finally {
            restore_error_handler();
            chmod($path, 0644);
            unlink($path);
        }

        expect($timings)->toBeEmpty()
            ->and($notices)->toBeEmpty();
    });

    it('reports the read error of the shards file to the explicit shard option', function (): void {
        $shard = new Shard(new BufferedOutput);
        $reflection = new ReflectionClass($shard);

        Shard::useTimingsFile('shard-unreadable-fixture.json');

        $path = $reflection->getMethod('shardsPath')->invoke($shard);

        file_put_contents($path, json_encode(['timings' => ['Tests\\FirstTest' => 1.0]]));
        chmod($path, 0000);

        if (is_readable($path)) {
            chmod($path, 0644);
            unlink($path);

            $this->markTestSkipped('The file system ignores the permissions of this file.');
        }

        set_error_handler(fn (): bool => true);

        try {
            expect(fn () => $reflection->getMethod('loadShardsFile')->invoke($shard))
                ->toThrow(InvalidOption::class, 'could not be read');
        } finally {
            restore_error_handler();
            chmod($path, 0644);
            unlink($path);
        }
    });
});

describe('PEST_SHARD_FILE', function (): void {
    afterEach(function (): void {
        putenv('PEST_SHARD_FILE');

        $reflection = new ReflectionClass(Shard::class);
        $reflection->getProperty('timingsFilename')->setValue(null, null);
        $reflection->getProperty('collectedTimings')->setValue(null, null);
        $reflection->getProperty('shard')->setValue(null, null);
        $reflection->getProperty('shardsOutdated')->setValue(null, false);
    });

    it('resolves a relative path against the project root', function (): void {
        putenv('PEST_SHARD_FILE=tests/.pest/browser-shards.json');

        $shard = new Shard(new BufferedOutput);

        expect(new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard))
            ->toBe(TestSuite::getInstance()->rootPath.DIRECTORY_SEPARATOR.'tests/.pest/browser-shards.json');
    });

    it('uses an absolute path as is', function (string $path): void {
        putenv('PEST_SHARD_FILE='.$path);

        $shard = new Shard(new BufferedOutput);

        expect(new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard))->toBe($path);
    })->with([
        '/tmp/shards.json',
        'C:\\shards\\shards.json',
        'C:/shards/shards.json',
        '\\\\server\\share\\shards.json',
    ]);

    it('takes precedence over the timings file a plugin chose', function (): void {
        Shard::useTimingsFile('mutation-shards.json');
        putenv('PEST_SHARD_FILE=tests/.pest/browser-shards.json');

        $shard = new Shard(new BufferedOutput);

        expect(new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard))
            ->toBe(TestSuite::getInstance()->rootPath.DIRECTORY_SEPARATOR.'tests/.pest/browser-shards.json');
    });

    it('falls back to the timings file a plugin chose when empty', function (): void {
        Shard::useTimingsFile('mutation-shards.json');
        putenv('PEST_SHARD_FILE=');

        $shard = new Shard(new BufferedOutput);

        expect(new ReflectionClass($shard)->getMethod('shardsPath')->invoke($shard))
            ->toEndWith('.pest'.DIRECTORY_SEPARATOR.'mutation-shards.json');
    });

    it('shows the custom path in the update message', function (): void {
        putenv('PEST_SHARD_FILE=tests/.pest/browser-shards.json');

        $output = new BufferedOutput;
        $shard = new Shard($output);

        new ReflectionClass($shard)->getProperty('collectedTimings')->setValue(null, ['Tests\\Unit\\SuppliedTest' => 1.5]);

        $shard->addOutput(0);

        expect($output->fetch())->toContain('tests/.pest/browser-shards.json updated with timings for 1 test class.');
    });

    it('shows the custom path in the out of date warning', function (): void {
        putenv('PEST_SHARD_FILE=tests/.pest/browser-shards.json');

        $output = new BufferedOutput;
        $shard = new Shard($output);

        $reflection = new ReflectionClass($shard);
        $reflection->getProperty('shard')->setValue(null, ['index' => 1, 'total' => 2, 'testsRan' => 1, 'testsCount' => 2]);
        $reflection->getProperty('shardsOutdated')->setValue(null, true);

        $shard->addOutput(0);

        expect($output->fetch())->toContain('The [tests/.pest/browser-shards.json] file is out of date.');
    });
});
