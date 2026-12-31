<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Extensions;

use Closure;
use Docuccino\Core\Inference\ArgumentSlots;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use stdClass;

/**
 * Types what a resource's conditional helpers (`whenLoaded('author')`, `whenCounted('comments')`,
 * `mergeWhen(…)`) give, as the framework's own bodies do: the value where the condition holds, and where it
 * does not the default, which is a `MissingValue` unless one is passed ({@see MissingAttribute}). The framework
 * declares each as `MissingValue|mixed`, which is `mixed`: neither the value nor that it may be left out.
 *
 * @internal
 */
final class ConditionalAttributeReturnTypeExtension implements DynamicMethodReturnTypeExtension, DynamicStaticMethodReturnTypeExtension
{
    private const JSON_RESOURCE = 'Illuminate\\Http\\Resources\\Json\\JsonResource';

    private const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    private const ENUMERABLE = 'Illuminate\\Support\\Enumerable';

    private const MERGE_VALUE = 'Illuminate\\Http\\Resources\\MergeValue';

    /** Each helper's parameters, in order: `value` is what it gives and `default` what it gives otherwise. */
    private const PARAMETERS = [
        'when' => ['condition', 'value', 'default'],
        'unless' => ['condition', 'value', 'default'],
        'merge' => ['value'],
        'mergeWhen' => ['condition', 'value', 'default'],
        'mergeUnless' => ['condition', 'value', 'default'],
        'attributes' => ['attributes'],
        'whenHas' => ['attribute', 'value', 'default'],
        'whenNull' => ['value', 'default'],
        'whenNotNull' => ['value', 'default'],
        'whenAppended' => ['attribute', 'value', 'default'],
        'whenLoaded' => ['relationship', 'value', 'default'],
        'whenCounted' => ['relationship', 'value', 'default'],
        'whenAggregated' => ['relationship', 'column', 'aggregate', 'value', 'default'],
        'whenExistsLoaded' => ['relationship', 'value', 'default'],
        'whenPivotLoaded' => ['table', 'value', 'default'],
        'whenPivotLoadedAs' => ['accessor', 'table', 'value', 'default'],
        'transform' => ['value', 'callback', 'default'],
    ];

