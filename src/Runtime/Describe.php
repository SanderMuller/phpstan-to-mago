<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago\Runtime;

use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Analyzer\Type\AnyObjectType;
use Mago\Sdk\Analyzer\Type\AtomicType;
use Mago\Sdk\Analyzer\Type\CallableType;
use Mago\Sdk\Analyzer\Type\EnumType;
use Mago\Sdk\Analyzer\Type\GenericParameterType;
use Mago\Sdk\Analyzer\Type\IntegerType;
use Mago\Sdk\Analyzer\Type\IterableType;
use Mago\Sdk\Analyzer\Type\KeyedArrayType;
use Mago\Sdk\Analyzer\Type\ListType;
use Mago\Sdk\Analyzer\Type\MixedType;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Analyzer\Type\ObjectWithMethodType;
use Mago\Sdk\Analyzer\Type\ReferenceType;
use Mago\Sdk\Analyzer\Type\ResourceType;
use Mago\Sdk\Analyzer\Type\ScalarType;
use Mago\Sdk\Analyzer\Type\ScalarTypeKind;
use Mago\Sdk\Analyzer\Type\SimpleAtomicType;

/**
 * An inferred type as PHPStan's `describe(VerbosityLevel::typeOnly())` writes it.
 *
 * 27 rule classes in the installed packages interpolate a rendered type into their message, so a port that
 * renders differently is wrong in the way a reader notices first. `Type::__toString()` is the obvious
 * candidate and is not good enough: measured over 243822 types at the positions those rules read from,
 * **22868 — 9.38 % — render differently**. A generic loses its parameters (14003), an intersection collapses
 * to its first member (6395), and a nullable scalar comes back with its members reversed (2595).
 *
 * So this renders from `Type::$atomicTypes`, which still carries all three. It is built to be *total*,
 * because a rule interpolating a type cannot refuse half way through an analysis: an atomic kind with no
 * branch here falls back to that atomic's own `__toString()` rather than to nothing, and
 * {@see DescribesTypesLikePhpstanTest} gates the set of kinds that have a branch against the 24 a real
 * corpus reaches.
 *
 * @see tests/Support/run-render-census.php for the counts, which are re-runnable
 */
final class Describe
{
    /**
     * The keyword PHPStan prints for each scalar kind.
     *
     * `ClassLikeString` is `string` here rather than `class-string`, because `typeOnly()` prints the former:
     * measured, `Foo::class` describes as `string` and its atomic is a `ClassLikeString`.
     */
    private const array SCALARS = [
        'Scalar' => 'scalar',
        'Numeric' => 'numeric',
        // **`(int|string)`, parenthesised.** PHPStan has no `array-key` atomic: a key-shaped `int|string`
        // is a `BenevolentUnionType`, whose `describe()` is `'(' . parent::describe($level) . ')'` --
        // phar `src/Type/BenevolentUnionType.php:38`. Five rows on `vendor/symfony/console` printed
        // `array-key` against `(int|string)`, in the whole-type and array-value positions.
        //
        // Measured for a benevolent union only. A non-benevolent `int|string` that mago also spells
        // `ArrayKey` would be over-parenthesised here, and no row says whether one exists -- the fires gate
        // is what would catch it, having caught the last over-render in this class.
        'ArrayKey' => '(int|string)',
        'Boolean' => 'bool',
        'Integer' => 'int',
        'Float' => 'float',
        'String' => 'string',
        'ClassLikeString' => 'string',
    ];

    /** The keyword for each of the four kinds that carry nothing but a name. */
    private const array SIMPLE = [
        'Never' => 'never',
        'Null' => 'null',
        'Void' => 'void',
        'Placeholder' => 'mixed',
    ];

