<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago\Runtime;

use Mago\Sdk\Analyzer\Metadata\FunctionLikeMetadata;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Analyzer\Type\CallableType;
use Mago\Sdk\Analyzer\Type\DerivedType;
use Mago\Sdk\Analyzer\Type\DerivedTypeKind;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Analyzer\Type\ScalarType;
use Mago\Sdk\Analyzer\Type\ScalarTypeKind;
use Mago\Sdk\Analyzer\Type\SimpleAtomicType;
use Mago\Sdk\Analyzer\Type\SimpleAtomicTypeKind;
use Mago\Sdk\Analyzer\Type\StringType;

/**
 * Whether an inferred type is something PHP can call, which is `$type->isCallable()->yes()`.
 *
 * Beside {@see Types} rather than in it because the question has a shape of its own: it is asked per atomic, it
 * reaches the codebase for two of the answers, and nothing else reads its parts.
 */
final class Callables
{
    /**
     * Whether an inferred type is callable, which is `$type->isCallable()->yes()`.
     *
     * Mago models a type as its atomic parts, and a callable is one of them. A closure object is a named object
     * rather than a `CallableType`, so it is matched by name — that is the shape `Closure::fromCallable()` and a
     * closure literal both produce.
     *
     * **Every atomic except null, and at least one.** Not the union rule {@see Types::typeIsBoolean()} follows, and the
     * difference is the caller's: `CallableTypeAnalyzer::isClosureOrCallableType()` runs
     * `TypeCombinator::removeNull()` over the type *before* asking `isCallable()->yes()`. So a null in the
     * union is discarded and anything else in it is not.
     *
     * Both halves were measured, in opposite directions, and one reading of this satisfied neither:
     *
     * - *Any* atomic was too loose. `nesbot/carbon`'s `Rounding.php` declares
     *   `callable|string $function = 'round'` and calls `$function(..)`. `removeNull` takes nothing away,
     *   `callable|string` is `maybe`, and the rule reports; answering on the first callable atomic stayed
     *   silent.
     * - *Every* atomic was too strict. Seven Laravel sites call a `?Closure` with no null guard —
     *   `Builder::findOr()` is one — so mago's type is `Closure|null` where PHPStan's, after `removeNull`,
     *   is `Closure`. Counting the null made the port report where the rule does not.
     */
    public static function typeIsCallable(NodeAnalysisContext $context, ?Type $type): bool
    {
        if (! $type instanceof Type || $type->atomicTypes === []) {
            return false;
        }

        $callable = false;
        foreach ($type->atomicTypes as $atomic) {
            if ($atomic instanceof SimpleAtomicType && $atomic->kind === SimpleAtomicTypeKind::Null) {
                continue;
            }

            if (! self::isCallableAtomic($context, $atomic)) {
                return false;
            }

            $callable = true;
        }

        return $callable;
    }

    /** A closure object is a named object rather than a `CallableType`, which is what both spellings produce. */
    private static function isCallableAtomic(NodeAnalysisContext $context, object $atomic): bool
    {
        return $atomic instanceof CallableType
            || ($atomic instanceof NamedObjectType && strcasecmp(ltrim($atomic->name, '\\'), 'Closure') === 0)
            || self::objectDeclaresInvoke($context, $atomic)
            || self::stringIsRefinedToCallable($atomic)
            || self::intersectionHoldsACallable($context, $atomic)
            || self::literalNamesACallable($context, self::literalStringOfAtomic($atomic));
    }

