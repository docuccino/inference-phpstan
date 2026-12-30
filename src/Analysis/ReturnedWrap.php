<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Inference\PhpStan\Extensions\VendorConcern;
use Docuccino\Inference\PhpStan\Throwing\ConstantSource;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use ReflectionClass;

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
     * `$type` as {@see onto()} reads it, sent under the status its last `withResponseStatus()` names: a
     * `JsonResponse` of it, as `toResponse()` would be with that status set. Only where laravel-data itself
     * decides the status: a class with a `calculateResponseStatus()` of its own need not read the one written.
     *
     * @param  callable(string): void  $read
     */
    public static function sentAs(ClassT $type, Node\Expr $expr, Scope $scope, callable $read): ClassT
    {
        $wrapped = self::onto($type, $expr, $scope, $read);
        for ($call = $expr; $call instanceof Node\Expr\MethodCall; $call = $call->var) {
            $method = self::method($call, $scope);
            if ($method === null) {
                return $wrapped;
            }

            // Read off the object's own class: the method's declarer is the base it inherits from.
            $class = $scope->getType($call)->getObjectClassReflections()[0] ?? null;
            if ($class === null) {
                return $wrapped;
            }

            $class = $class->getNativeReflection();
            if ($method->getName() === self::STATUS) {
                $status = self::status($call, $scope, $read);

                return $status !== null && VendorConcern::provides($class, self::RESPONSABLE, self::STATUS) && VendorConcern::provides($class, self::RESPONSABLE, 'calculateResponseStatus')
                    ? new ClassT(ResponseShapeRefiner::CANONICAL_RESPONSE, [$wrapped, $status, new PayloadStatusT])
                    : $wrapped;
            }

            if (! self::passes($class, $method->getName(), [self::WRAPPABLE, ...self::PASSED_THROUGH])) {
                return $wrapped;
            }
        }

        return $wrapped;
    }

    /**
     * `$type`, the type of the returned `$expr`, with the wrap its last wrapping call gives it. `$read` is
     * handed each file a class constant the key names is declared in ({@see ConstantSource}).
     *
     * @param  callable(string): void  $read
     */
    public static function onto(ClassT $type, Node\Expr $expr, Scope $scope, callable $read): ClassT
    {
        for ($call = $expr; $call instanceof Node\Expr\MethodCall; $call = $call->var) {
            $method = self::method($call, $scope);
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

            if (! self::passes($class, $name, $name === self::STATUS ? [self::RESPONSABLE] : self::PASSED_THROUGH)) {
                return $type;
            }
        }

        return $type;
    }

    private static function method(Node\Expr\MethodCall $call, Scope $scope): ?MethodReflection
    {
        return $call->name instanceof Node\Identifier && ! $call->isFirstClassCallable()
            ? $scope->getMethodReflection($scope->getType($call->var), $call->name->toString())
            : null;
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<string>  $concerns
     */
    private static function passes(ReflectionClass $class, string $method, array $concerns): bool
    {
        return array_filter($concerns, static fn (string $concern): bool => VendorConcern::provides($class, $concern, $method)) !== [];
    }

    /** @param  callable(string): void  $read */
    private static function status(Node\Expr\MethodCall $call, Scope $scope, callable $read): ?LiteralT
    {
        $argument = $call->getArgs()[0] ?? null;
        if ($argument === null || $argument->unpack) {
            return null;
        }
        array_map($read, ConstantSource::files($argument->value, $scope->getClassReflection()?->getName()));
        $statuses = $scope->getType($argument->value)->getConstantScalarValues();

        return count($statuses) === 1 && is_int($statuses[0]) ? new LiteralT($statuses[0]) : null;
    }

    private static function key(Node\Expr\MethodCall $call, Scope $scope): ?LiteralT
    {
        $argument = $call->getArgs()[0] ?? null;
        $keys = $argument === null || $argument->unpack ? [] : $scope->getType($argument->value)->getConstantStrings();

        return count($keys) === 1 ? new LiteralT($keys[0]->getValue()) : null;
    }
}
