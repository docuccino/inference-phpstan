<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Extensions;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Type;

/**
 * Types the bag a validator's `getMessageBag()` hands over as its `errors()` does: the framework's validator
 * answers both with one bag, but the contract names the framework's class on `errors()` alone. A class declaring
 * its own `getMessageBag()` keeps what it declares.
 *
 * @internal
 */
final class ValidatorMessageBagReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    private const VALIDATOR = 'Illuminate\\Contracts\\Validation\\Validator';

    private const PROVIDER = 'Illuminate\\Contracts\\Support\\MessageProvider';

    public function getClass(): string
    {
        // Resolved at runtime inside the host app; illuminate/* isn't a dependency here.
        /** @phpstan-ignore return.type */
        return self::VALIDATOR;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'getMessageBag'
            && in_array($methodReflection->getDeclaringClass()->getName(), [self::VALIDATOR, self::PROVIDER], true);
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): Type
    {
        return $scope->getType(new MethodCall($methodCall->var, 'errors'));
    }
}
