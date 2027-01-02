<?php

declare(strict_types=1);

use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\WatchDefaults\Laravel;
use Pest\Plugins\Tia\WatchPatterns;
use Pest\Support\Container;
use Pest\Support\View;
use PHPUnit\Framework\TestStatus\TestStatus;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

describe('shouldRerunStatus()', function (): void {
    it('re-runs failures and errors, replays successes', function (): void {
        $graph = new Graph(sys_get_temp_dir());

        expect($graph->shouldRerunStatus(TestStatus::failure('boom')))->toBeTrue()
            ->and($graph->shouldRerunStatus(TestStatus::error('boom')))->toBeTrue()
            ->and($graph->shouldRerunStatus(TestStatus::success()))->toBeFalse();
    });
});

describe('applyMigrationChanges()', function (): void {
    beforeEach(function (): void {
        $this->projectRoot = sys_get_temp_dir().'/pest-tia-graph-'.bin2hex(random_bytes(4));
        mkdir($this->projectRoot.'/database/migrations', 0755, true);
        file_put_contents(
            $this->projectRoot.'/database/migrations/2024_01_01_000000_create_orders_table.php',
            "<?php Schema::create('orders', function () {});",
        );

        $this->watchPatterns = new WatchPatterns;
        Container::getInstance()->add(WatchPatterns::class, $this->watchPatterns);
    });

    afterEach(function (): void {
        @unlink($this->projectRoot.'/database/migrations/2024_01_01_000000_create_orders_table.php');
        @rmdir($this->projectRoot.'/database/migrations');
        @rmdir($this->projectRoot.'/database');
        @rmdir($this->projectRoot);

        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
    });

    it('selects tests whose recorded tables intersect the changed migration', function (): void {
        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/OrderTest.php', 'app/Models/Order.php');
        $graph->link('tests/Feature/UserTest.php', 'app/Models/User.php');
        $graph->replaceTestTables([
            'tests/Feature/OrderTest.php' => ['orders'],
            'tests/Feature/UserTest.php' => ['users'],
        ]);

        $affected = $graph->affected(['database/migrations/2024_01_01_000000_create_orders_table.php']);

        expect($affected)->toBe(['tests/Feature/OrderTest.php']);
    });

    it('falls back to watch patterns when no table usage was recorded at all', function (): void {
        $this->watchPatterns->add(['database/migrations/**' => 'tests/Feature']);

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/OrderTest.php', 'app/Models/Order.php');

        $affected = $graph->affected(['database/migrations/2024_01_01_000000_create_orders_table.php']);

        expect($affected)->toBe(['tests/Feature/OrderTest.php']);
    });

    it('applies custom watch patterns alongside the recorded tables', function (): void {
        $this->watchPatterns->add(['database/migrations/**' => 'tests/Feature/AdminTest.php']);

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/OrderTest.php', 'app/Models/Order.php');
        $graph->link('tests/Feature/AdminTest.php', 'app/Http/Controllers/AdminController.php');
        $graph->replaceTestTables([
            'tests/Feature/OrderTest.php' => ['orders'],
            'tests/Feature/AdminTest.php' => ['users'],
        ]);

        $affected = $graph->affected(['database/migrations/2024_01_01_000000_create_orders_table.php']);

        expect($affected)->toEqualCanonicalizing(['tests/Feature/OrderTest.php', 'tests/Feature/AdminTest.php']);
    });
});