    /**
     * A type as text, or null when there is no type.
     *
     * **Union members are ordered the way PHPStan orders them, and that order is derived rather than
     * guessed.** `UnionTypeHelper::sortTypes()` in `phpstan.phar` is the authority; the reachable part of its
     * comparator is reproduced in {@see compareMembers()}. Keeping Mago's own order with `null` moved last
     * was what this did before, and the docblock claimed that placement was *the whole* of the divergence —
     * the corpus differential then printed 18 union-order mismatches beyond it, `int|false` against
     * `false|int` among them.
     *
     * This reorders and renders nothing differently, so it changes no emitted byte: a plugin calls
     * `Support::describeType()` and the ordering happens inside the runtime.
     *
     * No empty-union fallback, because there is no empty union: the SDK declares `$atomicTypes` as
     * `non-empty-list<AtomicType>`, so the loop below always yields a member. The `(string) $type` fallback
     * this replaced was unreachable for the same reason and only looked live because it tested an array
     * built from two halves.
     */
    public static function type(?Type $type): ?string
    {
        if (! $type instanceof Type) {
            return null;
        }

        $members = [];
        foreach ($type->atomicTypes as $atomic) {
            $members[] = [$atomic, self::atomic($atomic)];
        }

        usort($members, self::compareMembers(...));

        return implode('|', array_values(array_unique(array_map(
            static fn (array $member): string => count($members) > 1 && $member[0] instanceof CallableType
                // **A callable inside a union is parenthesised**, which `UnionType::describe()`'s own
                // `joinTypes` does for a `ClosureType`, a `CallableType` and a template union. Twelve of the
                // fifty-two message divergences on a second corpus were `(callable)|null` against
                // `callable|null`, and the first corpus printed none of them -- a union with a callable
                // member never occurs in `nikic/php-parser`, which is why one tree was not enough.
                ? '(' . $member[1] . ')'
                : $member[1],
            $members,
        ))));
    }

    /**
     * One step of PHPStan's union ordering, for the members this renderer can produce.
     *
     * Read off `UnionTypeHelper::sortTypes()` and reduced to the cases reachable here. Its full comparator
     * also orders accessory types, constant arrays by emptiness, enum cases by `Class::CASE` and integer
     * ranges by their minimum; none of those is a member this renderer emits distinctly, so reproducing them
     * would be writing against a shape nothing produces.
     *
     * The three that are reachable, in the original's order of precedence:
     *
     * - **`null` last.** The one rule this already had.
     * - **A boolean carrying a literal after everything else.** `ConstantBooleanType` sorts last but for
     *   null, which is why the original writes `int|false` where Mago's own order gives `false|int`.
     * - **A literal scalar before a non-literal one**, which is `ConstantScalarType` against the rest — and
     *   it comes *after* the boolean rule, because a literal `false` is both and the boolean rule wins.
     *
     * Everything else falls to the original's own tail: compare the rendered text case-insensitively, then
     * binary as the tie-break. That is what puts a union of class names in alphabetical order.
     *
     * @param array{0: mixed, 1: string} $a
     * @param array{0: mixed, 1: string} $b
     */
    private static function compareMembers(array $a, array $b): int
    {
        // **Each rule is asked in both directions before the next rule is asked at all**, because the
        // original's comparator is a chain of early returns and its order is the precedence. Nesting these
        // the other way round -- every rule for `($a, $b)`, then every rule for `($b, $a)` -- builds a
        // comparator that is not antisymmetric, and this did: for `null` against `true` the null rule fired
        // and put null last, while for `true` against `null` the null rule did not apply and the *boolean*
        // rule fired and put true last. Two contradictory answers for one pair, so the result depended on
        // which side `usort()` happened to pass first, and `(callable)|true|null` came out
        // `(callable)|null|true`.
        $rules = [
            // `null` last, checked before everything else: `sortTypes()` returns on a `NullType` at its
            // first two lines, above the accessory and boolean rules -- phar `UnionTypeHelper.php:29`.
            [static fn (array $m): bool => $m[1] === 'null', 1],
            // A boolean carrying a literal after everything but null, which is `ConstantBooleanType` and is
            // why the original writes `int|false` where mago's own order gives `false|int`.
            [static fn (array $m): bool => self::isLiteralBoolean($m[0]), 1],
            // A literal scalar *before* a non-literal one, and after the boolean rule: a literal `false` is
            // both, and the boolean rule wins because it is asked first.
            [static fn (array $m): bool => self::isLiteralScalar($m[0]), -1],
        ];

        foreach ($rules as [$holds, $sign]) {
            $left = $holds($a);
            if ($left !== $holds($b)) {
                return $left ? $sign : -$sign;
            }
        }

        // Two ranges order by their lower bound, which is `sortTypes()`'s own rule for a pair of
        // `IntegerRangeType`: `($a->getMin() ?? PHP_INT_MIN) <=> ($b->getMin() ?? PHP_INT_MIN)`. Without it a
        // union of ranges came out in mago's order -- `int<398, max>|int<min, 396>` against the original's
        // `int<min, 396>|int<398, max>` -- which the rendered-text tail cannot fix, because `<` sorts before
        // a digit.
        $left = self::rangeMinimum($a[0]);
        $right = self::rangeMinimum($b[0]);
        if ($left !== null && $right !== null && $left !== $right) {
            return $left <=> $right;
        }

        // The original's tail: `strcasecmp` on the rendering, tie-broken by a binary compare so the order is
        // total rather than merely consistent.
        $insensitive = strcasecmp($a[1], $b[1]);

        return $insensitive !== 0 ? $insensitive : $a[1] <=> $b[1];
    }

