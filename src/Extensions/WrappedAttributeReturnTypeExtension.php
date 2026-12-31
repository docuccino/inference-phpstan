<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Extensions;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Types a resource built around a value that may not be there — `new PostResource($this->whenLoaded('post'))`,
 * `PostResource::make(…)` — as what the resource holding it sends: Laravel drops the key where the value is
 * a `MissingValue`, and sends null where it is null. Read only inside a resource, where that is what becomes
 * of it; one an action returns is a response either way.
 *
 * @internal
 */
final class WrappedAttributeReturnTypeExtension implements DynamicStaticMethodReturnTypeExtension
{
    private const JSON_RESOURCE = 'Illuminate\\Http\\Resources\\Json\\JsonResource';

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
    ) {}

    public function getClass(): string
    {
        // An FQCN string isn't provably class-string during analysis (illuminate/* isn't a dependency
        // here); it resolves at runtime inside the host app.
        /** @phpstan-ignore return.type */
        return self::JSON_RESOURCE;
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === '__construct'
            || ($methodReflection->getName() === 'make' && $methodReflection->getDeclaringClass()->getName() === self::JSON_RESOURCE);
    }

    public function getTypeFromStaticMethodCall(
        MethodReflection $methodReflection,
        StaticCall $methodCall,
        Scope $scope,
    ): ?Type {
        if (! $methodCall->class instanceof Name || $methodCall->isFirstClassCallable() || ! self::insideResource($scope)) {
            return null;
        }

        $called = $scope->resolveName($methodCall->class);
        if (! $this->reflectionProvider->hasClass($called)) {
            return null;
        }

        // Wherever a constructor of the application's own takes it, a value that may be missing is one it wraps.
        $arguments = array_map(static fn (Arg $argument): Type => $scope->getType($argument->value), $methodCall->getArgs());
        $missing = array_filter($arguments, MissingAttribute::mayBe(...)) !== [];
        $first = $arguments[0] ?? null;
        $null = $first !== null && ! $first->isNull()->no() && ($missing || ! $first->isSuperTypeOf(new ObjectType(self::JSON_RESOURCE))->yes());
        if (! $missing && ! $null) {
            return null;
        }

        $built = [new ObjectType($called)];
        if ($null) {
            $built[] = new NullType;
        }
        if ($missing) {
            $built[] = MissingAttribute::type();
        }

        return MissingAttribute::joined($built);
    }

    /** Whether the call is written in an instance method of a resource. */
    private static function insideResource(Scope $scope): bool
    {
        $class = $scope->getClassReflection();
        $function = $scope->getFunction();

        return $class !== null && $class->is(self::JSON_RESOURCE)
            && $function instanceof MethodReflection && ! $function->isStatic();
    }
}
