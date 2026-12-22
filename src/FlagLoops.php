<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Finally_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;

/**
 * Reads a loop that sets a flag and breaks as the `array_any()` or `array_all()` it computes.
 *
 *     $found = false;
 *     foreach (self::CONTROLLER_TYPES as $controllerType) {
 *         if ($classReflection->is($controllerType)) {
 *             $found = true;
 *             break;
 *         }
 *     }
 *
 *     return $found;
 *
 * Rule packages write `array_any()` and *publish* this: Rector's downgrade for PHP below 8.4 rewrites the call
 * into the loop when the release is built. `symplify/phpstan-rules` did that between 14.12 and 14.18, which
 * put the loop in the helpers most of its rules share, and 55 rules that emitted from 14.12 were refused from
 * 14.18 with nothing about them changed.
 *
 * Undone once, at the parse, so every reader sees the question rather than its lowering, and a rule emits the
 * same plugin whichever of the two its package shipped.
 *
 * Only the whole shape is read, and only where the call says the same thing: the flag is written by this loop
 * and read once, by the first thing the next statement evaluates, and nothing reads the loop variable
 * afterwards. Anything else stays the loop it was, and is refused or translated as one.
 */
final class FlagLoops extends NodeVisitorAbstract
{
    private const array LOOPS = [Foreach_::class, For_::class, While_::class, Do_::class];

    /** What holds statements inside a method, a loop included. */
    private const array HOLDERS = [
        ...self::LOOPS,
        If_::class,
        ElseIf_::class,
        Else_::class,
        Case_::class,
        TryCatch::class,
        Catch_::class,
        Finally_::class,
        Closure::class,
    ];

    /**
     * Visited on the way out of a method, because whether a variable is read elsewhere is a question about the
     * whole body.
     */
    public function leaveNode(Node $node): null
    {
        if ($node instanceof ClassMethod && $node->stmts !== null) {
            $this->rewriteIn($node);
        }

        return null;
    }

    private function rewriteIn(ClassMethod $method): void
    {
        $finder = new NodeFinder();
        $repeated = [];
        foreach (self::LOOPS as $kind) {
            foreach ($finder->findInstanceOf([$method], $kind) as $loop) {
                foreach ($finder->findInstanceOf($loop->stmts, Foreach_::class) as $inner) {
                    $repeated[spl_object_id($inner)] = true;
                }
            }
        }

        $method->stmts = $this->rewritten($method->stmts ?? [], $method, $repeated);
        foreach (self::HOLDERS as $kind) {
            foreach ($finder->findInstanceOf($method->stmts, $kind) as $holder) {
                $holder->stmts = $this->rewritten($holder->stmts, $method, $repeated);
            }
        }
    }

    /**
     * One list of statements with every pair this reads folded into the statement after it.
     *
     * @param array<Stmt>      $statements
     * @param array<int, true> $repeated the loops another loop runs again, by object id
     *
     * @return list<Stmt>
     */
    private function rewritten(array $statements, ClassMethod $method, array $repeated): array
    {
        $statements = array_values($statements);
        for ($at = 0; $at + 2 < count($statements); $at++) {
            $loop = $statements[$at + 1];
            if (! $loop instanceof Foreach_) {
                continue;
            }

            $flag = $this->flagSetBy($statements[$at], $loop);
            if ($flag === null || ! $this->standsAlone($method, $loop, $flag['name'], isset($repeated[spl_object_id($loop)]))) {
                continue;
            }

            if ($this->answer($statements[$at + 2], $flag['name'], $flag['call'])) {
                array_splice($statements, $at, 2);
            }
        }

        return $statements;
    }

