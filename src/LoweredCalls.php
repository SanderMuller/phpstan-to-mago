<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reads the older spellings of PHP 8's string predicates as the predicates they stand for.
 *
 *     substr_compare($name, 'Trait', -strlen('Trait')) === 0    str_ends_with($name, 'Trait')
 *     strncmp($name, 'Abstract', strlen('Abstract')) !== 0      ! str_starts_with($name, 'Abstract')
 *     Strings::contains($text, 'Route')                         str_contains($text, 'Route')
 *
 * The sibling of {@see FlagLoops}, and here for the same reason: a package that writes the right-hand column
 * and supports PHP 7 publishes the left-hand one, so without this the same rule is translated from one release
 * and refused from the next.
 *
 * The length has to be the length of the very needle being compared. `strncmp($name, 'Abstract', 3)` asks a
 * different question and is left alone, as is an empty needle, which `substr_compare()` answers the other way
 * round from `str_ends_with()`.
 */
final class LoweredCalls extends NodeVisitorAbstract
{
    public function leaveNode(Node $node): ?Expr
    {
        if ($node instanceof StaticCall) {
            return $this->contains($node);
        }

        if (! $node instanceof Identical && ! $node instanceof NotIdentical
            || ! $node->left instanceof FuncCall
            || ! $node->right instanceof Int_
            || $node->right->value !== 0
        ) {
            return null;
        }

        $predicate = $this->predicate($node->left);
        if (! $predicate instanceof FuncCall) {
            return null;
        }

        return $node instanceof Identical ? $predicate : new BooleanNot($predicate, $node->getAttributes());
    }

    private function contains(StaticCall $call): ?FuncCall
    {
        if (! $call->class instanceof Name
            || $call->class->getLast() !== 'Strings'
            || ! $call->name instanceof Identifier
            || $call->name->toString() !== 'contains'
            || count($call->args) !== 2
        ) {
            return null;
        }

        return new FuncCall(new Name('str_contains', $call->class->getAttributes()), $call->args, $call->getAttributes());
    }

    private function predicate(FuncCall $call): ?FuncCall
    {
        $written = $call->name instanceof Name ? $call->name->toLowerString() : null;
        if (! in_array($written, ['substr_compare', 'strncmp'], true) || count($call->args) !== 3) {
            return null;
        }

        [$haystack, $needle, $length] = $call->args;
        if (! $haystack instanceof Arg || ! $needle instanceof Arg || ! $length instanceof Arg) {
            return null;
        }

        $measured = $length->value;
        if ($written === 'substr_compare') {
            // Counted back from the end, which is what makes it a question about the suffix.
            $measured = $measured instanceof UnaryMinus ? $measured->expr : null;
        }

        if (! $measured instanceof Expr || ! $this->isLengthOf($measured, $needle->value)) {
            return null;
        }

        $name = $written === 'substr_compare' ? 'str_ends_with' : 'str_starts_with';

        return new FuncCall(new Name($name, $call->name->getAttributes()), [$haystack, $needle], $call->getAttributes());
    }

    /** `strlen(<the needle>)`, compared as written, for a needle that is not the empty literal. */
    private function isLengthOf(Expr $length, Expr $needle): bool
    {
        if (! $length instanceof FuncCall
            || ! $length->name instanceof Name
            || $length->name->toLowerString() !== 'strlen'
            || count($length->args) !== 1
            || ! $length->args[0] instanceof Arg
            || ($needle instanceof String_ && $needle->value === '')
        ) {
            return false;
        }

        $printer = new Standard();

        return $printer->prettyPrintExpr($length->args[0]->value) === $printer->prettyPrintExpr($needle);
    }
}