    /** The lower bound of a scalar narrowed to an integer range, or null where the atomic is not one. */
    private static function rangeMinimum(mixed $atomic): ?int
    {
        if (! $atomic instanceof ScalarType || ! $atomic->refinement instanceof IntegerType) {
            return null;
        }

        // `PHP_INT_MIN` for an open lower bound, which is what the original's comparator substitutes.
        return $atomic->refinement->minimum ?? PHP_INT_MIN;
    }

    /** Whether an atomic is a boolean narrowed to `true` or `false`, which sorts last but for `null`. */
    private static function isLiteralBoolean(mixed $atomic): bool
    {
        return $atomic instanceof ScalarType
            && $atomic->kind === ScalarTypeKind::Boolean
            && is_bool($atomic->refinement);
    }

    /** Whether an atomic is a scalar narrowed to one written value, which sorts before one that is not. */
    private static function isLiteralScalar(mixed $atomic): bool
    {
        return $atomic instanceof ScalarType && $atomic->refinement !== null;
    }

    /** One atomic, with any intersection it carries joined onto it. */
    private static function atomic(AtomicType $atomic): string
    {
        $rendered = self::head($atomic);
        foreach (self::intersections($atomic) as $intersection) {
            $rendered .= '&' . self::head($intersection);
        }

        return $rendered;
    }

    /**
     * The intersection members an atomic carries, which `Type::__toString()` drops.
     *
     * Read defensively: only some atomic classes declare the property, and a renderer that has to be total
     * cannot assume which.
     *
     * @return list<AtomicType>
     */
    private static function intersections(AtomicType $atomic): array
    {
        $intersections = get_object_vars($atomic)['intersections'] ?? null;
        if (! is_array($intersections)) {
            return [];
        }

        return array_values(array_filter($intersections, static fn (mixed $i): bool => $i instanceof AtomicType));
    }

