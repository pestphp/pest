<?php

declare(strict_types=1);

use Pest\Plugins\Tia\Configuration;
use Pest\Plugins\Tia\ReadCapture;
use Pest\Plugins\Tia\Recorder;
use Pest\Plugins\Tia\WatchPatterns;
use Pest\Support\Container;
use Tests\Fixtures\Tia\CallForwardingFileWrapper;
use Tests\Fixtures\Tia\LoggingFileWrapper;
use Tests\Fixtures\Tia\ThrowingStatFileWrapper;

/**
 * @return array<int, string>
 */
function tiaReadCaptureLinks(Closure $callback): array
{
    $recorder = new Recorder;
    $recorder->activateLinkTracking();

    $recorder->beginTest('Some\Missing\TestClass', 'it reads', '/project/tests/Feature/ReadsTest.php');

    try {
        $callback();
    } finally {
        $recorder->endTest();
    }

    return $recorder->perTestFiles()['/project/tests/Feature/ReadsTest.php'] ?? [];
}

function tiaReadCaptureWrapperType(): string
{
    $handle = fopen(__FILE__, 'rb');

    if ($handle === false) {
        throw new RuntimeException(sprintf('Unable to open [%s].', __FILE__));
    }

    try {
        return (string) stream_get_meta_data($handle)['wrapper_type'];
    } finally {
        fclose($handle);
    }
}

function tiaReadCaptureWrapperClass(): ?string
{
    $handle = fopen(__FILE__, 'rb');

    if ($handle === false) {
        throw new RuntimeException(sprintf('Unable to open [%s].', __FILE__));
    }

    try {
        $wrapper = stream_get_meta_data($handle)['wrapper_data'] ?? null;

        return is_object($wrapper) ? $wrapper::class : null;
    } finally {
        fclose($handle);
    }
}

describe('reads', function (): void {
    it('links a project file the test reads', function (Closure $read): void {
        $source = (string) realpath(dirname(__DIR__, 4).'/src/Plugins/Tia/ReadCapture.php');

        expect(tiaReadCaptureLinks(fn () => $read($source)))->toBe([$source]);
    })->with([
        'file_get_contents' => fn (string $path): string|false => file_get_contents($path),
        'file' => fn (string $path): array|false => file($path),
        'fopen' => fn (string $path): bool => fclose(fopen($path, 'rb')),
        'SplFileObject' => fn (string $path): string|false => new SplFileObject($path)->fgets(),
    ]);

    it('does not link a file the test only writes', function (): void {
        $path = __DIR__.'/read-capture-'.bin2hex(random_bytes(8)).'.txt';

        try {
            expect(tiaReadCaptureLinks(fn (): int|false => file_put_contents($path, 'written')))->toBeEmpty();
        } finally {
            @unlink($path);
        }
    });

    it('does not link a file the test includes', function (): void {
        $path = __DIR__.'/read-capture-'.bin2hex(random_bytes(8)).'.php';
        file_put_contents($path, "<?php\n\nreturn 1;\n");

        try {
            expect(tiaReadCaptureLinks(fn (): mixed => require $path))->toBeEmpty();
        } finally {
            @unlink($path);
        }
    });

    it('does not link a file outside the project', function (): void {
        $path = (string) tempnam(sys_get_temp_dir(), 'pest_');
        file_put_contents($path, 'outside');

        try {
            expect(tiaReadCaptureLinks(fn (): string|false => file_get_contents($path)))->toBeEmpty();
        } finally {
            @unlink($path);
        }
    });

    it('does not link a directory the test lists', function (): void {
        expect(tiaReadCaptureLinks(fn (): array|false => scandir(__DIR__)))->toBeEmpty();
    });

    it('records nothing while inactive', function (): void {
        $recorder = new Recorder;

        $recorder->beginTest('Some\Missing\TestClass', 'it reads', '/project/tests/Feature/ReadsTest.php');
        $wrapperType = tiaReadCaptureWrapperType();
        $recorder->endTest();

        expect($wrapperType)->toBe('plainfile')
            ->and($recorder->perTestFiles())->toBeEmpty();
    });
});

