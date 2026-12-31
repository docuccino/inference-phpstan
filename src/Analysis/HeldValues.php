<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Docuccino\Core\Inference\LocalWrites;
use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * The values a returned variable may hold, one per path that decides which: each value plainly assigned to it
 * on the way (`if (…) { $response = response()->json(…); } return $response;`), and the one it held on entry
 * where some path assigns none. Follows statement lists, `if` chains and assigned ternaries; a write anywhere
 * else — in a loop, a `switch`, a `try`, or through a reference — is not followed, nor is an object with a
 * second name, which may be written to through it, and nothing is answered.
 *
 * @phpstan-type HeldValue array{value: Node\Expr|null, at: Node\Expr\Assign|null, branch: array{Node\Expr\Ternary, bool}|null, when: list<array{Node\Expr, bool}>, ran: list<Node\Stmt>}
 *
 * @internal
 */
final class HeldValues
{
    /** More paths than this is no longer a set of answers a document could tell apart. */
    private const MAX_PATHS = 16;

    /** @var list<HeldValue>|null what the variable holds where it is read, once the walk is there */
    private ?array $held = null;

    private function __construct(private readonly Node\Expr\Variable $read, private readonly string $name) {}

    /**
     * Each value `$read` may give: the expression assigned (null for the value held on entry), the assignment,
     * the ternary branch it is written in, the guards that choose it, and the statements run on it since. Null
     * where the body writes the variable nowhere, or in a way this does not follow.
     *
     * @param  list<Node>  $body
     * @return non-empty-list<HeldValue>|null
     */
    public static function at(Node\Expr\Variable $read, array $body): ?array
    {
        $statements = array_values(array_filter($body, static fn (Node $node): bool => $node instanceof Node\Stmt));
        if (! is_string($read->name)) {
            return null;
        }

        $walk = new self($read, $read->name);
        if (! $walk->writes($statements) || self::shared($read->name, $statements)
            || $walk->run($statements, [['value' => null, 'at' => null, 'branch' => null, 'when' => [], 'ran' => []]]) === null
        ) {
            return null;
        }

        return $walk->held === [] ? null : $walk->held;
    }

    /**
     * The paths left once the statements have run, or null where one of them cannot be followed. Stops at the read.
     *
     * @param  array<Node\Stmt>  $statements
     * @param  list<HeldValue>  $paths
     * @return list<HeldValue>|null
     */
    private function run(array $statements, array $paths): ?array
    {
        foreach ($statements as $statement) {
            $next = match (true) {
                $statement instanceof Node\Stmt\If_ => $this->branched($statement, $paths),
                $statement instanceof Node\Stmt\Expression && $statement->expr instanceof Node\Expr\Assign && $this->isVariable($statement->expr->var) => $this->assigned($statement, $statement->expr, $paths),
                $this->writes([$statement]) => null,
                default => self::ran($statement, $paths),
            };
            if ($next === null || count($next) > self::MAX_PATHS) {
                return null;
            }
            if ($this->held !== null) {
                return $next;
            }
            if ($this->reads($statement)) {
                return $this->held = $next;
            }
            if (self::leaves($statement)) {
                return [];
            }
            $paths = $next;
        }

        return $paths;
    }

    /**
     * @param  list<HeldValue>  $paths
     * @return list<HeldValue>|null
     */
    private function branched(Node\Stmt\If_ $if, array $paths): ?array
    {
        if ($this->writes([$if->cond, ...array_map(static fn (Node\Stmt\ElseIf_ $elseif): Node => $elseif->cond, $if->elseifs)])) {
            return null;
        }
        if (! $this->writes([$if]) && ! $this->reads($if)) {
            return self::ran($if, $paths); // whatever it does, it does to the value every path holds already
        }

        $passed = [];
        $left = [];
        foreach ([[$if->cond, $if->stmts], ...array_map(static fn (Node\Stmt\ElseIf_ $elseif): array => [$elseif->cond, $elseif->stmts], $if->elseifs), [null, $if->else->stmts ?? []]] as [$cond, $statements]) {
            $paths = $cond === null ? $paths : self::ran(self::evaluated($cond), $paths);
            $after = $this->run($statements, self::when($cond === null ? $passed : [...$passed, [$cond, true]], $paths));
            if ($after === null || $this->held !== null) {
                return $after;
            }
            array_push($left, ...$after);
            if ($cond !== null) {
                $passed[] = [$cond, false];
            }
        }

        return $left;
    }

    /**
     * @param  list<HeldValue>  $paths
     * @return list<HeldValue>|null
     */
    private function assigned(Node\Stmt\Expression $statement, Node\Expr\Assign $assign, array $paths): ?array
    {
        if ($this->writes([$assign->expr])) {
            return null;
        }

        return $this->given($assign->expr, $statement, $assign, null, $paths);
    }

