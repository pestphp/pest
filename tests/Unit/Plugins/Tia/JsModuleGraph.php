<?php

declare(strict_types=1);

use Pest\Plugins\Tia\JsModuleGraph;
use Pest\Plugins\Tia\Storage;

function tiaJsModuleGraphCall(string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(JsModuleGraph::class, $method)->invoke(null, ...$arguments);
}

function tiaJsModuleGraphProject(): string
{
    $root = sys_get_temp_dir().'/pest-tia-js-module-graph-'.bin2hex(random_bytes(6));

    mkdir($root.'/resources/js/pages', 0755, true);
    file_put_contents($root.'/vite.config.ts', "export default {}\n");
    file_put_contents($root.'/resources/js/pages/Dashboard.vue', "<template>ok</template>\n");

    return $root;
}

function tiaJsModuleGraphRemove(string $path): void
{
    if (! is_dir($path)) {
        @unlink($path);

        return;
    }

    @chmod($path, 0755);

    $entries = @scandir($path);

    foreach ($entries === false ? [] : $entries as $entry) {
        if ($entry === '.') {
            continue;
        }
        if ($entry === '..') {
            continue;
        }
        tiaJsModuleGraphRemove($path.'/'.$entry);
    }

    @rmdir($path);
}

beforeEach(function (): void {
    $this->projectRoot = tiaJsModuleGraphProject();
});

afterEach(function (): void {
    Storage::purge($this->projectRoot);
    tiaJsModuleGraphRemove($this->projectRoot);
});

it('does not reuse a module graph cached before test files were excluded', function (): void {
    $fingerprint = tiaJsModuleGraphCall('fingerprint', $this->projectRoot);
    $graph = ['resources/js/testOnlyHelper.js' => ['Dashboard.spec']];
    tiaJsModuleGraphCall('writeCache', $this->projectRoot, $fingerprint, $graph);

    expect(JsModuleGraph::buildStrict($this->projectRoot))->toBe($graph);

    $path = tiaJsModuleGraphCall('cachePath', $this->projectRoot);
    file_put_contents($path, json_encode(['fingerprint' => $fingerprint, 'graph' => $graph]));

    expect(JsModuleGraph::buildStrict($this->projectRoot))->toBeNull();
});

it('accepts a page directory candidate only when every segment matches the casing on disk', function (string $candidate, bool $expected): void {
    expect(tiaJsModuleGraphCall('matchesDiskCasing', $this->projectRoot, $candidate))->toBe($expected);
})->with([
    'exact' => ['resources/js/pages', true],
    'wrong leaf' => ['resources/js/Pages', false],
    'wrong parent' => ['Resources/js/pages', false],
    'absent' => ['assets/js/pages', false],
]);

it('resolves the pages directory with the casing it has on disk', function (): void {
    $expected = $this->projectRoot
        .DIRECTORY_SEPARATOR.'resources'
        .DIRECTORY_SEPARATOR.'js'
        .DIRECTORY_SEPARATOR.'pages';

    expect(tiaJsModuleGraphCall('firstExistingPagesDir', $this->projectRoot))->toBe($expected);
});

it('fingerprints a project whose js tree holds a directory it cannot open', function (): void {
    $locked = $this->projectRoot.'/resources/js/locked';

    mkdir($locked, 0755, true);
    file_put_contents($locked.'/Secret.vue', "<template>ok</template>\n");
    chmod($locked, 0000);

    if (is_readable($locked)) {
        $this->markTestSkipped('the current user reads directories regardless of their mode.');
    }

    expect(tiaJsModuleGraphCall('fingerprint', $this->projectRoot))->toBeString();
});

it('does not treat frontend test files as Inertia pages when discovering the pages directory', function (): void {
    @unlink($this->projectRoot.'/resources/js/pages/Dashboard.vue');
    mkdir($this->projectRoot.'/resources/js/pages/__tests__', 0755, true);
    file_put_contents($this->projectRoot.'/resources/js/pages/Dashboard.test.ts', "export {}\n");
    file_put_contents($this->projectRoot.'/resources/js/pages/Settings.spec.js', "export {}\n");
    file_put_contents($this->projectRoot.'/resources/js/pages/__tests__/Helper.ts', "export {}\n");

    expect(tiaJsModuleGraphCall('firstExistingPagesDir', $this->projectRoot))->toBeNull();
});

it('classifies frontend test paths accurately across separators and lookalikes', function (string $path, bool $expected): void {
    expect(JsModuleGraph::isTestPath($path))->toBe($expected);
})->with([
    'co-located .test.js' => ['resources/js/lib/sidebarBenefit.test.js', true],
    'co-located .spec.tsx' => ['resources/js/components/Button.spec.tsx', true],
    'declaration test file' => ['resources/js/lib/types.test.d.ts', true],
    'snapshot test file' => ['resources/js/lib/widget.test.js.snap', true],
    '__tests__ directory' => ['resources/js/__tests__/helper.ts', true],
    'Windows .test.js' => ['resources\\js\\lib\\sidebarBenefit.test.js', true],
    'Windows __tests__' => ['resources\\js\\__tests__\\helper.ts', true],
    'test.js' => ['resources/js/test.js', false],
    'spec.ts' => ['resources/js/spec.ts', false],
    'Pages/Test.vue' => ['resources/js/Pages/Test.vue', false],
    'my__tests__ prefix' => ['resources/js/my__tests__/Page.vue', false],
    '__tests__extra suffix' => ['resources/js/__tests__extra/Page.vue', false],
    'dot-test directory' => ['resources/js/components/foo.test/bar.js', false],
    'bare __tests__ filename' => ['resources/js/__tests__', false],
]);