describe('the file wrapper', function (): void {
    it('is replaced while a test records and restored after it', function (): void {
        $during = '';

        tiaReadCaptureLinks(function () use (&$during): void {
            $during = tiaReadCaptureWrapperType();
        });

        expect($during)->toBe('user-space')
            ->and(tiaReadCaptureWrapperType())->toBe('plainfile');
    });

    it('is restored when the recorder resets', function (): void {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest('Some\Missing\TestClass', 'it reads', '/project/tests/Feature/ReadsTest.php');
        $recorder->reset();

        expect(tiaReadCaptureWrapperType())->toBe('plainfile');
    });

    it('passes filesystem operations through while a test records', function (): void {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        $results = [];

        tiaReadCaptureLinks(function () use ($directory, &$results): void {
            $results['mkdir'] = mkdir($directory.'/nested', 0755, true);
            $results['write'] = file_put_contents($directory.'/nested/a.txt', 'abc');
            $results['rename'] = rename($directory.'/nested/a.txt', $directory.'/nested/b.txt');
            $results['touch'] = touch($directory.'/nested/b.txt', 1_000_000_000, 1_000_000_000);
            $results['mtime'] = filemtime($directory.'/nested/b.txt');
            $results['chmod'] = chmod($directory.'/nested/b.txt', 0644);
            $results['exists'] = file_exists($directory.'/nested/b.txt');
            $results['scandir'] = array_values(array_diff((array) scandir($directory.'/nested'), ['.', '..']));

            $handle = fopen($directory.'/nested/b.txt', 'r+b');
            assert(is_resource($handle));
            $results['lock'] = flock($handle, LOCK_EX);
            $results['seek'] = fseek($handle, 1);
            $results['read'] = fread($handle, 2);
            $results['truncate'] = ftruncate($handle, 1);
            $results['size'] = fstat($handle)['size'] ?? null;
            $results['unlock'] = flock($handle, LOCK_UN);
            fclose($handle);

            $results['unlink'] = unlink($directory.'/nested/b.txt');
            $results['rmdir'] = rmdir($directory.'/nested') && rmdir($directory);
        });

        expect($results)->toBe([
            'mkdir' => true,
            'write' => 3,
            'rename' => true,
            'touch' => true,
            'mtime' => 1_000_000_000,
            'chmod' => true,
            'exists' => true,
            'scandir' => ['b.txt'],
            'lock' => true,
            'seek' => 0,
            'read' => 'bc',
            'truncate' => true,
            'size' => 1,
            'unlock' => true,
            'unlink' => true,
            'rmdir' => true,
        ]);
    });

    it('writes with LOCK_EX while a test records', function (): void {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-lock-'.bin2hex(random_bytes(8));

        try {
            tiaReadCaptureLinks(function () use ($path, &$written): void {
                $written = file_put_contents($path, 'locked', LOCK_EX);
            });

            expect($written)->toBe(6)
                ->and(file_get_contents($path))->toBe('locked');
        } finally {
            @unlink($path);
        }
    });

    it('hands files to a subprocess while a test records', function (): void {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        mkdir($directory);

        file_put_contents($directory.'/input.txt', 'from the input');
        file_put_contents($directory.'/errors.txt', 'kept, ');

        $exitCode = null;

        try {
            tiaReadCaptureLinks(function () use ($directory, &$exitCode): void {
                $process = proc_open(
                    [PHP_BINARY, '-r', 'fwrite(STDOUT, stream_get_contents(STDIN)); fwrite(STDERR, "appended"); exit(3);'],
                    [
                        ['file', $directory.'/input.txt', 'r'],
                        ['file', $directory.'/output.txt', 'w'],
                        ['file', $directory.'/errors.txt', 'a'],
                    ],
                    $pipes,
                );

                $exitCode = is_resource($process) ? proc_close($process) : null;
            });

            expect($exitCode)->toBe(3)
                ->and(file_get_contents($directory.'/output.txt'))->toBe('from the input')
                ->and(file_get_contents($directory.'/errors.txt'))->toBe('kept, appended');
        } finally {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    });

    it('keeps files opened after a subprocess usable while a test records', function (): void {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        mkdir($directory);

        $contents = [];
        $handles = [];

        try {
            tiaReadCaptureLinks(function () use ($directory, &$handles): void {
                foreach (range(1, 3) as $i) {
                    $process = proc_open([PHP_BINARY, '-r', ''], [1 => ['file', $directory.'/output.txt', 'w']], $pipes);
                    assert(is_resource($process));

                    $handle = fopen($directory.'/'.$i.'.txt', 'w+b');
                    assert(is_resource($handle));

                    proc_close($process);

                    $handles[$i] = $handle;
                }
            });

            foreach ($handles as $i => $handle) {
                fwrite($handle, (string) $i);
                rewind($handle);
                $contents[] = fread($handle, 8);
                fclose($handle);
            }
        } finally {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }

        expect($contents)->toBe(['1', '2', '3']);
    });

    it('releases the files handed to a subprocess while a test records', function (): void {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        $open = [];

        tiaReadCaptureLinks(function () use ($path, &$open): void {
            foreach (range(1, 5) as $ignored) {
                $process = proc_open([PHP_BINARY, '-r', ''], [1 => ['file', $path, 'w'], 2 => ['file', $path, 'a']], $pipes);
                assert(is_resource($process));
                proc_close($process);

                $open[] = [
                    'descriptors' => count(glob('/dev/fd/*') ?: []),
                    'streams' => count(get_resources('stream')),
                ];
            }
        });

        $streams = count(get_resources('stream'));

        unlink($path);

        expect($open[4])->toBe($open[0])
            ->and($streams)->toBeLessThan($open[4]['streams']);
    });

    it('closes every other file while a test records', function (Closure $use): void {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        $before = 0;
        $after = 0;

        tiaReadCaptureLinks(function () use ($use, $path, &$before, &$after): void {
            $before = count(get_resources('stream'));

            $use($path);

            $after = count(get_resources('stream'));
        });

        unlink($path);

        expect($after)->toBe($before);
    })->with([
        'passed to proc_open() as a resource' => function (string $path): void {
            $handle = fopen($path, 'w+b');
            assert(is_resource($handle));

            $process = proc_open([PHP_BINARY, '-r', 'echo 1;'], [1 => $handle], $pipes);
            assert(is_resource($process));
            proc_close($process);
            fclose($handle);
        },
        'opened by gzopen()' => function (string $path): void {
            $handle = gzopen($path, 'wb');
            assert(is_resource($handle));

            gzwrite($handle, 'compressed');
            gzclose($handle);
        },
    ]);

    it('reports a missing path to the error handler as plain PHP does while a test records', function (): void {
        $missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-missing-'.bin2hex(random_bytes(8));
        $warnings = [];
        $results = [];

        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            tiaReadCaptureLinks(function () use ($missing, &$warnings, &$results): void {
                clearstatcache();

                $results['quiet'] = [file_exists($missing), is_file($missing), is_dir($missing), is_link($missing)];
                $results['warnings after quiet probes'] = count($warnings);

                $results['stat'] = stat($missing);
                $results['warnings after stat'] = count($warnings);
            });
        } finally {
            restore_error_handler();
        }

        expect($results)->toBe([
            'quiet' => [false, false, false, false],
            'warnings after quiet probes' => 0,
            'stat' => false,
            'warnings after stat' => 1,
        ]);
    });

    it('reports why an include failed as plain PHP does while a test records', function (): void {
        $missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-missing-'.bin2hex(random_bytes(8)).'.php';
        $results = [];
        $errorReporting = error_reporting(E_ALL);

        set_error_handler(function (int $level, string $message, string $file, int $line): bool {
            if ((error_reporting() & $level) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });

        try {
            tiaReadCaptureLinks(function () use ($missing, &$results): void {
                try {
                    include $missing;
                } catch (ErrorException $exception) {
                    $results['include'] = str_contains($exception->getMessage(), 'No such file or directory');
                }

                $results['silenced include'] = @include $missing;
            });
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
        }

        expect($results)->toBe([
            'include' => true,
            'silenced include' => false,
        ]);
    });

    it('keeps no memory for each filesystem call while a test records', function (): void {
        $growth = 0;

        tiaReadCaptureLinks(function () use (&$growth): void {
            fclose(fopen(__FILE__, 'rb'));

            $before = memory_get_usage();

            for ($i = 0; $i < 10_000; $i++) {
                fclose(fopen(__FILE__, 'rb'));
            }

            $growth = memory_get_usage() - $before;
        });

        expect($growth)->toBeLessThan(100_000);
    });

    it('keeps no memory for each test it records', function (): void {
        tiaReadCaptureLinks(fn (): bool => true);

        $before = memory_get_usage();

        for ($i = 0; $i < 5_000; $i++) {
            tiaReadCaptureLinks(fn (): bool => true);
        }

        expect(memory_get_usage() - $before)->toBeLessThan(100_000);
    });

    it('is restored quietly when the test already restored it', function (): void {
        $errors = [];

        set_error_handler(function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            tiaReadCaptureLinks(fn (): bool => stream_wrapper_restore('file'));
        } finally {
            restore_error_handler();
        }

        expect($errors)->toBeEmpty()
            ->and(tiaReadCaptureWrapperType())->toBe('plainfile');
    });

    it('is restored quietly when the test unregistered it', function (): void {
        $errors = [];

        set_error_handler(function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            tiaReadCaptureLinks(fn (): bool => stream_wrapper_unregister('file'));
        } finally {
            restore_error_handler();

            if (! in_array('file', stream_get_wrappers(), true)) {
                stream_wrapper_restore('file');
            }
        }

        expect($errors)->toBeEmpty()
            ->and(tiaReadCaptureWrapperType())->toBe('plainfile');
    });

    it('reports symlinks as links while a test records', function (bool $targetExists, bool $expectedExists): void {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        mkdir($directory);

        $target = $directory.'/target.txt';
        $link = $directory.'/link.txt';

        if ($targetExists) {
            file_put_contents($target, 'abc');
        }

        symlink($target, $link);

        $results = [];

        try {
            tiaReadCaptureLinks(function () use ($link, &$results): void {
                clearstatcache();

                $results['is_link'] = is_link($link);
                $results['exists'] = file_exists($link);
                $results['lstat'] = lstat($link) !== false;
                $results['filetype'] = filetype($link);
            });
        } finally {
            unlink($link);

            if ($targetExists) {
                unlink($target);
            }

            rmdir($directory);
        }

        expect($results)->toBe([
            'is_link' => true,
            'exists' => $expectedExists,
            'lstat' => true,
            'filetype' => 'link',
        ]);
    })->with([
        'a link to an existing file' => [true, true],
        'a dangling link' => [false, false],
    ])->skipOnWindows();

    it('answers SplFileInfo probes as plain PHP does while a test records', function (bool $dangling): void {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));
        mkdir($directory);

        $path = $directory.'/entry.txt';

        if ($dangling) {
            symlink($directory.'/missing.txt', $path);
        }

        $probe = function () use ($path): array {
            clearstatcache();

            $file = new SplFileInfo($path);
            $results = ['isDir' => $file->isDir(), 'isFile' => $file->isFile(), 'isLink' => $file->isLink()];

            try {
                $results['getMTime'] = $file->getMTime();
            } catch (RuntimeException $exception) {
                $results['getMTime'] = $exception::class.': '.$exception->getMessage();
            }

            return $results;
        };

        $captured = [];

        try {
            $plain = $probe();

            tiaReadCaptureLinks(function () use ($probe, &$captured): void {
                $captured = $probe();
            });
        } finally {
            if ($dangling) {
                unlink($path);
            }

            rmdir($directory);
        }

        expect($plain['isDir'])->toBeFalse()
            ->and($captured)->toBe($plain);
    })->with([
        'a dangling link' => [true],
        'a missing path' => [false],
    ])->skipOnWindows();
});

