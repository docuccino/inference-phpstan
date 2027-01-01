<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Extensions\VendorConcern;
use Docuccino\Inference\PhpStan\Throwing\ConstantSource;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Type;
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
    private const PASSED_THROUGH = [self::PARTIALS, self::APPENDABLE];

    private const APPENDABLE = 'Spatie\\LaravelData\\Concerns\\AppendableData';

    private const PARTIALS = 'Spatie\\LaravelData\\Support\\Partials\\ForwardsToPartialsDefinition';

    /**
     * What stands on the type for a call to one of {@see LEAVES_OUT}: laravel-data's own holder of them. It has the
     * names given to `only` and to `except` as the members of a shape, or no argument where one can't be told.
     */
    private const PARTIALS_WRITTEN = 'Spatie\\LaravelData\\Support\\Partials\\PartialsCollection';

    /** The methods that leave members out which the class always sends otherwise. */
    private const LEAVES_OUT = ['only', 'onlyPermanently', 'onlyWhen', 'except', 'exceptPermanently', 'exceptWhen'];

    /** The one method of {@see self::RESPONSABLE} that does, from laravel-data 4.24. */
    private const STATUS = 'withResponseStatus';

    private const RESPONSABLE = 'Spatie\\LaravelData\\Concerns\\ResponsableData';

    /**
     * `$type` as {@see onto()} reads it, sent under the status its last `withResponseStatus()` names: a
     * `JsonResponse` of it, as `toResponse()` would be with that status set. Only where laravel-data itself
     * decides the status: a class with a `calculateResponseStatus()` of its own need not read the one written.
     *
     * @param  callable(string): void  $read
     * @param  callable(Type): DType  $translate
     */
    public static function sentAs(ClassT $type, Node\Expr $expr, Scope $scope, callable $read, callable $translate): ClassT
    {
        $wrapped = self::onto(self::beside($type, $expr, $scope, $read, $translate), $expr, $scope, $read);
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

    /**
     * `$type` with the members `->additional([...])` puts beside its own, as an argument ahead of the wrap:
     * laravel-data's own concern holding their shape, in the order they are sent. An `only()` or an `except()`
     * among the calls is noted ahead of both.
     *
     * @param  callable(string): void  $read
     * @param  callable(Type): DType  $translate
     */
    private static function beside(ClassT $type, Node\Expr $expr, Scope $scope, callable $read, callable $translate): ClassT
    {
        $given = [];
        $names = [];
        $areKnown = true;
        for ($call = $expr; $call instanceof Node\Expr\MethodCall; $call = $call->var) {
            $method = self::method($call, $scope);
            // Read off the object's own class, as the status is.
            $class = $method === null ? null : $scope->getType($call)->getObjectClassReflections()[0] ?? null;
            if ($method === null || $class === null || ! self::passes($class->getNativeReflection(), $method->getName(), [self::WRAPPABLE, self::RESPONSABLE, ...self::PASSED_THROUGH])) {
                // A method of the object's own may have left out others.
                $areKnown = $areKnown && array_intersect($scope->getType($call->var)->getObjectClassNames(), $scope->getType($expr)->getObjectClassNames()) === [];
                break;
            }

            if (in_array($method->getName(), self::LEAVES_OUT, true)) {
                $of = str_starts_with($method->getName(), 'only') ? 'only' : 'except';
                $said = self::membersNamed($call, $method->getName(), $scope, $read);
                $areKnown = $areKnown && $said !== null;
                $names[$of] = [...$names[$of] ?? [], ...$said ?? []];
            }

            if ($method->getName() === 'additional') {
                $argument = $call->getArgs()[0] ?? null;
                $given[] = $argument === null || $argument->unpack ? null : self::shapes($translate($scope->getType($argument->value)));
            }
        }

        $members = [];
        foreach (array_reverse($given) as $shapes) {
            $members = self::merged($members, $shapes);
        }

        $written = [];
        if ($names !== []) {
            ksort($names);
            $fields = [];
            foreach (array_filter($names) as $of => $literals) {
                $fields[] = new ArrayShapeField($of, UnionT::of($literals));
            }
            $written[] = new ClassT(self::PARTIALS_WRITTEN, $areKnown ? [new ArrayShapeT($fields)] : []);
        }
        if ($members !== []) {
            $written[] = new ClassT(self::APPENDABLE, [new ArrayShapeT(array_values($members))]);
        }

        return $written === [] ? $type : new ClassT($type->fqcn, [...$type->typeArgs, ...$written]);
    }

    /**
     * The names one of {@see LEAVES_OUT} is given, or null where one can't be told. An `except()` of one of several
     * may leave out any of them. An `only()` of one of several, or on a condition, can't be said to keep them all.
     *
     * @param  callable(string): void  $read
     * @return ?list<LiteralT>
     */
    private static function membersNamed(Node\Expr\MethodCall $call, string $method, Scope $scope, callable $read): ?array
    {
        if ($method === 'onlyWhen') {
            return null;
        }

        $names = [];
        foreach ($method === 'exceptWhen' ? array_slice($call->getArgs(), 0, 1) : $call->getArgs() as $argument) {
            $strings = $argument->unpack || $argument->name !== null ? [] : $scope->getType($argument->value)->getConstantStrings();
            if ($strings === [] || (count($strings) > 1 && str_starts_with($method, 'only'))) {
                return null;
            }
            array_map($read, ConstantSource::files($argument->value, $scope->getClassReflection()?->getName()));
            foreach ($strings as $string) {
                $names[] = new LiteralT($string->getValue());
            }
        }

        return $names;
    }

    /**
     * Each shape the argument may have, or null where one isn't known. A member with a number for a key is left
     * out: merging renumbers it.
     *
     * @return ?non-empty-list<ArrayShapeT>
     */
    private static function shapes(DType $argument): ?array
    {
        $shapes = [];
        foreach ($argument instanceof UnionT ? $argument->members : [$argument] as $shape) {
            if (! $shape instanceof ArrayShapeT) {
                return null;
            }
            $shapes[] = $shape->withFields(array_values(array_filter($shape->fields, static fn (ArrayShapeField $field): bool => is_string($field->key))));
        }

        return $shapes === [] ? null : $shapes;
    }

    /**
     * The members after one more `additional()`, which merges as `array_merge()` does: a member given again keeps
     * its place and takes the new value, on the paths that give it.
     *
     * @param  array<array-key, ArrayShapeField>  $members
     * @param  ?non-empty-list<ArrayShapeT>  $shapes
     * @return array<array-key, ArrayShapeField>
     */
    private static function merged(array $members, ?array $shapes): array
    {
        if ($shapes === null) {
            return array_map(static fn (ArrayShapeField $field): ArrayShapeField => new ArrayShapeField($field->key, new UnknownT('may be given again'), $field->optional), $members);
        }

        $given = array_map(static fn (ArrayShapeT $shape): array => array_column($shape->fields, null, 'key'), $shapes);
        foreach (array_keys(array_replace($members, ...$given)) as $key) {
            $before = $members[$key] ?? null;
            $types = [];
            $optional = false;
            foreach ($given as $fields) {
                $field = $fields[$key] ?? null;
                if ($field !== null) {
                    $types[] = $field->type;
                }
                if ($field === null || $field->optional) {
                    $types = $before === null ? $types : [...$types, $before->type];
                    $optional = $optional || $before === null || $before->optional;
                }
            }
            $members[$key] = new ArrayShapeField($key, UnionT::of($types), $optional);
        }

        return $members;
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