    /**
     * One atomic without its intersections.
     *
     * The `default` arm is the fallback the totality argument rests on: an atomic kind nobody has mapped
     * renders as the SDK renders it, which is a name rather than a blank. A kind reaching it is a gap the
     * test names, not a crash a rule suffers.
     */
    private static function head(AtomicType $atomic): string
    {
        return match (true) {
            $atomic instanceof ScalarType => self::scalar($atomic),
            $atomic instanceof SimpleAtomicType => self::keyword(self::SIMPLE, $atomic->kind->name),
            // `$this(Foo)` where the type is `$this` rather than merely a `Foo`, which is
            // `ThisType::describe()`'s own shape. `NamedObjectType` carries the distinction on `isThis` and
            // this dropped it, so three of the seventeen divergences left after the range work were a port
            // that rendered the class where the original marked the receiver.
            $atomic instanceof NamedObjectType => $atomic->isThis ? '$this(' . $atomic->name . ')' : $atomic->name,
            $atomic instanceof EnumType => $atomic->name,
            $atomic instanceof GenericParameterType => $atomic->name,
            $atomic instanceof ReferenceType => $atomic->name ?? (string) $atomic,
            $atomic instanceof ObjectWithMethodType => 'object',
            $atomic instanceof AnyObjectType => 'object',
            $atomic instanceof MixedType => 'mixed',
            $atomic instanceof CallableType => 'callable',
            $atomic instanceof ResourceType => 'resource',
            // An array is parameterised at every verbosity, which this rendered as bare `array` until the
            // corpus differential printed `array<PhpParser\Comment>` against it. `ArrayType::describe()` in
            // the phar is `$level->handle($valueHandler, $valueHandler, ..)` -- the value and type-only
            // handlers are the same closure -- and that closure drops a key only when the key carries
            // nothing, which is what makes `array<Value>` the one-parameter form rather than a shorthand.
            $atomic instanceof KeyedArrayType => self::keyedArray($atomic),
            // The two generics `typeOnly()` still parameterises. `list<Thing>` is the shape a rule quotes;
            // `Type::__toString()` prints `list` and drops the element, which is 14003 of the 22868 sites.
            $atomic instanceof ListType => self::list($atomic),
            $atomic instanceof IterableType => 'iterable<' . self::type($atomic->keyType) . ', ' . self::type($atomic->valueType) . '>',
            default => (string) $atomic,
        };
    }

    /**
     * A list, parameterised only where its element carries something.
     *
     * `IntersectionType::describe()` writes `('list') . $valueTypeDescription` and leaves the parameter off
     * when `$isMixedValueType` -- a `MixedType` that is not an *explicit* mixed -- phar
     * `src/Type/IntersectionType.php:423`. Three rows on `vendor/symfony/console` printed `list<mixed>`
     * against the original's bare `list`.
     *
     * `never` is deliberately not in that condition, so `list<never>` keeps its parameter. This class had
     * `never` in the equivalent array condition on a guess; the line above is what licenses removing it.
     *
     * **The mechanism cannot be closed in both directions, because the field it turns on is not in mago's
     * model.** PHPStan's condition is an *implicit* mixed -- `!$valueType->isExplicitMixed()` on the same
     * line -- so a `list<mixed>` someone wrote keeps its parameter where an inferred one drops it.
     * `MixedType` carries `issetFromLoop`, `nonNull`, `empty` and `truthiness`, and nothing that separates
     * the two, so both arrive here identical. Dropping the parameter is the majority direction and it is a
     * trade rather than a fix: three rows moved to agreement and one moved away, an explicit `list<mixed>`
     * the port now prints as `list`. The same limitation already stood on the array side above, where
     * `array<string, mixed>` and `array<mixed, mixed>` print as bare `array`.
     */
    private static function list(ListType $atomic): string
    {
        $element = self::type($atomic->elementType);

        return in_array($element, [null, 'mixed'], true) ? 'list' : 'list<' . $element . '>';
    }

    /**
     * An array with whatever parameters it carries, the way `ArrayType::describe()` writes them.
     *
     * Three forms, and the condition is the *key* rather than the value: a key that carries nothing gives the
     * one-parameter form, and an array carrying neither gives the bare word. PHPStan's own test is an
     * implicit `mixed` or a `never` key; mago spells an unparameterised side as null, so null is what stands
     * in for it here — and where that mapping is wrong the differential says so, which is how the bare
     * `array` this replaced was found.
     */
    private static function keyedArray(KeyedArrayType $atomic): string
    {
        // `mixed` counts as carrying nothing, not just null. `ArrayType::describe()` gives the bare word
        // only when the key *and* the item are an implicit `mixed` (or `never`), and mago spells a bare
        // `array`'s value as `mixed` rather than leaving it unset -- so testing null alone rendered
        // `array<mixed>` and broke five fires-gate pairs that had been agreeing. The gate caught it in the
        // opposite direction from the differential, which had wanted *more* detail here.
        $value = $atomic->valueType instanceof Type ? self::type($atomic->valueType) : null;
        if (in_array($value, [null, 'mixed'], true)) {
            return 'array';
        }

        // An `ArrayKey` key is how mago spells a key that carries nothing, where PHPStan spells it an
        // implicit `mixed` and drops it — so this is the one-parameter form's real condition, and reading
        // null for it was a guess the differential corrected: it printed `array<array-key, PhpParser\Comment>`
        // against the original's `array<PhpParser\Comment>` on thirteen rows.
        //
        // **Read as the atomic rather than as its rendering.** This compared `self::type()` against the
        // string `'array-key'` until that rendering became `(int|string)` below, at which point a comparison
        // against a rendered name would have silently stopped matching and put the key back into every
        // array. A branch on a rendering breaks when the rendering changes and says nothing about it.
        if (self::isArrayKey($atomic->keyType)) {
            return 'array<' . $value . '>';
        }

        $key = $atomic->keyType instanceof Type ? self::type($atomic->keyType) : null;

        return $key === null
            ? 'array<' . $value . '>'
            : 'array<' . $key . ', ' . $value . '>';
    }