describe('rerun tracking', function (): void {
    beforeEach(function (): void {
        $this->projectRoot = sys_get_temp_dir().'/pest-tia-rerun-'.bin2hex(random_bytes(4));
        mkdir($this->projectRoot.'/tests/Feature', 0755, true);

        touch($this->projectRoot.'/tests/Feature/FooTest.php');
        touch($this->projectRoot.'/tests/Feature/BarTest.php');
    });

    afterEach(function (): void {
        @unlink($this->projectRoot.'/tests/Feature/FooTest.php');
        @unlink($this->projectRoot.'/tests/Feature/BarTest.php');
        @rmdir($this->projectRoot.'/tests/Feature');
        @rmdir($this->projectRoot.'/tests');
        @rmdir($this->projectRoot);
    });

    it('reruns cached failures via their file', function (): void {
        $graph = new Graph($this->projectRoot);
        $graph->setResult('main', 'Tests\FooTest::it fails', 7, 'boom', 0.1, 1, 'tests/Feature/FooTest.php');
        $graph->setResult('main', 'Tests\BarTest::it passes', 0, '', 0.1, 1, 'tests/Feature/BarTest.php');

        expect($graph->testFilesToRerun('main'))->toBe(['tests/Feature/FooTest.php'])
            ->and($graph->hasUnlocatedTestsToRerun('main'))->toBeFalse();
    });

    it('flags cached failures whose file is unknown', function (): void {
        $graph = new Graph($this->projectRoot);
        $graph->setResult('main', 'Tests\EvalTest::it fails', 7, 'boom', 0.1, 1);

        expect($graph->testFilesToRerun('main'))->toBeEmpty()
            ->and($graph->hasUnlocatedTestsToRerun('main'))->toBeTrue();
    });
});

describe('applyBladeStaticChanges()', function (): void {
    beforeEach(function (): void {
        $this->projectRoot = sys_get_temp_dir().'/pest-tia-blade-'.bin2hex(random_bytes(4));
        mkdir($this->projectRoot.'/resources/views/components/card', 0755, true);

        file_put_contents($this->projectRoot.'/resources/views/page.blade.php', '<div><x-card /></div>');
        file_put_contents($this->projectRoot.'/resources/views/components/card/index.blade.php', '<div>{{ $slot }}</div>');
        file_put_contents($this->projectRoot.'/resources/views/components/unused.blade.php', '<div>never referenced</div>');

        $this->watchPatterns = new WatchPatterns;
        Container::getInstance()->add(WatchPatterns::class, $this->watchPatterns);
    });

    afterEach(function (): void {
        @unlink($this->projectRoot.'/resources/views/page.blade.php');
        @unlink($this->projectRoot.'/resources/views/components/card/index.blade.php');
        @unlink($this->projectRoot.'/resources/views/components/unused.blade.php');
        @rmdir($this->projectRoot.'/resources/views/components/card');
        @rmdir($this->projectRoot.'/resources/views/components');
        @rmdir($this->projectRoot.'/resources/views');
        @rmdir($this->projectRoot.'/resources');
        @rmdir($this->projectRoot);

        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
    });

    it('maps an anonymous index component to the views that render it', function (): void {
        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/PageTest.php', 'resources/views/page.blade.php');

        $affected = $graph->affected(['resources/views/components/card/index.blade.php']);

        expect($affected)->toBe(['tests/Feature/PageTest.php']);
    });

    it('falls back to watch patterns for components with no matched usage', function (): void {
        $this->watchPatterns->add(['resources/views/**' => 'tests/Feature']);

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/PageTest.php', 'resources/views/page.blade.php');

        $affected = $graph->affected(['resources/views/components/unused.blade.php']);

        expect($affected)->toBe(['tests/Feature/PageTest.php']);
    });
});

