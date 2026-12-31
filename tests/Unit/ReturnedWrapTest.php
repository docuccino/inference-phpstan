<?php

declare(strict_types=1);

use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Analysis\ReturnedWrap;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\OwnWrapProbeData;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\VendorConcernProbeData;
use Docuccino\Inference\PhpStan\Tests\Support\RealScope;
use Docuccino\Inference\PhpStan\Translation\TypeTranslator;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use Spatie\LaravelData\Concerns\AppendableData;
use Spatie\LaravelData\Support\Wrapping\Wrap;

/*
 * What is written on a Data object where it is returned, over the installed laravel-data's own methods.
 * `withResponseStatus()` came with a later release than the lockfile's: the fixture group holds it.
 */

/** @return array{list<DType>, list<string>} what the returned expression adds to its type, and the files it was read from */
function returnedWrap(string $returned): array
{
    $code = 'use Docuccino\\Inference\\PhpStan\\Tests\\Support\\Fixtures\\{OwnWrapProbeData, VendorConcernProbeData};'
        .'/** @param array{a?: string} $perhaps */ function row(VendorConcernProbeData $data, OwnWrapProbeData $own, string $any, bool $flag, array $list, array $perhaps) { return '.$returned.'; }';

    return RealScope::returned($code, static function (Node\Expr $expr, Scope $scope): array {
        $read = [];
        $type = ReturnedWrap::sentAs(new ClassT(VendorConcernProbeData::class), $expr, $scope, static function (string $file) use (&$read): void {
            $read[] = basename($file);
        }, (new TypeTranslator)->translate(...));

        return [$type->typeArgs, $read];
    })[0];
}

it('reads the wrap the last call to write one gives', function (string $returned, LiteralT|NullT|null $key): void {
    $wraps = array_filter(returnedWrap($returned)[0], static fn (DType $adds): bool => $adds instanceof ClassT && $adds->fqcn === Wrap::class);
    expect(array_values($wraps))->toEqual($key === null ? [] : [new ClassT(Wrap::class, [$key])]);
})->with([
    'none written' => ['$data', null],
    'a key' => ['$data->wrap("probe")', new LiteralT('probe')],
    'none wanted' => ['$data->withoutWrapping()', new NullT],
    'a key after none' => ['$data->withoutWrapping()->wrap("probe")', new LiteralT('probe')],
    'none after a key' => ['$data->wrap("probe")->withoutWrapping()', new NullT],
    // These hand the object back with its wrap as it was.
    'a key, then fewer members' => ['$data->wrap("probe")->except("id")', new LiteralT('probe')],
    'a key, then more members' => ['$data->wrap("probe")->additional(["a" => 1])->include("id")', new LiteralT('probe')],
    // Anything else says nothing, rather than the key of an earlier call.
    'a key nobody can read' => ['$data->wrap("first")->wrap($any)', null],
    'one of two keys' => ['$data->wrap($flag ? "a" : "b")', null],
    'a key spread in' => ['$data->wrap(...$list)', null],
    'a wrap() of its own' => ['$own->wrap("probe")', null],
    'a method of its own after the key' => ['$own->withoutWrapping()->touched()', null],
    'a method nobody knows after the key' => ['$data->wrap("probe")->nowhere()', null],
    'a method chosen at run time' => ['$data->wrap("probe")->{$any}()', null],
    'the method itself' => ['$data->wrap(...)', null],
    'a choice of two' => ['$flag ? $data->wrap("a") : $data', null],
]);

it('names the file a key written as a constant is declared in', function (): void {
    [$adds, $read] = returnedWrap('$data->wrap(OwnWrapProbeData::KEY)');

    expect($adds)->toEqual([new ClassT(Wrap::class, [new LiteralT(OwnWrapProbeData::KEY)])])
        ->and($read)->toContain('OwnWrapProbeData.php');
});

it('reads the members additional() puts beside the object\'s own', function (string $returned, array $members): void {
    $added = [];
    foreach (returnedWrap($returned)[0] as $adds) {
        if ($adds instanceof ClassT && $adds->fqcn === AppendableData::class) {
            $added = array_column($adds->typeArgs[0]->fields, null, 'key');
        }
    }

    expect($added)->toEqual(array_column($members, null, 'key'))
        // In the order they are sent.
        ->and(array_keys($added))->toBe(array_column($members, 'key'));
})->with([
    'members' => ['$data->additional(["a" => 1, "b" => $any])', [new ArrayShapeField('a', new LiteralT(1)), new ArrayShapeField('b', ScalarT::string())]],
    'beside a wrap' => ['$data->additional(["a" => 1])->wrap("probe")', [new ArrayShapeField('a', new LiteralT(1))]],
    'the later of two' => ['$data->additional(["a" => 1])->additional(["a" => 2])', [new ArrayShapeField('a', new LiteralT(2))]],
    'the later of two, where it is there' => [
        '$data->additional(["a" => 1])->additional($perhaps)',
        [new ArrayShapeField('a', UnionT::of([ScalarT::string(), new LiteralT(1)]))],
    ],
    // laravel-data merges what each call gives, where a JsonResource keeps the last call's alone.
    'two calls' => ['$data->additional(["b" => 1, "a" => 2])->additional(["c" => 3, "b" => 4])', [new ArrayShapeField('b', new LiteralT(4)), new ArrayShapeField('a', new LiteralT(2)), new ArrayShapeField('c', new LiteralT(3))]],
    'given again on one path' => ['$data->additional(["a" => 1])->additional($flag ? ["a" => 2] : [])', [new ArrayShapeField('a', UnionT::of([new LiteralT(1), new LiteralT(2)]))]],
    'given again on every path' => ['$data->additional(["a" => 1])->additional($flag ? ["a" => 2] : ["a" => 3])', [new ArrayShapeField('a', UnionT::of([new LiteralT(2), new LiteralT(3)]))]],
    'given on one path only' => ['$data->additional($flag ? ["a" => 2] : [])', [new ArrayShapeField('a', new LiteralT(2), true)]],
    'one of two members' => ['$data->additional($flag ? ["a" => 1] : ["b" => 2])', [new ArrayShapeField('a', new LiteralT(1), true), new ArrayShapeField('b', new LiteralT(2), true)]],
    'given on one path, then on every' => ['$data->additional($flag ? ["a" => 2] : [])->additional(["a" => 3])', [new ArrayShapeField('a', new LiteralT(3))]],
    'maybe given again by a call nobody can read' => ['$data->additional(["a" => 1])->additional($list)', [new ArrayShapeField('a', new UnknownT('may be given again'))]],
    'maybe given again by one path nobody can read' => ['$data->additional(["a" => 1])->additional($flag ? $list : [])', [new ArrayShapeField('a', new UnknownT('may be given again'))]],
    'given after a call nobody can read' => ['$data->additional($list)->additional(["a" => 1])', [new ArrayShapeField('a', new LiteralT(1))]],
    // Merging renumbers these, and keeps both of two with one number.
    'a member with a number' => ['$data->additional([5 => "x", "a" => 1])', [new ArrayShapeField('a', new LiteralT(1))]],
    'members with numbers alone' => ['$data->additional(["x"])->additional([1])', []],
    'members of any name' => ['$data->additional($list)', []],
    'members spread in' => ['$data->additional(...$list)', []],
    'an additional() of its own' => ['$own->additional(["a" => 1])', []],
    'nothing given' => ['$data->additional()', []],
]);