    public function getClass(): string
    {
        // An FQCN string isn't provably class-string during analysis (illuminate/* isn't a dependency
        // here); it resolves at runtime inside the host app.
        /** @phpstan-ignore return.type */
        return self::JSON_RESOURCE;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return isset(self::PARAMETERS[$methodReflection->getName()]);
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return $this->isMethodSupported($methodReflection);
    }

    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        Scope $scope,
    ): ?Type {
        return $this->given($methodReflection, $methodCall, $methodCall->var, $scope);
    }

    /** `parent::whenLoaded('author')` and `self::when(…)`, which PHP runs on the resource itself. */
    public function getTypeFromStaticMethodCall(
        MethodReflection $methodReflection,
        StaticCall $methodCall,
        Scope $scope,
    ): ?Type {
        return $this->given($methodReflection, $methodCall, new Variable('this'), $scope);
    }

    private function given(MethodReflection $methodReflection, MethodCall|StaticCall $methodCall, Expr $resource, Scope $scope): ?Type
    {
        $method = $methodReflection->getName();
        if ($methodReflection->getDeclaringClass()->getName() !== self::JSON_RESOURCE) {
            return self::overridden($methodReflection);
        }

        $parameters = self::PARAMETERS[$method];
        $slots = ArgumentSlots::of($methodCall->isFirstClassCallable() ? [] : $methodCall->getArgs(), $parameters);

        // Absent, null; written where nothing here can see it, mixed.
        $at = static function (string $name) use ($slots, $parameters, $scope): ?Type {
            $index = (int) array_search($name, $parameters, true);
            $argument = $slots->at($index);

            return $argument !== null ? $scope->getType($argument) : ($slots->knows($index) ? null : new MixedType);
        };

        if ($method === 'attributes') {
            return new GenericObjectType(self::MERGE_VALUE, [new ArrayType(new StringType, new MixedType)]);
        }

        $default = $at('default');
        $otherwise = match (true) {
            $default === null => MissingAttribute::type(),
            // Alone in calling a default of any kind that can be called.
            $method === 'transform' && ! $default->isCallable()->no() => self::called($default, $scope),
            default => self::evaluated($default, $scope),
        };

        if ($method === 'merge' || $method === 'mergeWhen' || $method === 'mergeUnless') {
            $merged = new GenericObjectType(self::MERGE_VALUE, [self::evaluated($at('value') ?? new MixedType, $scope)]);

            return match (true) {
                $method === 'merge' => $merged,
                $default === null => MissingAttribute::besides($merged),
                default => MissingAttribute::joined([$merged, new GenericObjectType(self::MERGE_VALUE, [$otherwise])]),
            };
        }

        $given = match ($method) {
            'whenNull' => new NullType,
            // A closure is never null itself, so what it returns may be.
            'whenNotNull' => self::isClosure($value = $at('value') ?? new MixedType) ? self::evaluated($value, $scope) : TypeCombinator::removeNull($value),
            'transform' => self::called($at('callback') ?? new MixedType, $scope),
            'whenLoaded' => self::read($at('value'), fn (): Type => $this->attribute($resource, $at('relationship'), $scope), $scope),
            'whenCounted' => self::read($at('value'), static fn (): Type => new IntegerType, $scope),
            // The one of these that hands on a null written for its value.
            'whenExistsLoaded' => $at('value')?->isNull()->yes() === true ? new NullType : self::read($at('value'), static fn (): Type => new BooleanType, $scope),
            'whenAggregated' => self::read($at('value'), static fn (): Type => self::aggregate($at('aggregate')), $scope),
            // These two hand a value written as null on as it is, where the ones above read it as none given.
            'whenHas', 'whenAppended' => $at('value') === null
                ? $this->attribute($resource, $at('attribute'), $scope)
                : self::evaluated($at('value'), $scope),
            default => self::evaluated($at('value') ?? new MixedType, $scope),
        };

        return MissingAttribute::joined([$given, $otherwise]);
    }

    /**
     * What a helper reading `$read` off the model gives: that, where no value is passed; else null where it is
     * null, which is never handed on, and the value where it is not.
     *
     * @param  Closure(): Type  $read
     */
    private static function read(?Type $value, Closure $read, Scope $scope): Type
    {
        $attribute = $read();
        if ($value === null || $value->isNull()->yes()) {
            return $attribute;
        }

        $given = self::evaluated($value, $scope);

        return $attribute->isNull()->no() || self::takesList($value, $scope) ? $given : MissingAttribute::joined([$given, new NullType]);
    }

    /** Whether a closure takes a collection, so the relation it is given lists: never null once it is loaded. */
    private static function takesList(Type $value, Scope $scope): bool
    {
        $parameters = self::isClosure($value) ? $value->getCallableParametersAcceptors($scope)[0]->getParameters() : [];

        return $parameters !== [] && (new ObjectType(self::ENUMERABLE))->isSuperTypeOf($parameters[0]->getType())->yes();
    }

    /**
     * What a resource's own version of a helper gives. One that declares it has said so; else it may be anything,
     * and as the framework's it may leave the key out, which is what handing on to the parent does.
     */
    private static function overridden(MethodReflection $method): ?Type
    {
        foreach ($method->getVariants() as $variant) {
            if (! $variant->getReturnType() instanceof MixedType) {
                return null;
            }
        }

        return MissingAttribute::besides(str_starts_with($method->getName(), 'merge') ? new ObjectType(self::MERGE_VALUE) : new MixedType);
    }

    /** A count is an integer and an existence check a boolean; what else a database answers with is its own. */
    private static function aggregate(?Type $function): Type
    {
        $names = $function?->getConstantStrings() ?? [];

        return match (count($names) === 1 ? strtolower($names[0]->getValue()) : null) {
            'count' => new IntegerType,
            'exists' => new BooleanType,
            default => new MixedType,
        };
    }

    /** What the resource's model gives for an attribute or a relation of that name, read as `$this->{name}` is. */
    private function attribute(Expr $resource, ?Type $name, Scope $scope): Type
    {
        $names = $name?->getConstantStrings() ?? [];
        if (count($names) !== 1 || preg_match('/^[A-Za-z_]\w*$/', $names[0]->getValue()) !== 1) {
            return new MixedType;
        }
        $property = new Identifier($names[0]->getValue());

        // `@property Post $resource` names the model as `@mixin Post` does.
        foreach ([new Expr\PropertyFetch($resource, 'resource'), $resource] as $model) {
            $type = $scope->getType(new Expr\PropertyFetch($model, $property));
            if (! $type instanceof ErrorType && ! $type instanceof MixedType) {
                // A `morphTo()` gives any model at all, and the class they share says nothing of the one sent.
                return TypeTraverser::map($type, static fn (Type $of, callable $within): Type => $of->getObjectClassNames() === [self::MODEL] ? new ObjectType(stdClass::class) : $within($of));
            }
        }

        return new MixedType;
    }

    /** Laravel's `value()`: what a closure returns, and anything else as it is. */
    private static function evaluated(Type $type, Scope $scope): Type
    {
        return self::isClosure($type) ? self::called($type, $scope) : $type;
    }

    private static function isClosure(Type $type): bool
    {
        return (new ObjectType(Closure::class))->isSuperTypeOf($type)->yes();
    }

    /** What a callable of any kind returns: a closure, a function's name, `[$this, 'format']`. */
    private static function called(Type $type, Scope $scope): Type
    {
        if (! $type->isCallable()->yes()) {
            return new MixedType;
        }

        $returned = MissingAttribute::joined(array_map(
            static fn (ParametersAcceptor $acceptor): Type => $acceptor->getReturnType(),
            $type->getCallableParametersAcceptors($scope),
        ));

        return $returned->isVoid()->yes() ? new NullType : $returned;
    }
}