describe('Livewire component views', function (): void {
    beforeEach(function (): void {
        $this->projectRoot = sys_get_temp_dir().'/pest-tia-livewire-sfc-'.bin2hex(random_bytes(4));
        mkdir($this->projectRoot, 0755, true);

        $this->watchPatterns = new WatchPatterns;
        $this->watchPatterns->add(['resources/views/**' => 'tests/Feature']);
        Container::getInstance()->add(WatchPatterns::class, $this->watchPatterns);
    });

    afterEach(function (): void {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->projectRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);

            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($this->projectRoot);

        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
    });

    it('maps a changed component to generated views from different workers', function (): void {
        $ordersPath = 'resources/views/components/orders.blade.php';
        $usersPath = 'resources/views/components/admin/⚡users.blade.php';
        $ordersHash = substr(md5(DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $ordersPath)), 0, 8);
        $usersHash = substr(md5(DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $usersPath)), 0, 8);

        mkdir(dirname($this->projectRoot.'/'.$ordersPath), 0755, true);
        mkdir(dirname($this->projectRoot.'/'.$usersPath), 0755, true);
        file_put_contents($this->projectRoot.'/'.$ordersPath, '<div>Orders</div>');
        file_put_contents($this->projectRoot.'/'.$usersPath, '<div>Users</div>');

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/OrdersTest.php', 'storage/framework/views/test_1/livewire/views/'.$ordersHash.'.blade.php');
        $graph->link('tests/Feature/UsersTest.php', 'storage/framework/views/test_2/livewire/views/'.$usersHash.'.blade.php');

        expect($graph->affected([$ordersPath]))->toBe(['tests/Feature/OrdersTest.php']);
    });

    it('maps documented SFC locations', function (string $sourcePath): void {
        $hash = substr(md5(DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $sourcePath)), 0, 8);

        mkdir(dirname($this->projectRoot.'/'.$sourcePath), 0755, true);
        file_put_contents($this->projectRoot.'/'.$sourcePath, '<div>Component</div>');

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/ComponentTest.php', 'storage/framework/views/test_3/livewire/views/'.$hash.'.blade.php');
        $graph->link('tests/Feature/UnrelatedTest.php', 'storage/framework/views/test_4/livewire/views/deadbeef.blade.php');

        expect($graph->affected([$sourcePath]))->toBe(['tests/Feature/ComponentTest.php']);
    })->with([
        'default pages namespace' => ['resources/views/pages/post/⚡create.blade.php'],
        'default layouts namespace without emoji' => ['resources/views/layouts/app.blade.php'],
        'additional component location' => ['resources/views/widgets/orders.blade.php'],
    ]);

    it('maps documented MFC locations using the component directory hash', function (string $componentDirectory, string $viewPath): void {
        $hash = substr(md5(DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $componentDirectory)), 0, 8);
        $classPath = $componentDirectory.'/'.basename($viewPath, '.blade.php').'.php';

        mkdir($this->projectRoot.'/'.$componentDirectory, 0755, true);
        file_put_contents($this->projectRoot.'/'.$viewPath, '<div>Component</div>');
        file_put_contents($this->projectRoot.'/'.$classPath, '<?php');

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/ComponentTest.php', 'storage/framework/views/test_5/livewire/views/'.$hash.'.blade.php');
        $graph->link('tests/Feature/UnrelatedTest.php', 'storage/framework/views/test_6/livewire/views/deadbeef.blade.php');

        expect($graph->affected([$viewPath]))->toBe(['tests/Feature/ComponentTest.php']);
    })->with([
        'default component location' => ['resources/views/components/post/⚡create', 'resources/views/components/post/⚡create/create.blade.php'],
        'default component location without emoji' => ['resources/views/components/post/create', 'resources/views/components/post/create/create.blade.php'],
        'index convention' => ['resources/views/components/post/⚡index', 'resources/views/components/post/⚡index/index.blade.php'],
    ]);

    it('maps a changed MFC sibling through the component directory hash', function (string $sibling, string $generated): void {
        $componentDirectory = 'resources/views/components/post/⚡create';
        $hash = substr(md5(DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $componentDirectory)), 0, 8);

        mkdir($this->projectRoot.'/'.$componentDirectory, 0755, true);
        file_put_contents($this->projectRoot.'/'.$componentDirectory.'/create.blade.php', '<div>Component</div>');
        file_put_contents($this->projectRoot.'/'.$componentDirectory.'/create.php', '<?php');
        file_put_contents($this->projectRoot.'/'.$componentDirectory.'/create.js', '// js');

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/ComponentTest.php', 'storage/framework/views/test_7/livewire/'.str_replace('{hash}', $hash, $generated));
        $graph->link('tests/Feature/UnrelatedTest.php', 'storage/framework/views/test_8/livewire/views/deadbeef.blade.php');

        expect($graph->affected([$componentDirectory.'/'.$sibling]))->toBe(['tests/Feature/ComponentTest.php']);
    })->with([
        'class sibling via the generated class' => ['create.php', 'classes/{hash}.php'],
        'class sibling via the generated view' => ['create.php', 'views/{hash}.blade.php'],
        'asset sibling via the generated view' => ['create.js', 'views/{hash}.blade.php'],
    ]);

    it('preserves direct view edges for class-based components', function (): void {
        $viewPath = 'resources/views/livewire/create-post.blade.php';

        mkdir(dirname($this->projectRoot.'/'.$viewPath), 0755, true);
        file_put_contents($this->projectRoot.'/'.$viewPath, '<div>Create post</div>');

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/CreatePostTest.php', $viewPath);

        expect($graph->affected([$viewPath]))->toBe(['tests/Feature/CreatePostTest.php']);
    });

    it('falls back to watch patterns when no generated view matches', function (): void {
        $ordersPath = 'resources/views/components/orders.blade.php';
        $ordersHash = substr(md5(DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $ordersPath)), 0, 8);
        $unmatchedPath = 'resources/views/components/unmatched.blade.php';

        mkdir(dirname($this->projectRoot.'/'.$ordersPath), 0755, true);
        file_put_contents($this->projectRoot.'/'.$ordersPath, '<div>Orders</div>');
        file_put_contents($this->projectRoot.'/'.$unmatchedPath, '<div>Unmatched</div>');

        $graph = new Graph($this->projectRoot);
        $graph->link('tests/Feature/OrdersTest.php', 'storage/framework/views/test_1/livewire/views/'.$ordersHash.'.blade.php');
        $graph->link('tests/Feature/UsersTest.php', 'storage/framework/views/test_2/livewire/views/deadbeef.blade.php');

        expect($graph->affected([$unmatchedPath]))
            ->toBe(['tests/Feature/OrdersTest.php', 'tests/Feature/UsersTest.php']);
    });
});

