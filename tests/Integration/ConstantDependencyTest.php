<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Integration;

use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * Fragment-cache soundness for a value written as a class constant: PHPStan folds it wherever it is read, so
 * the fragment has to go stale when any file the value was written in changes. Each controller names one
 * constant, so nothing else in its file can put the declaring file on the list.
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

it('goes stale when a file the value was written in changes', function (string $controller, string $method, array $files): void {
    /** @var list<string> $dependencies */
    $dependencies = FixtureRunner::analyze('app/Http/Controllers/'.$controller.'.php', 'App\\Http\\Controllers\\'.$controller, $method)['dependencyFiles'];

    foreach ($files as $file) {
        expect(fragmentAcrossDependencyEdit($dependencies, $file))->toBe(['warm' => true, 'staleAfterEdit' => true], $file);
    }
})->with([
    'a status behind a second constant' => ['ChainedStatusController', 'queued', ['app/Support/JobStatuses.php', 'app/Support/SentStatuses.php']],
    // PHP answers for the class using the trait, whose own file writes nothing of it.
    'a status behind a constant a trait writes' => ['TraitStatusController', 'refused', ['app/Support/NamesRefusals.php', 'app/Support/ExpiryStatuses.php']],
    'a status held in a local' => ['HeldStatusController', 'accepted', ['app/Support/SentStatuses.php']],
    // The class named writes nothing yet: a constant added to it is the one read from then on.
    'a status the class named inherits' => ['InheritedStatusController', 'lost', ['app/Support/VanStatuses.php', 'app/Support/CourierStatuses.php', 'app/Support/NamesLosses.php', 'app/Support/ExpiryStatuses.php']],
    'a status written as the value of a case' => ['CaseValueController', 'lapsed', ['app/Enums/ParcelState.php', 'app/Support/SentStatuses.php']],
    // `NamesWaits` writes nothing yet, and what is added to it wins over the interface it extends.
    'a status an interface gives, beside a class that cannot be loaded' => ['DepotStatusController', 'held', ['app/Support/DepotStatuses.php', 'app/Support/NamesWaits.php', 'app/Support/NamesPauses.php', 'app/Support/SentStatuses.php']],
    'a member of the body' => ['ConstantBodyController', 'show', ['app/Support/SentStatuses.php']],
])->group('fixture');

it('names only the files of the constants reached, not of every constant their files write', function (): void {
    // `NamesRefusals` is beside the constant this reads, and decides nothing here.
    /** @var list<string> $dependencies */
    $dependencies = FixtureRunner::analyze('app/Http/Controllers/ChainedStatusController.php', 'App\\Http\\Controllers\\ChainedStatusController', 'queued')['dependencyFiles'];

    expect(array_map(basename(...), $dependencies))->not->toContain('NamesRefusals.php', 'ExpiryStatuses.php');
})->group('fixture');

it('goes stale when a constant a callback names changes', function (): void {
    /** @var list<string> $dependencies */
    $dependencies = FixtureRunner::analyzeCallable('app/Http/Controllers/HeldStatusController.php', 'App\\Http\\Controllers\\HeldStatusController', 'accepted')['dependencyFiles'];

    expect(fragmentAcrossDependencyEdit($dependencies, 'app/Support/SentStatuses.php'))->toBe(['warm' => true, 'staleAfterEdit' => true]);
})->group('fixture');

it('goes stale when a constant a traced query names changes', function (): void {
    $trace = FixtureRunner::traceQbBounds(40, 4, 'app/Http/Controllers/ConstantSortController.php', 'App\\Http\\Controllers\\ConstantSortController', 'index');
    /** @var list<string> $dependencies */
    $dependencies = $trace['dependencyFiles'];

    expect(fragmentAcrossDependencyEdit($dependencies, 'app/Support/ListedColumns.php'))->toBe(['warm' => true, 'staleAfterEdit' => true]);
})->group('fixture');