    /**
     * An intersection with a callable among its members, which is a value that is that callable and more.
     *
     * Mago 1.68 narrows `callable|string` under `is_callable()` to three atomics where 1.50 gave two: the
     * refined string, the callable, and `string & callable` as a {@see DerivedType}. Every one of them is
     * callable, so an unread third turned the whole union into "not callable" and a rule exempting a callable
     * reported it.
     *
     * One member is enough because the value satisfies all of them, where a union needs every arm.
     */
    private static function intersectionHoldsACallable(NodeAnalysisContext $context, object $atomic): bool
    {
        if (! $atomic instanceof DerivedType || $atomic->kind !== DerivedTypeKind::Intersection) {
            return false;
        }

        foreach ($atomic->operands as $operand) {
            if (self::typeIsCallable($context, $operand)) {
                return true;
            }
        }

        foreach ($atomic->intersections as $member) {
            if (self::isCallableAtomic($context, $member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An object whose class declares `__invoke`, which PHP calls and PHPStan reports as callable.
     *
     * Mago types `(callable)|Processor` and `(callable)|Plain` identically — `NamedObjectType | CallableType`
     * either way — so the type alone cannot say whether the object arm is invokable. The codebase can, and
     * `Reflect::methodExists()` is the same lookup the mixin walk already uses, so an inherited or trait
     * `__invoke` answers here too.
     *
     * Found by the corpus sweep on `monolog`, whose processors are
     * `array<(callable(LogRecord): LogRecord)|ProcessorInterface>` and whose `ProcessorInterface` declares
     * `__invoke`. Three sites, and the port reported all three while PHPStan exempted them.
     *
     * `Closure` is still matched by name above rather than through this: it is the one class where the answer
     * is a language fact rather than a codebase lookup, and a corpus that cannot resolve `Closure` would
     * otherwise silently start reporting every closure call.
     */
    private static function objectDeclaresInvoke(NodeAnalysisContext $context, object $atomic): bool
    {
        return $atomic instanceof NamedObjectType
            && Reflect::methodExists($context, $atomic->name, '__invoke');
    }

    /**
     * A `callable-string`, which is what `is_callable()` narrowing produces for a string it cannot resolve.
     *
     * PHPStan spells it `CallableStringType` and answers `isCallable()` yes for it. Mago spells it as a
     * `ScalarType` of kind `String` carrying `callable: true` on its `StringType` refinement, and
     * `ScalarType::__toString()` renders only the kind — so a `callable-string` and a plain `string` render
     * identically, and the flag is the only thing that distinguishes them.
     *
     * Measured rather than inferred, because a probe reading the rendering said the opposite.
     * `ReadsTheCallableStringRefinementTest` asserts the flag at six starting types, with `is_string` as the
     * row where it must stay false.
     */
    private static function stringIsRefinedToCallable(object $atomic): bool
    {
        if (! $atomic instanceof ScalarType || $atomic->kind !== ScalarTypeKind::String) {
            return false;
        }

        return $atomic->refinement instanceof StringType && $atomic->refinement->callable;
    }

    /**
     * Whether a literal string is one PHP could call, which is what `ConstantStringType::isCallable()` says.
     *
     * A string is not a shape the rule's exemption looked at until a corpus said otherwise: Laravel's
     * `Pluralizer` loops `['mb_strtolower', 'mb_strtoupper', 'ucfirst', 'ucwords']` and calls `$function(..)`,
     * where PHPStan's type is a union of four constant strings, every one of them callable, so
     * `isCallable()->yes()` and the rule declines. The port answered no for a string and reported both calls.
     *
     * The clauses are the original's, read out of `phpstan.phar` rather than inferred from the name, because
     * only its `Yes` exempts and it has three ways of not saying yes:
     *
     * - a function name, which is a plain existence check
     * - `Class::method` where the class is known and the method exists — and, from PHP 8.0, only when that
     *   method is static. `supportsCallableInstanceMethods()` is `versionId < 80000`, so on anything this
     *   package supports `'Widget::instanceMethod'` is *not* callable
     * - anything else is `No`, or `Maybe` for an unknown class or a missing method on a non-final one, and a
     *   maybe reports
     *
     * `Mixins::declaringMethod()` answers the method half, because PHPStan asks `hasMethod()` here too and a
     * `@mixin` on the named class supplies methods for it as much as anywhere else.
     */
    /**
     * The literal behind one string atomic, or null when it is not one literal string.
     *
     * A literal string is not a `StringType` beside the others: it is a `ScalarType` of kind `String` whose
     * *refinement* is the `StringType` carrying the value, and the type renders as plain `string` either way.
     * Testing `$atomic instanceof StringType` therefore matched nothing at all — measured, because the clause
     * written that way changed no finding on a probe holding four shapes it should have closed.
     *
     * {@see Types::constantStringsOf()} reads the same structure for a whole type; this is the one-atomic form,
     * because the callable question is asked per atomic and a union has to answer for each.
     */
    private static function literalStringOfAtomic(object $atomic): ?string
    {
        if (! $atomic instanceof ScalarType || $atomic->kind !== ScalarTypeKind::String) {
            return null;
        }

        $refinement = $atomic->refinement;

        return $refinement instanceof StringType && is_string($refinement->literalValue) ? $refinement->literalValue : null;
    }

    private static function literalNamesACallable(NodeAnalysisContext $context, ?string $literal): bool
    {
        if ($literal === null || $literal === '') {
            return false;
        }

        if ($context->codebase->functionExists($literal)) {
            return true;
        }

        // The original's own pattern, which is stricter than `str_contains($literal, '::')`: one identifier,
        // then `::`, then one identifier, and nothing else. `'Widget::a::b'` and `'$var::method'` are not
        // callable spellings and must not be read as one.
        if (preg_match('#^([a-zA-Z_\x7f-\xff\\\\][a-zA-Z0-9_\x7f-\xff\\\\]*)::([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)$#', $literal, $matches) !== 1) {
            return false;
        }

        $method = Mixins::declaringMethod($context->codebase, $matches[1], $matches[2]);

        // `FunctionLikeMetadata->static`, not `flags->contains(MetadataFlags::STATIC)`. The flag exists and
        // is documented and reads false for a `public static function` — probed on this control, where the
        // method was found and the bit was not set. Reaching for the bit is the obvious move and it would
        // have made every `'Class::staticMethod'` report.
        return $method instanceof FunctionLikeMetadata && $method->static;
    }
}