describe('markKnownTestFiles()', function (): void {
    it('makes a test file with no edges known', function (): void {
        $graph = new Graph(sys_get_temp_dir());

        expect($graph->knowsTest('tests/Unit/ExampleTest.php'))->toBeFalse();

        $graph->markKnownTestFiles(['tests/Unit/ExampleTest.php']);

        expect($graph->knowsTest('tests/Unit/ExampleTest.php'))->toBeTrue();
    });

    it('does not clobber edges of an already-known test file', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->link('tests/Feature/UserTest.php', 'app/Models/User.php');

        $graph->markKnownTestFiles(['tests/Feature/UserTest.php']);

        $affected = $graph->affected(['app/Models/User.php']);

        expect($affected)->toContain('tests/Feature/UserTest.php');
    });

    it('ignores paths outside the project root', function (): void {
        $graph = new Graph(sys_get_temp_dir());

        $graph->markKnownTestFiles(['/somewhere/else/tests/FooTest.php']);

        expect($graph->knowsTest('/somewhere/else/tests/FooTest.php'))->toBeFalse();
    });
});

describe('Laravel boot files', function (): void {
    beforeEach(function (): void {
        $this->projectRoot = sys_get_temp_dir().'/pest-tia-boot-'.bin2hex(random_bytes(4));

        foreach (['config/app.php', 'config/services/mail.php', 'bootstrap/providers.php', 'bootstrap/cache/config.php', 'app/Other.php'] as $file) {
            @mkdir(dirname($this->projectRoot.'/'.$file), 0755, true);
            file_put_contents($this->projectRoot.'/'.$file, "<?php\n\nreturn [];\n");
        }

        $this->watchPatterns = new WatchPatterns;
        Container::getInstance()->add(WatchPatterns::class, $this->watchPatterns);

        $this->graph = new Graph($this->projectRoot);

        foreach (['config/app.php', 'config/services/mail.php', 'bootstrap/providers.php', 'bootstrap/cache/config.php'] as $file) {
            $this->graph->link('tests/Feature/FirstInWorkerTest.php', $file);
        }

        $this->graph->link('tests/Feature/OtherTest.php', 'app/Other.php');
    });

    afterEach(function (): void {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->projectRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);

            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($this->projectRoot);

        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
    });

    it('applies the watch patterns to a boot file that the graph links to one test only', function (string $bootFile): void {
        $this->watchPatterns->add(['config/**/*.php' => 'tests', 'bootstrap/*.php' => 'tests']);

        expect($this->graph->affected([$bootFile]))
            ->toEqualCanonicalizing(['tests/Feature/FirstInWorkerTest.php', 'tests/Feature/OtherTest.php']);
    })->with(['config/app.php', 'config/services/mail.php', 'bootstrap/providers.php']);

    it('keeps the recorded edges of a boot file that no pattern watches', function (): void {
        expect($this->graph->affected(['config/app.php']))->toBe(['tests/Feature/FirstInWorkerTest.php']);
    });

    it('does not treat the framework cache as a boot file', function (): void {
        new ReflectionProperty(WatchPatterns::class, 'defaultPatterns')->setValue($this->watchPatterns, ['bootstrap/**' => ['tests']]);

        expect($this->graph->affected(['bootstrap/cache/config.php']))->toBe(['tests/Feature/FirstInWorkerTest.php']);
    });

    it('watches the config and bootstrap files in the Laravel defaults', function (): void {
        expect(new Laravel()->defaults('/project', 'tests'))
            ->toHaveKey('config/**/*.php', ['tests'])
            ->toHaveKey('bootstrap/*.php', ['tests']);
    });
});

