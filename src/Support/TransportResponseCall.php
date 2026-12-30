<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Support;

use Docuccino\Core\Inference\ArgumentSlots;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use ReflectionMethod;

/**
 * Where a file, stream or redirect response the framework makes takes its status: the response factory
 * (`response()->stream($cb, 202)`), the redirector (`redirect()->to($url, 301)`), the helpers that are
 * either (`redirect($url, 301)`, `back(303)`, `to_route($name, [], 308)`), a facade proxying one
 * ({@see FacadeCall}), or the class built with `new`. The status sits at whichever parameter the INSTALLED
 * signature names `status`, so a call with no such parameter (`download()`, `file()`, `eventStream()`)
 * states none, and that parameter's default is the status a call passing none is sent with — for a redirect,
 * where Laravel's own code makes it ({@see isLaravels()}).
 *
 * @internal
 */
final class TransportResponseCall
{
    /** The classes read here; a JSON or plain response is read by its own fold. */
    public const CLASSES = [
        'Symfony\\Component\\HttpFoundation\\BinaryFileResponse',
        'Symfony\\Component\\HttpFoundation\\StreamedResponse',
        'Symfony\\Component\\HttpFoundation\\StreamedJsonResponse',
        'Symfony\\Component\\HttpFoundation\\RedirectResponse',
        'Illuminate\\Http\\RedirectResponse',
    ];

    /** The objects whose methods make one. */
    private const RECEIVERS = [ResponseFactoryCall::CONTRACT, 'Illuminate\\Routing\\Redirector'];

    /** The framework's helpers that make one. */
    private const HELPERS = ['redirect', 'back', 'to_route', 'to_action'];

    /**
     * What the container hands a redirect call its maker by, and the class of Laravel's own. The adapter keys
     * its cache on what these resolve to, so a name added here is owed there.
     */
    public const MAKERS = [
        'redirect' => 'Illuminate\\Routing\\Redirector',
        'Illuminate\\Routing\\Redirector' => 'Illuminate\\Routing\\Redirector',
        ResponseFactoryCall::CONTRACT => 'Illuminate\\Routing\\ResponseFactory',
        'Illuminate\\Routing\\ResponseFactory' => 'Illuminate\\Routing\\ResponseFactory',
    ];

    /** Where the framework declares its helpers. */
    private const HELPERS_FILE = 'Illuminate/Foundation/helpers.php';

    /** The methods a response runs while it is built or sent, any of which may set its status. */
    private const RUN = ['setContent', 'setProtocolVersion', 'setStatusCode', 'getStatusCode', 'setTargetUrl', 'prepare', 'send', 'sendHeaders', 'sendContent'];

    private const STATUS = 'status';

    /**
     * The class the call makes, its slots, the position of its status — null where its signature takes
     * none — and the status it defaults to; null for any other call.
     *
     * @return array{class: string, slots: ArgumentSlots, status: int|null, default: int|null}|null
     */
    public static function of(Node\Expr $call, Scope $scope, ReflectionProvider $reflection): ?array
    {
        if ($call instanceof Node\Expr\New_) {
            return self::constructed($call, $scope);
        }

        $class = self::madeClass($call, $scope);
        if ($call instanceof Node\Expr\StaticCall) {
            $call = FacadeCall::onRoot($call, $scope, $reflection);
        }
        if ($class === null || (! $call instanceof Node\Expr\FuncCall && ! $call instanceof Node\Expr\MethodCall) || $call->isFirstClassCallable()) {
            return null;
        }

        $parameters = self::parameters($call, $scope, $reflection);

        if ($parameters === null) {
            return null;
        }
        $read = self::read($class, $call->getArgs(), $parameters);

        return ! self::isRedirect($class) || self::isLaravels($call, $scope, $reflection) ? $read : [...$read, 'default' => null];
    }

    public static function isRedirect(string $class): bool
    {
        return str_ends_with($class, '\\RedirectResponse');
    }