describe('a wrapper already registered for file://', function (): void {
    beforeEach(function (): void {
        LoggingFileWrapper::enable();
    });

    afterEach(function (): void {
        LoggingFileWrapper::disable();
    });

    it('opens reads through it and still links them', function (): void {
        $source = (string) realpath(dirname(__DIR__, 4).'/src/Plugins/Tia/ReadCapture.php');

        expect(tiaReadCaptureLinks(fn (): string|false => file_get_contents($source)))->toBe([$source])
            ->and(array_column(LoggingFileWrapper::$opened, 'path'))->toContain($source);
    });

    it('keeps the include flag for the files a test includes', function (): void {
        $path = __DIR__.'/read-capture-'.bin2hex(random_bytes(8)).'.php';
        file_put_contents($path, "<?php\n\nreturn 1;\n");

        try {
            $links = tiaReadCaptureLinks(fn (): mixed => require $path);
        } finally {
            @unlink($path);
        }

        $includes = array_filter(
            LoggingFileWrapper::$opened,
            fn (array $open): bool => $open['including'] && basename($open['path']) === basename($path),
        );

        expect($links)->toBeEmpty()
            ->and($includes)->not->toBeEmpty();
    });

    it('hands files to a subprocess', function (): void {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-read-capture-'.bin2hex(random_bytes(8));

        tiaReadCaptureLinks(function () use ($path): void {
            $process = proc_open([PHP_BINARY, '-r', 'echo "written";'], [1 => ['file', $path, 'w']], $pipes);
            assert(is_resource($process));
            proc_close($process);
        });

        $contents = file_get_contents($path);
        unlink($path);

        expect($contents)->toBe('written');
    });

    it('is registered again after the test', function (): void {
        $during = null;

        tiaReadCaptureLinks(function () use (&$during): void {
            $during = tiaReadCaptureWrapperClass();
        });

        expect($during)->toBe(ReadCapture::class)
            ->and(tiaReadCaptureWrapperClass())->toBe(LoggingFileWrapper::class);
    });
});