describe('custom watch patterns', function (): void {
    beforeEach(function (): void {
        $this->watchPatterns = new WatchPatterns;
        Container::getInstance()->add(WatchPatterns::class, $this->watchPatterns);

        $this->graph = new Graph(sys_get_temp_dir());
        $this->graph->link('tests/Unit/ScriptContentsTest.php', 'bin/deploy');
        $this->graph->link('tests/Feature/DeployTest.php', 'app/Deploy.php');
    });

    afterEach(function (): void {
        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
    });

    it('applies to a file the graph links to another test', function (): void {
        $this->watchPatterns->add(['bin/**' => 'tests/Feature/DeployTest.php']);

        expect($this->graph->affected(['bin/deploy']))
            ->toEqualCanonicalizing(['tests/Unit/ScriptContentsTest.php', 'tests/Feature/DeployTest.php']);
    });

    it('leaves the default patterns to files the graph does not know', function (): void {
        new ReflectionProperty(WatchPatterns::class, 'defaultPatterns')->setValue($this->watchPatterns, ['bin/**' => ['tests/Feature']]);

        expect($this->graph->affected(['bin/deploy']))->toBe(['tests/Unit/ScriptContentsTest.php']);
    });
});

describe('clearResults()', function (): void {
    it('drops the results of the fallback branch too', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->setResult('main', 'Tests\FooTest::it passes', 0, '', 0.1, 1);
        $graph->setResult('feature', 'Tests\BarTest::it passes', 0, '', 0.1, 1);

        $graph->clearResults();

        expect($graph->getResult('feature', 'Tests\FooTest::it passes'))->toBeNull()
            ->and($graph->getResult('feature', 'Tests\BarTest::it passes'))->toBeNull()
            ->and($graph->getResult('main', 'Tests\FooTest::it passes'))->toBeNull();
    });
});

