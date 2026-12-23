<?php

declare(strict_types=1);

use Pest\Expectation;
use Pest\Plugins\Tia\Baselines\GitHubRemote;
use Pest\Plugins\Tia\BaselineSync;

arch()->preset()->php()->ignoring([
    Expectation::class,
    'debug_backtrace',
    'var_export',
    'xdebug_info',
    'xdebug_code_coverage_started',
    'xdebug_start_code_coverage',
    'xdebug_stop_code_coverage',
    'xdebug_get_code_coverage',
    'xdebug_set_filter',
]);

arch()->preset()->strict()->ignoring([
    BaselineSync::class,
    GitHubRemote::class,
    'usleep',
]);

arch()->preset()->security()->ignoring([
    'eval',
    'str_shuffle',
    'exec',
    'md5',
    'unserialize',
    'uniqid',
    'extract',
    'assert',
]);

arch('globals')
    ->expect(['dd', 'dump', 'ray', 'die', 'var_dump', 'sleep'])
    ->not->toBeUsed()
    ->ignoring(Expectation::class);