describe('a __call wrapper already registered for file://', function (): void {
    beforeEach(function (): void {
        CallForwardingFileWrapper::enable();
    });

    afterEach(function (): void {
        CallForwardingFileWrapper::disable();
    });

    it('passes reads, includes and directory listings through it', function (): void {
        $source = (string) realpath(dirname(__DIR__, 4).'/src/Plugins/Tia/ReadCapture.php');
        $path = __DIR__.'/read-capture-'.bin2hex(random_bytes(8)).'.php';
        file_put_contents($path, "<?php\n\nreturn 1;\n");

        $results = [];

        try {
            $links = tiaReadCaptureLinks(function () use ($source, $path, &$results): void {
                $results['read'] = file_get_contents($source) !== '';
                $results['include'] = require $path;
                $results['scandir'] = in_array(basename($path), (array) scandir(__DIR__), true);
            });
        } finally {
            @unlink($path);
        }

        expect($results)->toBe([
            'read' => true,
            'include' => 1,
            'scandir' => true,
        ])->and($links)->toBe([$source]);
    });
});

describe('a wrapper already registered for file:// that throws from url_stat', function (): void {
    beforeEach(function (): void {
        ThrowingStatFileWrapper::enable();
    });

    afterEach(function (): void {
        ThrowingStatFileWrapper::disable();
    });

    it('lets its exception through while a test records', function (): void {
        $probe = function (): array {
            $results = [];

            foreach ([
                'file_exists' => fn (): bool => file_exists(ThrowingStatFileWrapper::BLOCKED),
                'is_link' => fn (): bool => is_link(ThrowingStatFileWrapper::BLOCKED),
                'stat' => fn (): array|false => stat(ThrowingStatFileWrapper::BLOCKED),
                'SplFileInfo::isDir' => fn (): bool => new SplFileInfo(ThrowingStatFileWrapper::BLOCKED)->isDir(),
            ] as $name => $call) {
                clearstatcache();

                try {
                    $results[$name] = $call();
                } catch (RuntimeException $exception) {
                    $results[$name] = $exception::class.': '.$exception->getMessage();
                }
            }

            return $results;
        };

        $plain = $probe();
        $captured = [];

        tiaReadCaptureLinks(function () use ($probe, &$captured): void {
            $captured = $probe();
        });

        expect($plain['file_exists'])->toBe('RuntimeException: Blocked by the wrapper.')
            ->and($captured)->toBe($plain);
    });
});