describe('branch baseline over the fallback', function (): void {
    it('reads results written after an earlier read', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->setResult('main', 'Tests\FooTest::it passes', 0, '', 0.1, 1, 'tests/Feature/FooTest.php');
        $graph->setResult('main', 'Tests\BarTest::it passes', 0, '', 0.2, 1, 'tests/Feature/BarTest.php');
        $graph->setResult('feature', 'Tests\FooTest::it passes', 0, '', 0.3, 1, 'tests/Feature/FooTest.php');
        $graph->markBaselineComplete('feature');

        expect($graph->getTime('feature', 'Tests\FooTest::it passes', 'main'))->toBe(0.3)
            ->and($graph->getTime('feature', 'Tests\BarTest::it passes', 'main'))->toBe(0.2);

        $graph->setResult('feature', 'Tests\FooTest::it passes', 7, 'boom', 0.4, 1, 'tests/Feature/FooTest.php');
        $graph->setResult('main', 'Tests\BarTest::it passes', 0, '', 0.5, 1, 'tests/Feature/BarTest.php');

        expect($graph->getTime('feature', 'Tests\FooTest::it passes', 'main'))->toBe(0.4)
            ->and($graph->getResult('feature', 'Tests\FooTest::it passes', 'main')?->isFailure())->toBeTrue()
            ->and($graph->getTime('feature', 'Tests\BarTest::it passes', 'main'))->toBe(0.5);
    });
});

describe('pruneMissingBranches()', function (): void {
    it('keeps a branch whose name is a number', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->setRecordedAtSha('123', 'abc');
        $graph->setRecordedAtSha('gone', 'def');

        $graph->pruneMissingBranches(['123']);

        expect($graph->recordedAtSha('123'))->toBe('abc')
            ->and($graph->recordedAtSha('gone'))->toBeNull()
            ->and(Graph::branchesIn($graph->encode()))->toBe(['123']);
    });
});

describe('decode()', function (): void {
    it('keeps a file of the last run tree whose name is a number', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->setRecordedAtSha('master', 'abc');
        $graph->setLastRunTree('master', ['123' => 'hash']);

        $decoded = Graph::decode($graph->encode(), sys_get_temp_dir());

        expect($decoded?->lastRunTree('master'))->toBe([123 => 'hash']);
    });
});

describe('encode() and decode()', function (): void {
    it('round-trips paths that are not valid UTF-8', function (): void {
        $root = sys_get_temp_dir();
        $graph = new Graph($root);
        $graph->link("tests/caf\xe9Test.php", "app/caf\xe9.php");
        $graph->setLastRunTree('master', ["caf\xe9.txt" => 'hash']);
        $graph->setResult('master', "P\\Tests\\caf\xe9Test::__pest_evaluable_it_works", 0, "caf\xe9", 0.1, 1, "tests/caf\xe9Test.php");

        $decoded = Graph::decode($graph->encode(), $root);

        expect($decoded)->toBeInstanceOf(Graph::class)
            ->and($decoded->affected(["app/caf\xe9.php"]))->toBe(["tests/caf\xe9Test.php"])
            ->and($decoded->lastRunTree('master'))->toBe(["caf\xe9.txt" => 'hash'])
            ->and($decoded->getAssertions('master', "P\\Tests\\caf\xe9Test::__pest_evaluable_it_works"))->toBe(1)
            ->and($decoded->testFilesToRerun('master'))->toBeEmpty();
    });

    it('lists a branch whose name is not valid UTF-8', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->setRecordedAtSha("feature/caf\xe9", 'abc');

        expect(Graph::branchesIn($graph->encode()))->toBe(["feature/caf\xe9"]);
    });
});