    /** Whether `$class`, or a parent below `$root`, writes a method that may replace the status it was built with. */
    public static function mayRestate(string $class, string $root): bool
    {
        return array_filter(self::RUN, static fn (string $method): bool => method_exists($root, $method)
            && (new ReflectionMethod($class, $method))->class !== (new ReflectionMethod($root, $method))->class) !== [];
    }

    /**
     * Whether the call runs the code its signature is read from, so that the signature's default is what is
     * sent. A redirector or factory the application bound in place of Laravel's is typed as Laravel's all the
     * same, and may send another; so may a macro, or a global `redirect()` declared before Laravel's.
     */
    private static function isLaravels(Node\Expr\FuncCall|Node\Expr\MethodCall $call, Scope $scope, ReflectionProvider $reflection): bool
    {
        foreach (self::MAKERS as $binding => $class) {
            if (FacadeCall::bound($binding) !== $class) {
                return false;
            }
        }
        if ($call instanceof Node\Expr\FuncCall) {
            return $call->name instanceof Node\Name
                && str_ends_with(str_replace('\\', '/', (string) $reflection->getFunction($call->name, $scope)->getFileName()), self::HELPERS_FILE);
        }

        $receivers = $scope->getType($call->var)->getObjectClassNames();
        $method = $call->name instanceof Node\Identifier ? $call->name->toString() : '';

        return array_filter($receivers, static fn (string $receiver): bool => ! method_exists(self::MAKERS[$receiver] ?? '', $method)) === [];
    }

    /** @return array{class: string, slots: ArgumentSlots, status: int|null, default: int|null}|null */
    private static function constructed(Node\Expr\New_ $new, Scope $scope): ?array
    {
        if (! $new->class instanceof Node\Name || $new->isFirstClassCallable()) {
            return null;
        }

        $class = $scope->resolveName($new->class);
        $constructor = in_array($class, self::CLASSES, true) ? $scope->getMethodReflection(new ObjectType($class), '__construct') : null;

        return $constructor === null ? null : self::read($class, $new->getArgs(), $constructor->getVariants()[0]->getParameters());
    }

    /** The one class in {@see CLASSES} the call is typed as, or null. */
    private static function madeClass(Node\Expr $call, Scope $scope): ?string
    {
        $classes = $scope->getType($call)->getObjectClassNames();

        return count($classes) === 1 && in_array($classes[0], self::CLASSES, true) ? $classes[0] : null;
    }

    /**
     * The parameters of the framework method or helper the call reaches, or null where it reaches neither.
     *
     * @return array<ParameterReflection>|null
     */
    private static function parameters(Node\Expr\FuncCall|Node\Expr\MethodCall $call, Scope $scope, ReflectionProvider $reflection): ?array
    {
        if ($call instanceof Node\Expr\FuncCall) {
            if (! $call->name instanceof Node\Name || ! in_array($reflection->resolveFunctionName($call->name, $scope), self::HELPERS, true)) {
                return null;
            }

            return $reflection->getFunction($call->name, $scope)->getVariants()[0]->getParameters();
        }

        $receiver = $scope->getType($call->var);
        $framework = array_filter(self::RECEIVERS, static fn (string $root): bool => (new ObjectType($root))->isSuperTypeOf($receiver)->yes());
        $method = $call->name instanceof Node\Identifier && $framework !== [] ? $scope->getMethodReflection($receiver, $call->name->toString()) : null;

        return $method?->getVariants()[0]->getParameters();
    }

    /**
     * @param  array<Node\Arg>  $args
     * @param  array<ParameterReflection>  $parameters
     * @return array{class: string, slots: ArgumentSlots, status: int|null, default: int|null}
     */
    private static function read(string $class, array $args, array $parameters): array
    {
        $parameters = array_values($parameters);
        $names = array_map(static fn (ParameterReflection $parameter): string => $parameter->getName(), $parameters);
        $status = array_search(self::STATUS, $names, true);
        $default = $status === false ? null : $parameters[$status]->getDefaultValue()?->getConstantScalarValues();

        return [
            'class' => $class,
            'slots' => ArgumentSlots::of($args, $names),
            'status' => $status === false ? null : $status,
            'default' => $default !== null && count($default) === 1 && is_int($default[0]) ? $default[0] : null,
        ];
    }
}