describe('withoutReadCapture()', function (): void {
    beforeEach(function (): void {
        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);

        $this->excluded = (string) realpath(dirname(__DIR__, 4).'/src/Plugins/Tia/ReadCapture.php');
        $this->kept = (string) realpath(dirname(__DIR__, 4).'/src/Plugins/Tia/Recorder.php');
    });

    afterEach(function (): void {
        Container::getInstance()->add(WatchPatterns::class, new WatchPatterns);
    });

    it('does not link a file matching an excluded glob', function (): void {
        (new Configuration)->withoutReadCapture(['src/Plugins/Tia/Read*.php']);

        expect(tiaReadCaptureLinks(fn (): string|false => file_get_contents($this->excluded)))->toBeEmpty();
    });

    it('still links a file outside the excluded globs', function (): void {
        (new Configuration)->withoutReadCapture(['src/Plugins/Tia/Read*.php']);

        $links = tiaReadCaptureLinks(function (): void {
            file_get_contents($this->excluded);
            file_get_contents($this->kept);
        });

        expect($links)->toBe([$this->kept]);
    });

    it('keeps the file wrapper registered while globs are excluded', function (): void {
        (new Configuration)->withoutReadCapture(['src/Plugins/Tia/Read*.php']);

        $during = '';

        tiaReadCaptureLinks(function () use (&$during): void {
            $during = tiaReadCaptureWrapperType();
        });

        expect($during)->toBe('user-space');
    });

    it('links every read when the list of globs is empty', function (): void {
        (new Configuration)->withoutReadCapture([]);

        expect(tiaReadCaptureLinks(fn (): string|false => file_get_contents($this->excluded)))->toBe([$this->excluded]);
    });

    it('registers no wrapper and links no read when called without globs', function (): void {
        (new Configuration)->withoutReadCapture();

        $during = '';

        $links = tiaReadCaptureLinks(function () use (&$during): void {
            $during = tiaReadCaptureWrapperType();
            file_get_contents($this->kept);
        });

        expect($during)->toBe('plainfile')
            ->and($links)->toBeEmpty()
            ->and(tiaReadCaptureWrapperType())->toBe('plainfile');
    });

    it('keeps the explicit links when called without globs', function (): void {
        (new Configuration)->withoutReadCapture();

        $recorder = new Recorder;
        $recorder->activateLinkTracking();

        $recorder->beginTest('Some\Missing\TestClass', 'it links', '/project/tests/Feature/LinksTest.php');
        $recorder->linkSource('/project/resources/views/welcome.blade.php');
        $recorder->endTest();

        expect($recorder->perTestFiles())
            ->toBe(['/project/tests/Feature/LinksTest.php' => ['/project/resources/views/welcome.blade.php']]);
    });

    it('leaves a wrapper already registered for file:// untouched when called without globs', function (): void {
        (new Configuration)->withoutReadCapture();

        LoggingFileWrapper::enable();

        try {
            $during = null;

            $links = tiaReadCaptureLinks(function () use (&$during): void {
                $during = tiaReadCaptureWrapperClass();
                file_get_contents($this->kept);
            });
        } finally {
            LoggingFileWrapper::disable();
        }

        expect($during)->toBe(LoggingFileWrapper::class)
            ->and($links)->toBeEmpty();
    });
});