    /** Whether a type is exactly mago's `array-key`, read off the atomic rather than off its rendering. */
    private static function isArrayKey(?Type $type): bool
    {
        if (! $type instanceof Type || count($type->atomicTypes) !== 1) {
            return false;
        }

        $atomic = $type->atomicTypes[array_key_first($type->atomicTypes)];

        return $atomic instanceof ScalarType && $atomic->kind === ScalarTypeKind::ArrayKey;
    }

    /**
     * An integer, with its range where it has one.
     *
     * `int<%s, %s>` with `min` and `max` for an open end, which is `IntegerRangeType::describe()` verbatim.
     * An integer with neither bound is the plain word, because PHPStan builds a range type only where a bound
     * exists — `fromInterval()` answers a plain `IntegerType` for two nulls.
     */
    private static function integer(IntegerType $atomic): string
    {
        // Two ways a range is not written as one, both from `IntegerRangeType::fromInterval()`: neither
        // bound gives a plain `IntegerType`, and **equal bounds give a `ConstantIntegerType`**, which
        // `describe()` renders as `int` at type-only verbosity and as the number at value verbosity. So
        // `int<0, 0>` is a shape PHPStan cannot print, and rendering it was this port reading *more* than the
        // original said -- nine of the seventeen divergences left after the range work.
        if ($atomic->minimum === null && $atomic->maximum === null) {
            return 'int';
        }

        if ($atomic->minimum !== null && $atomic->minimum === $atomic->maximum) {
            return 'int';
        }

        return 'int<' . ($atomic->minimum ?? 'min') . ', ' . ($atomic->maximum ?? 'max') . '>';
    }

    /**
     * A scalar, and the one place a literal survives `typeOnly()`.
     *
     * PHPStan prints `true` and `false` rather than `bool`, and nothing else: a literal string prints as
     * `string` and a literal int as `int`, which is why only the boolean refinement is read here.
     */
    private static function scalar(ScalarType $atomic): string
    {
        if ($atomic->kind === ScalarTypeKind::Boolean && is_bool($atomic->refinement)) {
            return $atomic->refinement ? 'true' : 'false';
        }

        // **A range lives on the scalar's refinement, not on an atomic of its own.**
        // `ScalarType::$refinement` is declared `bool|IntegerType|FloatType|StringType|ClassLikeStringType|null`,
        // so an `int<0, 16>` arrives as an Integer-kinded scalar carrying an `IntegerType` with the bounds --
        // a match arm on `IntegerType` never sees it, because the scalar arm is checked first and there is no
        // bare `IntegerType` atomic to reach. Found by the differential: adding the arm alone moved 0 of the
        // 46 rows it was written for.
        if ($atomic->refinement instanceof IntegerType) {
            return self::integer($atomic->refinement);
        }

        return self::keyword(self::SCALARS, $atomic->kind->name);
    }

    /**
     * A kind's keyword, or its own name for one the table does not know.
     *
     * The tables cover every kind the installed SDK has. The fallback is for a kind a later one adds, which is
     * an answer the emitted plugin meets in a consumer's project rather than here.
     *
     * @param array<string, string> $keywords
     */
    private static function keyword(array $keywords, string $kind): string
    {
        return $keywords[$kind] ?? strtolower($kind);
    }
}