    /**
     * The flag these two statements compute and the call that computes the same, or null for any other pair.
     *
     * @return array{name: string, call: FuncCall}|null
     */
    private function flagSetBy(Stmt $before, Foreach_ $loop): ?array
    {
        $start = $this->booleanAssignment($before);
        $guard = count($loop->stmts) === 1 ? $loop->stmts[0] : null;
        if ($start === null
            || $loop->keyVar instanceof Expr
            || $loop->byRef
            || ! $loop->valueVar instanceof Variable
            || ! is_string($loop->valueVar->name)
            || ! $guard instanceof If_
            || $guard->elseifs !== []
            || $guard->else !== null
            || count($guard->stmts) !== 2
            || ! $guard->stmts[1] instanceof Break_
            || $guard->stmts[1]->num instanceof Expr
        ) {
            return null;
        }

        $match = $this->booleanAssignment($guard->stmts[0]);
        if ($match === null || $match['name'] !== $start['name'] || $match['value'] === $start['value']) {
            return null;
        }

        // The lowering of `array_all()` starts at true and breaks on the first item that fails, so its guard
        // is the negation of what every item has to satisfy.
        $condition = $guard->cond;
        if ($start['value']) {
            $condition = $condition instanceof BooleanNot ? $condition->expr : new BooleanNot($condition, $this->linesOf($condition));
        }

        $lines = $this->linesOf($loop);

        return [
            'name' => $start['name'],
            'call' => new FuncCall(new Name($start['value'] ? 'array_all' : 'array_any', $lines), [
                new Arg($loop->expr, attributes: $this->linesOf($loop->expr)),
                new Arg(new ArrowFunction([
                    'params' => [new Param(new Variable($loop->valueVar->name, $this->linesOf($loop->valueVar)))],
                    'expr' => $condition,
                ], $this->linesOf($condition)), attributes: $this->linesOf($condition)),
            ], $lines),
        ];
    }

    /**
     * `$name = true;` or `$name = false;`.
     *
     * @return array{name: string, value: bool}|null
     */
    private function booleanAssignment(Stmt $statement): ?array
    {
        if (! $statement instanceof Expression
            || ! $statement->expr instanceof Assign
            || ! $statement->expr->var instanceof Variable
            || ! is_string($statement->expr->var->name)
            || ! $statement->expr->expr instanceof ConstFetch
        ) {
            return null;
        }

        return match ($statement->expr->expr->name->toLowerString()) {
            'true' => ['name' => $statement->expr->var->name, 'value' => true],
            'false' => ['name' => $statement->expr->var->name, 'value' => false],
            default => null,
        };
    }

    /**
     * Whether nothing else in the method can tell the loop from the call.
     *
     * The loop leaves two variables behind that the call does not: the flag, and the last item it looked at.
     * The flag may appear only where this shape puts it, twice written and once read. The item may not be read
     * after the loop, nor anywhere else at all when an enclosing loop could come round to that read again.
     */
    private function standsAlone(ClassMethod $method, Foreach_ $loop, string $flag, bool $repeated): bool
    {
        $item = $loop->valueVar instanceof Variable ? $loop->valueVar->name : null;
        $inside = [];
        foreach ((new NodeFinder())->findInstanceOf([$loop], Variable::class) as $variable) {
            $inside[spl_object_id($variable)] = true;
        }

        $flags = 0;
        $reached = false;
        foreach ((new NodeFinder())->findInstanceOf([$method], Variable::class) as $variable) {
            $within = isset($inside[spl_object_id($variable)]);
            $reached = $reached || $within;
            $flags += $variable->name === $flag ? 1 : 0;

            if (! $within && $variable->name === $item && ($reached || $repeated)) {
                return false;
            }
        }

        return $flags === 3;
    }

    /**
     * Puts the call where the next statement reads the flag, and says whether it did.
     *
     * Only the first thing that statement evaluates: `return $found`, `if (! $found)`, or the left end of an
     * `&&` or `||` in either. Further in, the call would run after something the loop ran before.
     */
    private function answer(Stmt $statement, string $flag, FuncCall $call): bool
    {
        if ($statement instanceof Return_ && $statement->expr instanceof Expr) {
            $answered = $this->answered($statement->expr, $flag, $call);
            $statement->expr = $answered ?? $statement->expr;

            return $answered instanceof Expr;
        }

        if ($statement instanceof If_) {
            $answered = $this->answered($statement->cond, $flag, $call);
            $statement->cond = $answered ?? $statement->cond;

            return $answered instanceof Expr;
        }

        return false;
    }

    private function answered(Expr $expr, string $flag, FuncCall $call): ?Expr
    {
        if ($expr instanceof Variable && $expr->name === $flag) {
            return $call;
        }

        if ($expr instanceof BooleanNot) {
            $inner = $this->answered($expr->expr, $flag, $call);

            return $inner instanceof Expr ? new BooleanNot($inner, $expr->getAttributes()) : null;
        }

        if ($expr instanceof BooleanAnd || $expr instanceof BooleanOr) {
            $left = $this->answered($expr->left, $flag, $call);

            return $left instanceof Expr ? new ($expr::class)($left, $expr->right, $expr->getAttributes()) : null;
        }

        return null;
    }

    /**
     * Where a node was written, without the comments attached to it.
     *
     * @return array<string, mixed>
     */
    private function linesOf(Node $node): array
    {
        return array_diff_key($node->getAttributes(), ['comments' => true]);
    }
}
