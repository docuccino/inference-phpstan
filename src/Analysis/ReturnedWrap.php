<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Inference\PhpStan\Extensions\VendorConcern;
use Docuccino\Inference\PhpStan\Throwing\ConstantSource;
use PhpParser\Node;
use PHPStan\Analyser\Scope;

/**
 * The wrap written on a spatie Data object in the very expression that returns it:
 * `return UserData::from($user)->wrap('user');`. `wrap()` and `withoutWrapping()` declare `static`, so the
 * type has lost it, and it cannot be kept there: PHPStan merges two objects of one class that differ only in
 * a type argument. So it is read off the calls themselves, and only where nothing else could be returned —
 * a variable, a ternary or a key that is no constant says nothing. It is added as a last type argument,
 * laravel-data's own `Wrap` holding the key or null, for the adapter to read.
 *
 * @internal
 */
final class ReturnedWrap
{
    private const WRAP = 'Spatie\\LaravelData\\Support\\Wrapping\\Wrap';

    private const WRAPPABLE = 'Spatie\\LaravelData\\Concerns\\WrappableData';

    /** The concerns whose methods hand the same object back with its wrap as it was, so a call may follow it. */
    private const PASSED_THROUGH = ['Spatie\\LaravelData\\Support\\Partials\\ForwardsToPartialsDefinition', 'Spatie\\LaravelData\\Concerns\\AppendableData'];

    /** The one method of {@see self::RESPONSABLE} that does, from laravel-data 4.24. */
    private const STATUS = 'withResponseStatus';

    private const RESPONSABLE = 'Spatie\\LaravelData\\Concerns\\ResponsableData';

    /**
     * `$type`, the type of the returned `$expr`, with the wrap its last wrapping call gives it. `$read` is
     * handed each file a class constant the key names is declared in ({@see ConstantSource}).
     *
     * @param  callable(string): void  $read
     */
    public static function onto(ClassT $type, Node\Expr $expr, Scope $scope, callable $read): ClassT
    {
        for ($call = $expr; $call instanceof Node\Expr\MethodCall; $call = $call->var) {
            $method = $call->name instanceof Node\Identifier && ! $call->isFirstClassCallable()
                ? $scope->getMethodReflection($scope->getType($call->var), $call->name->toString())
                : null;
            if ($method === null) {
                return $type;
            }

            $class = $method->getDeclaringClass()->getNativeReflection();
            $name = $method->getName();
            if (in_array($name, ['wrap', 'withoutWrapping'], true)) {
                foreach ($call->getArgs() as $argument) {
                    array_map($read, ConstantSource::files($argument->value, $scope->getClassReflection()?->getName()));
                }
                $key = $name === 'wrap' ? self::key($call, $scope) : new NullT;

                return $key !== null && VendorConcern::provides($class, self::WRAPPABLE, $name)
                    ? new ClassT($type->fqcn, [...$type->typeArgs, new ClassT(self::WRAP, [$key])])
                    : $type;
            }

            $concerns = $name === self::STATUS ? [self::RESPONSABLE] : self::PASSED_THROUGH;
            if (array_filter($concerns, static fn (string $concern): bool => VendorConcern::provides($class, $concern, $name)) === []) {
                return $type;
            }
        }

        return $type;
    }

    private static function key(Node\Expr\MethodCall $call, Scope $scope): ?LiteralT
    {
        $argument = $call->getArgs()[0] ?? null;
        $keys = $argument === null || $argument->unpack ? [] : $scope->getType($argument->value)->getConstantStrings();

        return count($keys) === 1 ? new LiteralT($keys[0]->getValue()) : null;
    }
}