    /**
     * What the variable holds once `$value` is assigned to it: a ternary gives either branch, the variable itself
     * what it held, and a fluent call on it (`$response = $response->setStatusCode(…)`) the same response, restated.
     *
     * @param  array{Node\Expr\Ternary, bool}|null  $branch
     * @param  list<HeldValue>  $paths
     * @return list<HeldValue>
     */
    private function given(Node\Expr $value, Node\Stmt\Expression $statement, Node\Expr\Assign $assign, ?array $branch, array $paths): array
    {
        if ($value instanceof Node\Expr\Ternary && $value->if !== null) {
            $paths = self::ran(self::evaluated($value->cond), $paths);

            return [
                ...$this->given($value->if, $statement, $assign, [$value, true], self::when([[$value->cond, true]], $paths)),
                ...$this->given($value->else, $statement, $assign, [$value, false], self::when([[$value->cond, false]], $paths)),
            ];
        }

        $root = $value;
        while ($root instanceof Node\Expr\MethodCall && FluentResponseChain::isLink($root)) {
            $root = $root->var;
        }
        if ($this->isVariable($root)) {
            return $root === $value ? $paths : self::ran(self::evaluated($value), $paths);
        }

        $guards = [];
        foreach ($paths as $path) {
            $guards[] = $path['when'];
        }

        return $paths === [] ? [] : [['value' => $value, 'at' => $assign, 'branch' => $branch, 'when' => self::common($guards), 'ran' => []]];
    }

    /**
     * The guards every one of the paths holds: all that is known where they come together.
     *
     * @param  non-empty-list<list<array{Node\Expr, bool}>>  $guards
     * @return list<array{Node\Expr, bool}>
     */
    private static function common(array $guards): array
    {
        return array_values(array_filter($guards[0], static function (array $guard) use ($guards): bool {
            foreach ($guards as $others) {
                if (! in_array($guard, $others, true)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param  list<array{Node\Expr, bool}>  $guards
     * @param  list<HeldValue>  $paths
     * @return list<HeldValue>
     */
    private static function when(array $guards, array $paths): array
    {
        return array_map(static fn (array $path): array => ['when' => [...$path['when'], ...$guards]] + $path, $paths);
    }

    /**
     * @param  list<HeldValue>  $paths
     * @return list<HeldValue>
     */
    private static function ran(Node\Stmt $statement, array $paths): array
    {
        return array_map(static fn (array $path): array => ['ran' => [...$path['ran'], $statement]] + $path, $paths);
    }

    /** An expression evaluated on the way, as the statement it would be. */
    private static function evaluated(Node\Expr $expr): Node\Stmt\Expression
    {
        return new Node\Stmt\Expression($expr, $expr->getAttributes());
    }

    private function isVariable(Node $node): bool
    {
        return $node instanceof Node\Expr\Variable && $node->name === $this->name;
    }

    private function reads(Node $within): bool
    {
        return (new NodeFinder)->findFirst($within, fn (Node $node): bool => $node === $this->read) !== null;
    }

    /** @param  array<Node>  $nodes */
    private function writes(array $nodes): bool
    {
        return (new NodeFinder)->findFirst($nodes, fn (Node $node): bool => (LocalWrites::assignment($node)[0] ?? null) === $this->name
            || in_array($this->name, LocalWrites::retires($node), true)
            || LocalWrites::retiresEveryLocal($node)
            || ParameterUse::referenced($node, $this->name)) !== null;
    }

    /**
     * Whether the object the variable holds has another name too, through which it may be written to unseen.
     *
     * @param  array<Node>  $body
     */
    public static function shared(string $name, array $body): bool
    {
        $is = static fn (Node $node): bool => $node instanceof Node\Expr\Variable && $node->name === $name;

        return (new NodeFinder)->findFirst($body, static fn (Node $node): bool => $node instanceof Node\Expr\Assign
            && array_filter(self::handedOn($node->expr), static fn (Node\Expr $from): bool => $is($from) !== $is($node->var)) !== []) !== null;
    }

    /** @return list<Node\Expr> the variables whose own object the expression gives */
    private static function handedOn(Node\Expr $expr): array
    {
        return match (true) {
            $expr instanceof Node\Expr\Variable => [$expr],
            $expr instanceof Node\Expr\Assign => [$expr->var, ...self::handedOn($expr->expr)],
            $expr instanceof Node\Expr\Ternary => [...self::handedOn($expr->if ?? $expr->cond), ...self::handedOn($expr->else)],
            $expr instanceof Node\Expr\MethodCall && FluentResponseChain::isLink($expr) => self::handedOn($expr->var),
            default => [],
        };
    }

    private static function leaves(Node\Stmt $statement): bool
    {
        return $statement instanceof Node\Stmt\Return_
            || ($statement instanceof Node\Stmt\Expression && ($statement->expr instanceof Node\Expr\Throw_ || $statement->expr instanceof Node\Expr\Exit_));
    }
}
