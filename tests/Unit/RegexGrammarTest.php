<?php

declare(strict_types=1);

use Docuccino\Core\Pipeline\BuildWorkers;
use Docuccino\Core\Support\AtomicFile;
use Docuccino\Inference\PhpStan\Runtime\RegexGrammar;
use Docuccino\Inference\PhpStan\Tests\Support\PharReads;
use Docuccino\Inference\PhpStan\Tests\Support\RealScope;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Type\VerbosityLevel;

/** What PHPStan makes of `$m` once `$pattern` has matched. */
function matchedBy(string $pattern): string
{
    return RealScope::returned(
        'function matched(string $s): array { if (preg_match(\''.$pattern.'\', $s, $m) === 1) { return $m; } throw new \Exception; }',
        static fn (Expr $expr, Scope $scope): string => $scope->getType($expr)->describe(VerbosityLevel::precise()),
    )[0];
}

beforeEach(function (): void {
    $this->out = temporaryDirectory('regex-grammar');

    if (! BuildWorkers::forkable()) {
        $this->markTestSkipped('Forking needs the pcntl and posix extensions.');
    }
});

afterEach(function (): void {
    removeTemporaryDirectory($this->out ?? null);
});

it('leaves no file of the phar open, and patterns are read as before', function (): void {
    RegexGrammar::load(RealScope::container());

    expect(matchedBy('/(?<year>\d+)-(b|c)/'))->toBe("array{0: non-falsy-string, year: numeric-string, 1: numeric-string, 2: 'b'|'c'}")
        ->and(PharReads::open())->toBe([]);
});

it('lets workers read the phar at once, and patterns of their own, after the build has met one', function (): void {
    matchedBy('/(met|before)-the-fork/');
    RegexGrammar::load(RealScope::container());

    $files = PharReads::files();
    $truth = PharReads::sums($files);
    $out = $this->out;
    $build = (string) getmypid();

    (new BuildWorkers(static fn (): int => 8))->run(8, array_map(static fn (int $unit): array => [$unit], range(0, 7)), static function (int $unit) use ($files, $truth, $out): void {
        mt_srand($unit);
        shuffle($files);
        $wrong = array_keys(array_diff_assoc(PharReads::sums($files), $truth));
        AtomicFile::write($out.'/'.$unit, json_encode([getmypid(), $wrong, matchedBy('/(in|worker)-'.$unit.'/')], JSON_THROW_ON_ERROR));
    });

    $answers = array_map(static fn (int $unit): mixed => json_decode((string) @file_get_contents($out.'/'.$unit), true), range(0, 7));

    expect(array_filter($answers))->toHaveCount(8);
    foreach ($answers as $unit => [$pid, $wrong, $matched]) {
        expect((string) $pid)->not->toBe($build)
            ->and($wrong)->toBe([])
            ->and($matched)->toBe("array{non-falsy-string, 'in'|'worker'}");
    }
});