describe('legacy schema', function (): void {
    it('reads a graph of the previous schema without unescaping its strings', function (): void {
        $root = sys_get_temp_dir();
        $id = 'P\\Tests\\FooTest::__pest_evaluable_it_skips';
        $legacy = json_encode([
            'schema' => 1,
            'baselines' => ['master' => [
                'sha' => null,
                'tree' => [],
                'results' => [$id => ['status' => 1, 'message' => "\0base64:b2xk", 'time' => 0.1]],
            ]],
        ], JSON_UNESCAPED_SLASHES);

        $graph = Graph::decode((string) $legacy, $root);

        expect($graph)->toBeInstanceOf(Graph::class)
            ->and($graph->getResult('master', $id)?->message())->toBe("\0base64:b2xk")
            ->and(Graph::decode($graph->encode(), $root)?->getResult('master', $id)?->message())->toBe("\0base64:b2xk");
    });

    it('rebuilds a graph of an unknown schema but still lists its branches', function (): void {
        expect(Graph::decode('{"schema":99}', sys_get_temp_dir()))->toBeNull()
            ->and(Graph::branchesIn('{"schema":99,"baselines":{"master":{}}}'))->toBe(['master']);
    });
});

describe('co-located frontend test files', function (): void {
    it('does not treat co-located frontend test files as Inertia page components', function (string $path): void {
        $graph = new Graph(sys_get_temp_dir());
        $component = new ReflectionMethod(Graph::class, 'componentForInertiaPage')->invoke($graph, $path);

        expect($component)->toBeNull();
    })->with([
        'page .test.ts' => ['resources/js/Pages/Dashboard.test.ts'],
        'page .spec.tsx' => ['resources/js/pages/Settings.spec.tsx'],
        'page under __tests__' => ['resources/js/Pages/__tests__/Dashboard.vue'],
    ]);

    it('does not warn about Vite resolution when a co-located frontend test file changes', function (): void {
        $root = rtrim(sys_get_temp_dir(), '/\\').'/pest-tia-js-test-'.bin2hex(random_bytes(4));
        $viewOutput = new ReflectionProperty(View::class, 'output');
        $previousOutput = $viewOutput->isInitialized() ? $viewOutput->getValue() : null;
        $output = new BufferedOutput;
        $obLevel = ob_get_level();

        try {
            mkdir($root.'/resources/js/lib', 0755, true);
            file_put_contents($root.'/resources/js/lib/sidebarBenefit.test.js', "export {}\n");

            $watchPatterns = new WatchPatterns;
            Container::getInstance()->add(WatchPatterns::class, $watchPatterns);

            $graph = new Graph($root);
            $graph->link('tests/Feature/DashboardTest.php', 'app/Http/Controllers/DashboardController.php');
            $graph->replaceTestInertiaComponents(['tests/Feature/DashboardTest.php' => ['Dashboard']]);

            View::renderUsing($output);

            $affected = $graph->affected(['resources/js/lib/sidebarBenefit.test.js']);
        } finally {
            while (ob_get_level() > $obLevel) {
                ob_end_clean();
            }

            if ($previousOutput instanceof OutputInterface) {
                View::renderUsing($previousOutput);
            }

            @unlink($root.'/resources/js/lib/sidebarBenefit.test.js');
            @rmdir($root.'/resources/js/lib');
            @rmdir($root.'/resources/js');
            @rmdir($root.'/resources');
            @rmdir($root);
            Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
        }

        expect($affected)->toBeEmpty()
            ->and($output->fetch())->toBeEmpty();
    });

    it('still selects tests when a frontend test file is explicitly recorded in jsFileToComponents', function (): void {
        $graph = new Graph(sys_get_temp_dir());
        $graph->link('tests/Feature/DashboardTest.php', 'app/Http/Controllers/DashboardController.php');
        $graph->replaceTestInertiaComponents(['tests/Feature/DashboardTest.php' => ['Dashboard']]);
        $graph->replaceJsFileToComponents(['resources/js/lib/shared.test.js' => ['Dashboard']]);

        expect($graph->affected(['resources/js/lib/shared.test.js']))->toBe(['tests/Feature/DashboardTest.php']);
    });
});
