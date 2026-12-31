<?php

declare(strict_types=1);

use Docuccino\Inference\PhpStan\Analysis\HeldValues;
use Docuccino\Inference\PhpStan\Analysis\ParameterUse;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * What `return $r;` may hand back, by the paths to it. Each value is printed as `value if guards`, `entry` for the
 * one held on entry, and the statements run on it since are counted after a `+`.
 */
function heldPaths(string $code): ?array
{
    $body = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php '.$code) ?? [];
    $read = null;
    foreach ((new NodeFinder)->findInstanceOf($body, Node\Stmt\Return_::class) as $return) {
        $read = $return->expr instanceof Node\Expr\Variable && $return->expr->name === 'r' ? $return->expr : $read;
    }
    assert($read instanceof Node\Expr\Variable);

    $print = new Standard;
    $held = HeldValues::at($read, array_values($body));

    return $held === null ? null : array_map(static function (array $path) use ($print): string {
        $guards = array_map(static fn (array $guard): string => ($guard[1] ? '' : '!').$print->prettyPrintExpr($guard[0]), $path['when']);
        // The statement holding the read is the last one listed.
        $ran = count($path['ran']) - 1;

        return ($path['value'] === null ? 'entry' : $print->prettyPrintExpr($path['value']))
            .($guards === [] ? '' : ' if '.implode(' & ', $guards))
            .($ran > 0 ? ' +'.$ran : '');
    }, $held);
}

it('lists each value a returned variable may hold, with the guards that choose it', function (string $code, ?array $expected): void {
    expect(heldPaths($code))->toBe($expected);
})->with([
    'never written' => ['f(); return $r;', null],
    'written once' => ['$r = 1; f(); return $r;', ['1 +1']],
    'written in one branch' => ['if ($a) { $r = 1; } return $r;', ['1 if $a', 'entry if !$a +1']],
    'written in every branch' => ['if ($a) { $r = 1; } elseif ($b) { $r = 2; } else { $r = 3; } return $r;', ['1 if $a', '2 if !$a & $b', '3 if !$a & !$b']],
    'written before and in a branch' => ['$r = 1; if ($a) { $r = 2; } return $r;', ['2 if $a', '1 if !$a +1']],
    'the last write of all' => ['if ($a) { $r = 1; } $r = 2; return $r;', ['2']],
    'a branch that returns' => ['if ($a) { $r = 1; return 0; } return $r;', ['entry if !$a +1']],
    'a branch that throws' => ['if ($a) { $r = 1; throw $e; } return $r;', ['entry if !$a +1']],
    'returned from the branch that writes it' => ['if ($a) { $r = 1; return $r; } return 0;', ['1 if $a']],
    'a ternary' => ['$r = $a ? 1 : $r; return $r;', ['1 if $a', 'entry if !$a +1']],
    'a fluent call on itself' => ['$r = $r->setStatusCode(500); return $r;', ['entry +1']],
    'any other call on itself' => ['$r = $r->wrap(); return $r;', ['$r->wrap()']],
    // Not followed: which write ran last is not a question a list of paths answers.
    'written in a loop' => ['foreach ($xs as $x) { $r = $x; } return $r;', null],
    'written in a switch' => ['switch ($a) { case 1: $r = 1; } return $r;', null],
    'written in a try' => ['try { $r = 1; } catch (E) {} return $r;', null],
    'written in a condition' => ['if ($r = f()) { g(); } return $r;', null],
    'written in the condition of an elseif' => ['if ($a) { $r = 1; } elseif ($r = f()) { g(); } return $r;', null],
    'written inside its own assignment' => ['$r = ($r = 2) + 1; return $r;', null],
    'a branch that neither reads nor writes it' => ['$r = 1; if ($a) { f(); } return $r;', ['1 +1']],
    'written with another assignment' => ['$r = $s = 1; $r = ($r = 2); return $r;', null],
    'taken by reference' => ['$r = 1; $f = function () use (&$r) {}; return $r;', null],
    'every local overwritten by name' => ['$r = 1; extract($xs); return $r;', null],
    'more paths than a document could tell apart' => [implode(' ', array_map(static fn (int $i): string => "if (\$c$i) { \$r = $i; }", range(1, 20))).' return $r;', null],
]);

it('follows no variable named at run time', function (): void {
    expect(HeldValues::at(new Node\Expr\Variable(new Node\Expr\Variable('name')), []))->toBeNull();
});

it('tells the paths on which what the variable holds may have been written to since', function (string $code, array $untouched): void {
    $body = array_values((new ParserFactory)->createForNewestSupportedVersion()->parse('<?php '.$code) ?? []);
    $read = $body[count($body) - 1]->expr;

    $along = array_map(static fn (array $path): bool => ParameterUse::untouchedAlong($path['ran'], $read, 'r', $body), HeldValues::at($read, $body) ?? []);
    expect($along)->toBe($untouched);
})->with([
    'nothing run since' => ['if ($a) { $r = f(); } return $r;', [true, true]],
    'something else run since' => ['if ($a) { $r = f(); } g($b); return $r;', [true, true]],
    'written to on every path' => ['if ($a) { $r = f(); } $r->mark(); return $r;', [false, false]],
    // Each path answers for itself.
    'written to where it was assigned' => ['if ($a) { $r = f(); $r->mark(); } return $r;', [false, true]],
    'written to where it was not' => ['if ($a) { $r = f(); } else { $r->mark(); } return $r;', [true, false]],
    'written to before it was assigned' => ['$r->mark(); $r = f(); return $r;', [true]],
]);
