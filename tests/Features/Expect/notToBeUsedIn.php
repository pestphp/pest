<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use Tests\Fixtures\Arch\NotToUse\AlsoClean;
use Tests\Fixtures\Arch\NotToUse\Clean;
use Tests\Fixtures\Arch\NotToUse\Dependency;
use Tests\Fixtures\Arch\NotToUse\UsesDependency;

$violation = "Expecting 'Tests\\Fixtures\\Arch\\NotToUse\\…ndency' not to be used in 'Tests\\Fixtures\\Arch\\NotToUse\\UsesDependency'.";

test('single subject negation fails when the target uses the subject')
    ->throws(ExpectationFailedException::class, $violation)
    ->expect(Dependency::class)
    ->not->toBeUsedIn(UsesDependency::class);

test('single subject negation passes when the target does not use the subject')
    ->expect(Clean::class)
    ->not->toBeUsedIn(UsesDependency::class);

test('multi subject negation fails when the target uses the last subject')
    ->throws(ExpectationFailedException::class, $violation)
    ->expect([Clean::class, Dependency::class])
    ->not->toBeUsedIn(UsesDependency::class);

test('multi subject negation fails when the target uses the first subject')
    ->throws(ExpectationFailedException::class, $violation)
    ->expect([Dependency::class, Clean::class])
    ->not->toBeUsedIn(UsesDependency::class);

test('multi subject negation passes when the target uses no subject')
    ->expect([Clean::class, AlsoClean::class])
    ->not->toBeUsedIn(UsesDependency::class);

test('multi subject negation fails when any listed target uses any subject')
    ->throws(ExpectationFailedException::class, $violation)
    ->expect([Clean::class, Dependency::class])
    ->not->toBeUsedIn([AlsoClean::class, UsesDependency::class]);

test('multi subject negation passes when the violating target is ignored')
    ->expect([Clean::class, Dependency::class])
    ->not->toBeUsedIn(UsesDependency::class)
    ->ignoring(UsesDependency::class);

test('multi subject negation fails when an unrelated target is ignored')
    ->throws(ExpectationFailedException::class, $violation)
    ->expect([Clean::class, Dependency::class])
    ->not->toBeUsedIn(UsesDependency::class)
    ->ignoring(AlsoClean::class);

test('positive to be used in still fails when the target skips one subject')
    ->throws(ExpectationFailedException::class)
    ->expect([Dependency::class, Clean::class])
    ->toBeUsedIn(UsesDependency::class);
