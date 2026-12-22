<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Greater;
use PhpParser\Node\Expr\BinaryOp\GreaterOrEqual;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\BinaryOp\Smaller;
use PhpParser\Node\Expr\BinaryOp\SmallerOrEqual;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast\Bool_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Finally_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ObjectType;
use Sandermuller\PhpstanToMago\Runtime\Truthiness;

/**
 * Statement and expression translation: two of `Transpiler`'s four jobs, and they cannot be separated.
 *
 * The split `CLAUDE.md` describes is four ways. Three are reachable by extraction — orchestration stays in
 * `Transpiler`, emission is {@see Emitter}, and everything else is here. The fourth boundary, between
 * statements and expressions, is not: inlining a helper translates *statements* from inside expression
 * resolution, and a loop body translates *expressions* from inside statement translation. Taking the
 * transitive closure of either entry point yields the same set of methods. Separating them is a design
 * change to how helpers are inlined, not a move.
 *
 * Orchestration reaches this class through the entry points below and this class reaches back into
 * orchestration not at all — which is what makes the cut a cut.
 *
 * @phpstan-import-type Descriptor from Transpiler
 * @phpstan-import-type Declaration from Transpiler
 * @phpstan-import-type RecordFields from Transpiler
 * @phpstan-import-type RecordField from Transpiler
 */
final readonly class Translator
{
    public function __construct(
        private TranslationContext $context,
        private Emitter $emitter,
        private string $file,
    ) {}

    /**
     * Stands in for a Rust expression that does not exist, on a descriptor only the PHP target ever reads.
     *
     * A comment rather than a plausible identifier on purpose: if one of these ever reaches emitted Rust, the
     * generated crate fails to compile instead of quietly analysing the wrong thing.
     */
    private const string PHP_ONLY = '/* PHP target only */';

    /**
     * A runaway backstop, not a shape limit: real recursion is caught by name above, so reaching this means
     * a chain long enough that the emitted expression would be unreadable anyway.
     */
    private const int INLINE_DEPTH_LIMIT = 24;

    /**
     * A member name written literally.
     *
     * `$object->$method()` and `Foo::{$name}` put an expression here rather than a name, and casting
     * that to string is a TypeError rather than a useful answer. The vocabulary has nothing to say
     * about a dynamic name, so this refuses instead of crashing.
     */
    public function memberName(Node|string $name, int $line): string
    {
        if (is_string($name) || $name instanceof Identifier || $name instanceof Name) {
            return (string) $name;
        }

        throw new Refusal('dynamic member name', $line);
    }

    /**
     * What a construct is, in the terms whoever has to support it would look it up by.
     *
     * `Expr_MethodCall` names php-parser's class, which is the same answer for every method call there is.
     * Seventeen rules across four packages refused with exactly that string, so the largest single gap in the
     * tool read as one unknown instead of the several named ones it turned out to be. `->getVariants()` is a
     * thing to go and support; a node class is not.
     */
    private function describe(Node $node): string
    {
        return match (true) {
            $node instanceof MethodCall => $this->receiverLabel($node->var) . '->' . $this->memberLabel($node->name) . '()',
            $node instanceof NullsafeMethodCall => $this->receiverLabel($node->var) . '?->' . $this->memberLabel($node->name) . '()',
            $node instanceof StaticCall => $this->classLabel($node->class) . '::' . $this->memberLabel($node->name) . '()',
            $node instanceof FuncCall => $this->memberLabel($node->name) . '()',
            $node instanceof PropertyFetch => '->' . $this->memberLabel($node->name),
            $node instanceof NullsafePropertyFetch => '?->' . $this->memberLabel($node->name),
            $node instanceof ClassConstFetch => $this->classLabel($node->class) . '::' . $this->memberLabel($node->name),
            default => $node->getType(),
        };
    }

    /**
     * Who a call was made on, so two calls spelled the same are not read as one capability.
     *
     * The same fix {@see noIterationRefusal} carries, one label over. `->getFunction()` named two unrelated
     * calls: `$scope->getFunction()`, which is the function a node sits in and is mapped, and
     * `$this->reflectionProvider->getFunction($name, $scope)`, which resolves a function the code names and
     * is not. Five rules refused under the shared spelling, and sizing the work from it sent a reader to the
     * mapped one twice — the census's own header warns about a shared outer phrase, and this is the inner
     * text being shared while the receiver differs.
     *
     * Only two receivers, and an arbitrary local is deliberately not one of them. Naming every local split
     * `->getLine()` four ways — `$classConst`, `$param`, `$property`, `$node` — which is one capability under
     * four names the rule author happened to pick, and the point of a label is to be comparable across rules.
     * A property of `$this` is the rule's own collaborator, and `$scope` and `$node` are the two parameters
     * every `processNode()` receives, so all three mean the same thing wherever they appear.
     */
    private const array NAMED_RECEIVERS = ['scope', 'node'];

    private function receiverLabel(Expr $receiver): string
    {
        if ($receiver instanceof Variable && in_array($receiver->name, self::NAMED_RECEIVERS, true)) {
            return '$' . $receiver->name;
        }

        if ($receiver instanceof PropertyFetch && $this->isThis($receiver->var)) {
            return '$this->' . $this->memberLabel($receiver->name);
        }

        return '';
    }

    /**
     * What a loop variable is bound to, including the node kind its items are known to have.
     *
     * Two sources for that kind, and they are not the same fact. A list of *found* nodes carries `as` when
     * the search was for a single kind, so the answer comes from the caller. A navigated child list knows it
     * by construction -- `$node->cases` holds `SwitchCase` whatever the caller wanted -- so the answer comes
     * from the vocabulary. Without either, a field read off the loop variable misses `FIELDS` entirely and
     * falls to the generic path, which is how `$case->cond` resolved to a bare `node.cond`.
     *
     * Its own method because `translateForeach()` reached the cognitive-complexity limit with it inline.
     *
     * @param array{iter: string, item: string, itemAs?: string, phpIter?: string} $iterable
     * @param Descriptor                                                           $subject
     *
     * @return Descriptor
     */
    private function loopItem(string $variable, array $iterable, array $subject): array
    {
        $as = $subject['as'] ?? $iterable['itemAs'] ?? null;

        return ['rust' => $variable, 'kind' => $iterable['item']] + ($as === null ? [] : ['as' => $as]);
    }

    /**
     * An `if`/`elseif`/`else` chain, written as nested blocks because that is what the arms mean.
     *
     * Each `elseif` is reached only when every earlier condition was false, which a flat sequence of guards
     * does not express. Nesting is the desugaring that keeps it: `if (A) X elseif (B) Y` becomes
     * `if (A) { X } else { if (B) { Y } }`, and the backend already renders every piece -- `if-open`, `else`
     * and `block-close` are existing statement kinds.
     */
    private function translateBranchChain(If_ $stmt): void
    {
        $this->context->lines[] = new Stm(
            'if-open',
            ['condition' => $this->stripOuterParentheses($this->translateCondition($stmt->cond))],
            $this->context->indent,
        );

        $this->context->indent += 4;
        foreach ($stmt->stmts as $statement) {
            $this->translateStatement($statement);
        }
        $this->context->indent -= 4;

        $remaining = $stmt->elseifs;
        $next = array_shift($remaining);

        if ($next !== null) {
            $this->context->lines[] = new Stm('else', [], $this->context->indent);
            $this->context->indent += 4;
            $this->translateBranchChain(new If_($next->cond, [
                'stmts' => $next->stmts,
                'elseifs' => $remaining,
                'else' => $stmt->else,
            ], $next->getAttributes()));
            $this->context->indent -= 4;
        } elseif ($stmt->else instanceof Else_) {
            $this->context->lines[] = new Stm('else', [], $this->context->indent);
            $this->context->indent += 4;
            foreach ($stmt->else->stmts as $statement) {
                $this->translateStatement($statement);
            }
            $this->context->indent -= 4;
        }

        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
    }

    /**
     * Why a `foreach` cannot be translated, naming what the rule wrote rather than what it resolved to.
     *
     * The message used to be "no iteration mapped for a {kind}", where the kind is this transpiler's internal
     * name for whatever the loop subject turned out to be. `subtree` told a reader nothing: three rules refused
     * that way and all three write `foreach (... ->stmts as ...)`, which is one nameable missing capability —
     * iterating the statements of a declaration or a closure body — and not three unrelated gaps.
     *
     * `->stmts` was the whole cluster and is now built: {@see Runtime\Members::statementsOf()} reads a body's
     * top-level statements and `subtree` is iterable. Three rules moved past it in one step, which is what
     * the cluster promised, and none of them emits — each meets something else immediately. Two want a
     * predicate for a statement *kind* (`instanceof Stmt\Expression`, `instanceof Stmt\ClassConst`) and the
     * third a flag carried across loop iterations. So the capability was one thing and the rules behind it
     * are not one thing, which this comment claimed before anyone had looked.
     */
    private function noIterationRefusal(Expr $subject, string $kind): string
    {
        return sprintf('no iteration mapped for %s, which resolved to a %s', $this->describe($subject), $kind);
    }

    /**
     * What an `if` in an inlined helper is, beyond being an `if`.
     *
     * A helper is inlined as a guard chain: single-statement bodies that exit. `Stmt_If` alone read as a missing
     * statement type, and the four rules refusing that way turned out to be three different shapes — a nested
     * early `return true`, a return of a non-literal expression, and a `foreach` inside a recursive helper. The
     * body is what separates them, so the message says what it is.
     */
    private function ifShape(If_ $statement): string
    {
        $body = $statement->stmts;
        $last = $body === [] ? null : $body[count($body) - 1];

        return sprintf(
            'an if whose body is %d %s%s, which is a decision tree rather than a guard that exits',
            count($body),
            count($body) === 1 ? 'statement' : 'statements',
            $last instanceof Node ? ' ending in ' . $this->describe($last) : '',
        );
    }

    /** A member's written name, or a placeholder — this is for a message, so a dynamic name must not throw. */
    private function memberLabel(Node|string $name): string
    {
        return is_string($name) || $name instanceof Identifier || $name instanceof Name
            ? (string) $name
            : '{expr}';
    }

    private function classLabel(Node $class): string
    {
        return $class instanceof Name ? $class->getLast() : '{expr}';
    }

    public function resolveClassName(Name $name): string
    {
        $first = $name->getFirst();
        if (isset($this->context->useMap[$first])) {
            $rest = array_slice($name->getParts(), 1);

            return $this->context->useMap[$first] . ($rest === [] ? '' : '\\' . implode('\\', $rest));
        }

        return $name->toString();
    }

    private function declaresMethod(ClassLike $class, string $name): bool
    {
        foreach ($class->getMethods() as $method) {
            if ((string) $method->name === $name) {
                return true;
            }
        }

        return false;
    }

    public function findMethod(ClassLike $class, string $name): ClassMethod
    {
        foreach ($class->getMethods() as $method) {
            if ((string) $method->name === $name) {
                return $method;
            }
        }

        throw new Refusal("no $name() method");
    }

    /**
     * A `ReflectionProvider` question answered from Mago's codebase, or null when it is not one.
     *
     * The service itself has no injectable equivalent, so it is never handed to a generated plugin. What a
     * rule actually *asks* it does translate: whether a class is known, which is `classLikeExists()`. Asked
     * through the property the package wires as `@reflectionProvider`, so a rule reaching for some other
     * service still refuses by name.
     *
     * @param array<Arg> $args
     */
    private function reflectionProviderCall(MethodCall $expr, string $method, array $args): ?string
    {
        // Both spellings reach here: the rule's own `$this->reflectionProvider`, and a parameter an outer
        // inlining bound to the service — a shim passes one down through several helpers.
        if ($this->serviceArgument($expr->var, $expr->getStartLine()) !== 'reflectionProvider') {
            return null;
        }

        // `hasFunction($name, $scope)` — whether the codebase knows a function. The scope argument is how
        // PHPStan resolves a namespaced name against the current file; the helper resolves it the same way.
        if ($method === 'hasFunction' && count($args) >= 1) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a function-existence question, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->context->backend->call('function_exists', [
                '$context',
                $this->nameText($this->resolve($args[0]->value, $expr->getStartLine()), $expr->getStartLine()),
            ]);
        }

        // `$reflectionProvider->hasConstant($node->name, $scope)`. The name argument is the node the hook
        // fired for, so the helper is handed that rather than a rendered name: resolving a constant read is
        // PHP's two-step fallback, not a string comparison — see {@see Constants::constantMetadata()}.
        if ($method === 'hasConstant' && count($args) === 2) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a constant-existence question, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->context->backend->call('constant_exists', [
                '$context',
                $this->operand($this->resolve($args[0]->value, $expr->getStartLine())),
            ]);
        }

        if ($method === 'hasClass' && count($args) === 1) {
            // The name can be a literal — `hasClass(Foo::class)` — or a name read out of the analysed file by
            // `$scope->resolveName()`. The second is what the positional-flag rules do, and it is the whole
            // point of asking: the class under analysis is not known at transpile time.
            $named = $this->resolvedNameArgument($args[0]->value, $expr->getStartLine());
            if ($named !== null) {
                return $this->context->backend->call('class_exists', ['$context', $named]);
            }

            try {
                $literal = $this->classLiteral($args[0]->value, $expr->getStartLine());
            } catch (Refusal $refusal) {
                // A third spelling, and the one the mocking rules use: the name is a *value* the plugin holds
                // while it runs — a literal string the mocked type names, walked out of `getConstantStrings()`.
                // Neither a written literal nor a name read off a node, and `classExists()` takes the text
                // either way. Tried only after the literal path, because `resolve()` refuses a string literal
                // by node kind on purpose and reaching for it first cost an already-emitting rule.
                $value = Transpiler::$target === 'php' ? $this->resolve($args[0]->value, $expr->getStartLine()) : null;
                if ($value !== null && in_array($value['kind'], ['bytes', 'class-name', 'config-bytes'], true)) {
                    return $this->context->backend->call('class_exists', ['$context', $this->operand($value)]);
                }

                throw $refusal;
            }

            return $this->context->backend->call('class_exists', Transpiler::$target === 'php'
                ? ['$context', $this->context->backend->bytes($literal)]
                : ['context', $this->context->backend->bytes($literal)]);
        }

        return null;
    }

    /**
     * A name read out of the analysed file, rendered as a PHP expression, or null when the value is not one.
     *
     * Only the PHP target carries `$scope->resolveName()`, so a Rust target falls through to the literal path
     * and refuses there with the message that names the construct.
     */
    private function resolvedNameArgument(Expr $value, int $line): ?string
    {
        if (Transpiler::$target !== 'php') {
            return null;
        }

        try {
            $subject = $this->resolve($value, $line);
        } catch (Refusal) {
            return null;
        }

        // A parent class name a loop bound is the same kind of answer: a name known only at analysis time.
        return in_array($subject['kind'], ['resolved-name', 'class-name'], true) ? $this->operand($subject) : null;
    }

    /**
     * The method name a `hasMethod()`/`getMethod()` call asks about, as a descriptor.
     *
     * Written either as a literal or as the selector read off the node under analysis —
     * `$classReflection->hasMethod($node->name->name)` — so both resolve rather than only the literal.
     *
     * @param array<Arg> $args
     *
     * @return Descriptor
     */
    private function methodNameArgument(array $args, string $method, int $line): array
    {
        $args = array_values($args);
        if (! isset($args[0])) {
            throw new Refusal("{$method}() with no method name to ask about", $line);
        }

        // A written name first: `hasMethod('expects')` is a literal, and resolving one as an expression is
        // both indirect and refused — `Scalar_String` is not an access path.
        // A written name, or a constant standing for one: `hasMethod(MethodName::INVOKE)` names `__invoke`
        // through a class of constants, and the value is known here exactly as a literal would be.
        if ($args[0]->value instanceof String_ || $args[0]->value instanceof ClassConstFetch) {
            $literal = $this->rawStringLiteral($args[0]->value, $line);

            return ['rust' => $this->context->backend->bytes($literal), 'kind' => 'bytes', 'php' => $this->context->backend->bytes($literal)];
        }

        $subject = $this->resolve($args[0]->value, $line);
        // `config-bytes` is a name a loop bound from a constant list or a configured one — `$methodName` walking
        // the methods a rule treats as opaque. Still just a string at runtime.
        if (in_array($subject['kind'], ['bytes', 'class-name', 'resolved-name', 'config-bytes'], true)) {
            return $subject;
        }

        // A name read off the node is a tree part, and the question takes a string.
        if (in_array($subject['kind'], ['name-expr', 'name-selector', 'local-name'], true)) {
            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->context->backend->call('text_of', [$this->operand($subject)]),
            ];
        }

        throw new Refusal("{$method}() asked about a {$subject['kind']} rather than a method name", $line);
    }

    private function refuseCallOnService(MethodCall $expr, string $method): void
    {
        // Walked rather than checked one level down: `$this->reflectionProvider->getClass(..)->isFinal()`
        // fails on `isFinal()`, and naming that says nothing about why. The service at the root of the chain
        // is what would have to be translated.
        $receiver = $expr->var;
        while ($receiver instanceof MethodCall) {
            $receiver = $receiver->var;
        }

        if (! $receiver instanceof PropertyFetch
            || ! $receiver->var instanceof Variable
            || $receiver->var->name !== 'this'
        ) {
            return;
        }

        $property = $this->memberName($receiver->name, $expr->getStartLine());
        if (! isset($this->context->injected[$property])) {
            return;
        }

        throw new Refusal(
            "\${$property} holds the PHPStan service {$this->context->injected[$property]}, so ->{$method}() has to "
            . "be translated onto Mago's codebase instead",
            $expr->getStartLine(),
        );
    }

    /**
     * `in_array($needle, $haystack)` as one set-membership test, strict or loose.
     *
     * @param array<Arg> $args
     */
    private function inArrayPredicate(array $args, int $line): string
    {
        // Anything other than a literal `true` is treated as loose, including a flag the rule computes:
        // {@see refuseLooseUnlessItAgreesWithStrict} proves the two forms answer the same question, so a
        // flag whose value is unknown does not change the answer either.
        $strict = count($args) >= 3 && $args[2]->value instanceof ConstFetch
            && strtolower($args[2]->value->name->toString()) === 'true';

        // A list the plugin computes at analysis time rather than one written in the rule: the traits a
        // declaration uses, for instance. Compared case-insensitively, because metadata lowercases the names
        // it holds while the needle keeps whatever spelling its author wrote — a strict comparison between
        // the two is the silent-miss shape, and folding case is what PHPStan gets by canonicalising both
        // sides through reflection.
        // Only where the haystack is not one of the written forms {@see stringList} reads. Resolving those
        // first refused a literal array by its node kind, which cost an emitting rule.
        $written = $args[1]->value instanceof Array_ || $args[1]->value instanceof ClassConstFetch;
        // Only a list of *names* metadata produced. Those arrive lowercased, so folding case is what the
        // original's strict comparison against canonical names asks. A list the rule built itself holds
        // whatever it put there, and folding case for that would be wider than the `true` it was given.
        $haystack = $written ? null : $this->resolve($args[1]->value, $line);

        // A lookup table's *values*, which is what `in_array($x, $map)` asks of a map -- `array_keys` would be
        // the other question and the rules reading one ask `isset()` for that. Loose comparison is not folded
        // here: both sides are class names the rule read as written, so `==` between them is already
        // case-sensitive and the strict form answers the same.
        if ($haystack !== null && $haystack['kind'] === 'lookup') {
            return $this->membershipInALookup($haystack, $args, $line);
        }

        // `in_array(A::class, $type->getObjectClassNames(), true)` — membership over *all* the classes a type
        // names. The descriptor for that call is `sole-class`, because most rules ask `count(..) === 1` and
        // then use the single name, and it carries the list rendering alongside for the rules that iterate.
        // This is a third way to ask it, and the single-class reduction is the wrong one: an intersection
        // like `MockObject&Foo` has no sole class, so reducing would answer null and the membership test
        // would go quiet on exactly the type `MockMethodCallRule` exists to report on.
        if ($haystack !== null && $haystack['kind'] === 'sole-class') {
            return $this->membershipInTheClassesATypeNames($haystack, $args[0]->value, $strict, $line);
        }

        if ($haystack !== null && $this->holdsMetadataNames($haystack)) {
            // The fold above belongs to the strict form: `==` between two strings is already case-sensitive,
            // so carrying it over would report where the rule stays silent.
            if (! $strict) {
                throw new Refusal('in_array() without strict comparison, over names the plugin canonicalises', $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('in_array() over a computed list, which only the PHP target carries', $line);
            }

            return $this->context->backend->call('names_contain', [
                $this->operand($haystack),
                $this->nameText($this->resolve($args[0]->value, $line), $line),
            ]);
        }

        // A list the plugin computed whose items keep the spelling they were written with — a qualified
        // name's own segments, for one. Compared exactly, which is the difference from the metadata branch
        // above: nothing lowercased these, so folding case would answer wider than the rule asks.
        if ($haystack !== null && $haystack['kind'] === 'list' && ($haystack['as'] ?? '') === 'bytes') {
            if (! $strict) {
                throw new Refusal('in_array() without strict comparison, over a computed list', $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('in_array() over a computed list, which only the PHP target carries', $line);
            }

            // The needle a rule writes here is a literal — `in_array('Entity', $parts, true)`. Read as one
            // first, because `resolve()` refuses a bare string: it reads a *node* position, and a literal is
            // not one. Anything else goes through the ordinary reading and is refused by its kind.
            $needle = $args[0]->value instanceof String_
                ? $this->bytesValue($args[0]->value, $line)
                : $this->operand($this->resolveNeedleOverComputedList($args[0]->value, $line));

            return $this->context->backend->call('list_contains', [$this->operand($haystack), $needle]);
        }

        $options = $this->stringList($args[1]->value, $line);
        if (! $strict) {
            $this->refuseLooseUnlessItAgreesWithStrict($options, $line);
        }

        return $this->oneOf($args[0]->value, $options, 'in_array()', $line, $this->classNameList($args[1]->value, $line));
    }

    /**
     * `<subject> is one of <options>`, dispatched on what the subject is.
     *
     * Shared by `in_array($x, [...], true)` and `isset(self::MAP[$x])`, which ask the same question of the
     * same kinds of subject. `$asked` names the construct so a refusal says which one could not be answered.
     *
     * Every accepted kind has to be text. {@see refuseLooseUnlessItAgreesWithStrict} leans on that to
     * translate the loose `in_array()` as this one: `true == 'abc'` and `null == ''` both hold where `===`
     * does not, so a non-text kind added here would take the loose form with it and no test would say so.
     *
     * @param list<string> $options
     */
    private function oneOf(Expr $subjectExpr, array $options, string $asked, int $line, bool $classNames = false): string
    {
        $subject = $this->resolve($subjectExpr, $line);
        $list = $this->byteSliceList($options);

        // A list of class names, compared against the name the file resolves to rather than the one it
        // writes. {@see classNameList} says why, and `resolvedNameIsOneOf()` carries the same leading-`\`
        // and case handling `nameEquals()` was measured into.
        if ($classNames) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("{$asked} over class names, which only the PHP target resolves", $line);
            }

            // A class name this port already computed, rather than a node to resolve. `getPrototype()` and
            // `getDeclaringClass()->getName()` both answer one, and there is nothing left to resolve  so the
            // comparison is membership, folding case and a leading separator the way `namesContain()` does.
            // Metadata hands class names back lowercased, which this file records elsewhere as fine for
            // looking a class up again and wrong for printing, and is exactly why the fold is not optional.
            if (in_array($subject['kind'], ['class-name', 'bytes'], true)) {
                return $this->context->backend->call('names_contain', [$list, $this->operand($subject)]);
            }

            if ($subject['kind'] !== 'name-expr') {
                throw new Refusal("{$asked} over class names against a {$subject['kind']}", $line);
            }

            return $this->context->backend->call('resolved_name_is_one_of', ['$context', $this->operand($subject), $list]);
        }

        return match ($subject['kind']) {
            'local-name' => Transpiler::$target === 'php'
                ? $this->context->backend->call('bytes_is_one_of', [$this->operand($subject), $list])
                : "support::local_name_is_one_of({$subject['rust']}, &{$list})",
            'name-selector' => $this->context->backend->call('selector_is_one_of', [$this->operand($subject), Transpiler::$target === 'php' ? $list : '&' . $list]),
            'name-expr' => $this->nameExprIsOneOf($subject, $list, $options),
            'extends' => Transpiler::$target === 'php'
                ? $this->context->backend->call('extends_is_one_of', ['$context', '$node', $list])
                : "support::extends_is_one_of(context, node, &{$list})",
            'bytes', 'class-name' => $this->context->backend->call('bytes_is_one_of', [$this->operand($subject), Transpiler::$target === 'php' ? $list : '&' . $list]),
            // A method declaration's own name, once the rule has read its text. The same route the byte
            // helpers already take for it — `str_ends_with($classMethod->name->toString(), ..)` goes through
            // `Support::methodName()` — so a membership test over the same text asks the same question.
            'method-name' => Transpiler::$target === 'php'
                ? $this->context->backend->call('bytes_is_one_of', ['Support::methodName(' . $this->operand($subject) . ')', $list])
                : throw new Refusal("{$asked} over a method name, which only the PHP target carries", $line),
            default => throw new Refusal("{$asked} over a {$subject['kind']}", $line),
        };
    }

    /**
     * `getParts()` on a qualified name — its segments, the short name included.
     *
     * What a rule asking whether a declaration sits under a named namespace tests membership of. The items
     * keep the spelling they were written with, which is why they are `bytes` rather than the `class-name`
     * kind metadata produces: {@see inArrayPredicate()} folds case for the latter and must not for these.
     *
     * @return Descriptor
     */
    private function qualifiedNameParts(MethodCall $expr, int $line): array
    {
        $base = $this->resolve($expr->var, $line);
        if (Transpiler::$target !== 'php') {
            throw new Refusal('getParts(), which only the PHP target carries', $line);
        }

        if (! in_array($base['kind'], ['class-name', 'resolved-name', 'bytes'], true)) {
            throw new Refusal("getParts() on a {$base['kind']}", $line);
        }

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'list',
            'as' => 'bytes',
            'php' => 'Support::nameParts(' . $this->operand($base) . ')',
        ];
    }

    /**
     * The needle of an `in_array()` over a computed list, where it is not a written literal.
     *
     * Split out so the kinds it accepts are stated once: a value that is already bytes, or a name the plugin
     * resolved. Anything else is refused by name rather than rendered into a comparison whose two sides are
     * not the same sort of thing.
     *
     * @return Descriptor
     */
    private function resolveNeedleOverComputedList(Expr $needle, int $line): array
    {
        $resolved = $this->resolve($needle, $line);
        if (! in_array($resolved['kind'], ['bytes', 'class-name', 'config-bytes', 'resolved-name'], true)) {
            throw new Refusal("in_array() of a {$resolved['kind']} over a computed list", $line);
        }

        return $resolved;
    }

    /**
     * `self::MAP[<key>]` as the value it reads, or null when the expression is not that.
     *
     * The map is the rule's own data and the plugin carries it, so the read is the original's. Only the
     * *value* side needs this: membership goes through `array_key_exists()` beside it, and neither has to
     * understand what the values mean — which is what keeps a threshold table out of this transpiler.
     *
     * @return Descriptor|null
     */
    private function constantMapValue(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof ArrayDimFetch || ! $expr->dim instanceof Expr) {
            return null;
        }

        $name = $this->constantMapName($expr->var);
        if ($name === null) {
            return null;
        }

        // The key is resolved before the constant is recorded, so a read this cannot finish leaves nothing
        // declared: {@see numericOperands()} calls this speculatively and swallows the refusal, and a
        // constant carried there would sit unused on the emitted plugin.
        $key = $this->operand($this->resolve($expr->dim, $line));

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'number',
            'php' => $this->carryConstantMap($name) . '[' . $key . ']',
        ];
    }

    /**
     * Whether an expression is `new ConstantBooleanType(true)`, written inline or bound to a local first.
     *
     * `StrictFunctionCallsRule` binds it -- `$trueType = new ConstantBooleanType(true);` -- so recognising
     * only the inline spelling would refuse the one rule in the corpus that writes this.
     */
    private function isConstantTrueType(Expr $expr): bool
    {
        if ($expr instanceof Variable && is_string($expr->name)) {
            $local = $this->context->locals[$expr->name] ?? null;

            return ($local['kind'] ?? null) === 'constant-true-type';
        }

        return $this->isConstantTrueConstruction($expr);
    }

    /** `new ConstantBooleanType(true)` exactly, with the literal argument read rather than assumed. */
    private function isConstantTrueConstruction(Expr $expr): bool
    {
        if (! $expr instanceof New_
            || ! $expr->class instanceof Name
            || $this->resolveClassName($expr->class) !== 'PHPStan\\Type\\Constant\\ConstantBooleanType'
        ) {
            return false;
        }

        $argument = $expr->getArgs()[0] ?? null;

        return $argument instanceof Arg
            && $argument->value instanceof ConstFetch
            && strtolower($argument->value->name->toString()) === 'true';
    }

    /**
     * An argument position the rule computed, as a PHP expression, or null where it is not a number.
     *
     * Speculative by design: the caller has two spellings to try and falls through to its own refusal where
     * neither holds, so a refusal raised here would name the wrong obstacle.
     */
    private function positionOperand(Expr $expr, int $line): ?string
    {
        try {
            $resolved = $this->resolve($expr, $line);
        } catch (Refusal) {
            return null;
        }

        return in_array($resolved['kind'], ['number', 'int'], true) ? $this->operand($resolved) : null;
    }

    /**
     * `self::NAME` where NAME is a constant map the rule declares, as the plugin's own `self::NAME`.
     *
     * The constant is carried onto the generated plugin rather than resolved into a list, because a rule
     * reading a map wants its *values* and those are the rule's own data — a threshold table, in the one
     * case that reaches here. Null when the expression is not such a constant, so the caller falls through
     * to whatever it would otherwise do.
     */
    private function constantMapName(Expr $expr): ?string
    {
        if (Transpiler::$target !== 'php') {
            return null;
        }

        // `$this->table` where the property is a literal nothing reassigns, which
        // {@see collectFixedProperties()} records into the same table a `const` map goes to. The two are the
        // same fact written two ways, and the rule reads them identically.
        if ($expr instanceof PropertyFetch && $this->isThis($expr->var)) {
            $property = $this->identifierName($expr->name);

            return $property !== null && isset($this->context->constantMaps[$property]) ? $property : null;
        }

        if (! $expr instanceof ClassConstFetch
            || ! $expr->class instanceof Name
            || ! in_array($expr->class->toString(), ['self', 'static'], true)
        ) {
            return null;
        }

        $name = $this->identifierName($expr->name);

        return $name !== null && isset($this->context->constantMaps[$name]) ? $name : null;
    }

    /**
     * Records the constant onto the plugin and names it, which is the point of no return.
     *
     * Kept apart from finding it, because finding one is speculative — a caller may look and then refuse on
     * something else — and a constant recorded there would be declared on the emitted plugin with nothing
     * reading it.
     */
    private function carryConstantMap(string $name): string
    {
        $this->context->carriedConstants[$name] = $this->context->constantMaps[$name];

        return 'self::' . $name;
    }

    /**
     * A loose `in_array()` is translated only where `==` and `===` cannot disagree.
     *
     * Rules do write the loose form, and treating it as the strict one would be an approximation — except
     * where the two provably answer the same question. Three things have to hold, and only the last is
     * checked here:
     *
     * - Every element folds to a string literal at transpile time. {@see stringList} accepts nothing else:
     *   a written literal, or a constant whose value is one and is read here.
     * - The needle is a name or text. This matters on its own: `true == 'abc'` and `null == ''` both hold
     *   where `===` does not, and neither needle is a string. {@see oneOf} accepts only name and text kinds
     *   and refuses the rest by kind, which is what carries it.
     * - None of the elements is numeric. Since PHP 8 two numeric strings compare numerically, so
     *   `'0' == '0.0'` holds where `===` does not.
     *
     * Where it does not hold the refusal names the element, not the construct, because the construct is not
     * the obstacle. `PreferDirectIsNameRule` is the case that has to stay refused for a different reason
     * again: it compares an `Identifier` object against strings and genuinely depends on `==` calling
     * `__toString()`, which is why the needle half is not merely a formality.
     *
     * @param list<string> $options
     */
    private function refuseLooseUnlessItAgreesWithStrict(array $options, int $line): void
    {
        foreach ($options as $option) {
            if (is_numeric($option)) {
                throw new Refusal("in_array() without strict comparison, against the numeric string '{$option}'", $line);
            }
        }
    }

    /**
     * `match (<subject>) { 'a', 'b' => true, default => false }` as one set-membership test.
     *
     * The shape a rule uses to ask whether a name is one of a few — `isBareBoolOrNullFlag()` asks it of
     * `true`, `false` and `null`. A `match` whose arms are anything other than that is not a membership test,
     * and is refused rather than partly translated.
     */
    private function matchAsOneOf(Match_ $expr): string
    {
        $options = [];
        $default = null;
        foreach ($expr->arms as $arm) {
            $result = $arm->body;
            if (! $result instanceof ConstFetch) {
                throw new Refusal('a match arm yielding something other than true or false', $expr->getStartLine());
            }

            $yields = strtolower($result->name->toString());
            if ($arm->conds === null) {
                $default = $yields;

                continue;
            }

            if ($yields !== 'true') {
                throw new Refusal('a match arm yielding something other than true', $expr->getStartLine());
            }

            foreach ($arm->conds as $condition) {
                $options[] = $this->rawStringLiteral($condition, $expr->getStartLine());
            }
        }

        if ($default !== 'false' || $options === []) {
            throw new Refusal('a match that is not a set-membership test', $expr->getStartLine());
        }

        return $this->oneOf($expr->cond, $options, 'a match', $expr->getStartLine());
    }

    /**
     * `<a name expression> is one of <options>`, rendered per target.
     *
     * Rust asks the node directly; PHP reads the node's text first, which is the same route a message
     * argument takes for this kind. Kept out of the dispatch so the arm stays one expression.
     *
     * @param Descriptor $subject
     */
    /**
     * `->name` against a list of names, the plural of {@see nameExprEquals()} and with the same split.
     *
     * A **namespaced** entry cannot match a name as written unless the file imported it, so such a list is
     * compared against what the name resolves to. `NamingHelper::isNames($funcCall->name, [REF, SERVICE])`
     * over `Symfony\...\Configurator\ref` matched only the fully qualified spelling, and an imported
     * `ref()` -- the way it is written -- was silently missed.
     *
     * `resolvedNameIsOneOf()` already existed for the class-name branch above, which is where the leading-`\`
     * and case handling was measured; this reuses it rather than adding a second comparison.
     *
     * A list of bare names keeps comparing as written, which is what every shipped plugin does.
     *
     * @param Descriptor $subject
     * @param list<string> $options
     */
    private function nameExprIsOneOf(array $subject, string $list, array $options = []): string
    {
        $namespaced = false;
        foreach ($options as $option) {
            $namespaced = $namespaced || str_contains($option, '\\');
        }

        if ($namespaced && Transpiler::$target === 'php') {
            return $this->context->backend->call('resolved_name_is_one_of', [
                '$context',
                $this->operand($subject),
                $list,
            ]);
        }

        if (Transpiler::$target !== 'php') {
            return "support::name_is_one_of({$subject['rust']}, &{$list})";
        }

        return $this->context->backend->call('bytes_is_one_of', [
            $this->context->backend->call('text_of', [$this->operand($subject)]),
            $list,
        ]);
    }

    /**
     * `isset(<a map constant>[<subject>])`, which is a set-membership test spelled as an array read.
     *
     * `BaseNoDebugRule::isDebugFunction()` is exactly this, and so is every other lookup in the corpus that
     * uses a constant table. The keys are the set; the values are always `true` and say nothing.
     */
    private function issetOverConstant(Isset_ $expr): string
    {
        if (count($expr->vars) !== 1) {
            throw new Refusal('isset() with more than one subject', $expr->getStartLine());
        }

        $fetch = $expr->vars[0];
        if (! $fetch instanceof ArrayDimFetch || ! $fetch->dim instanceof Expr) {
            throw new Refusal('isset() over something other than an array read', $expr->getStartLine());
        }

        $table = $fetch->var;

        // `isset($matches['name'])` — whether the match caught that group, which is the only thing a rule asks
        // of a match besides the value itself.
        if ($table instanceof Variable
            && is_string($table->name)
            && ($this->context->locals[$table->name]['kind'] ?? null) === 'captures'
        ) {
            return $this->capturedGroup(
                $this->context->locals[$table->name],
                $this->stringLiteral($fetch->dim, $expr->getStartLine()),
                $expr->getStartLine(),
            ) . ' !== null';
        }

        // A lookup table the constructor built — from configured values, a class constant and literals — is a
        // property on the generated plugin, so membership in it is an array read at analysis time rather than a
        // set known at transpile time.
        if ($table instanceof PropertyFetch && $table->var instanceof Variable && $table->var->name === 'this') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('isset() over a constructed lookup table, which only the PHP target carries', $expr->getStartLine());
            }

            $property = $this->resolve($table, $expr->getStartLine());

            return $this->context->backend->call('lookup_has', [$this->operand($property), $this->stringValue($fetch->dim, $expr->getStartLine())]);
        }

        // The same table reached through a parameter: a helper takes `$this->unsafeMethodsLookup` as an
        // argument, so inside it the lookup is a local. Still the plugin's own property at runtime.
        if ($table instanceof Variable && is_string($table->name) && isset($this->context->locals[$table->name])) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('isset() over a lookup table passed to a helper, which only the PHP target carries', $expr->getStartLine());
            }

            $bound = $this->context->locals[$table->name];
            if (in_array($bound['kind'], ['lookup', 'config-list'], true)) {
                return $this->context->backend->call('lookup_has', [$this->operand($bound), $this->stringValue($fetch->dim, $expr->getStartLine())]);
            }

            throw new Refusal("isset() over a {$bound['kind']}", $expr->getStartLine());
        }

        if (! $table instanceof ClassConstFetch
            || ! $table->class instanceof Name
            || ! in_array($table->class->toString(), ['self', 'static'], true)
        ) {
            throw new Refusal("isset() over an array that is not one of the rule's own constants", $expr->getStartLine());
        }

        $name = $this->memberName($table->name, $expr->getStartLine());
        if (! isset($this->context->constantKeys[$name])) {
            throw new Refusal("isset() over self::{$name}, which is not a constant map of string keys", $expr->getStartLine());
        }

        return $this->oneOf($fetch->dim, $this->context->constantKeys[$name], 'isset()', $expr->getStartLine());
    }

    /**
     * `<a string> === <a string>`, or null when either side is not one.
     *
     * `ChecksNamespace` compares a configured prefix against the file's namespace before falling back to a
     * prefix test, and both sides are values rather than nodes. Resolved through the same descriptors as
     * everything else, so a literal, a bound parameter and the namespace all work.
     */
    private function stringComparison(Expr $left, Expr $right, int $line): ?string
    {
        // A variable on either side is the common shape. A *call* against a written literal is the other one —
        // `strtolower($node->name->getLast()) !== 'request'`. Only against a literal: `strtoupper($x) === $x`
        // is a different question with its own translation, and matching it here would answer "are these two
        // strings equal" where the rule asked "is this already uppercase".
        $callAgainstLiteral = ($left instanceof FuncCall && $right instanceof String_)
            || ($right instanceof FuncCall && $left instanceof String_);

        if (! $left instanceof Variable && ! $right instanceof Variable && ! $callAgainstLiteral) {
            return null;
        }

        try {
            $first = $this->resolve($left, $line);
            $second = $this->resolve($right, $line);
        } catch (Refusal) {
            return null;
        }

        // A configured value is a string the plugin carries, so comparing one against a string is the same
        // comparison. It reaches here as the item of a configured list, which is what iterating one binds.
        $comparable = ['bytes', 'class-name', 'config-bytes'];
        if (! in_array($first['kind'], $comparable, true) || ! in_array($second['kind'], $comparable, true)) {
            return null;
        }

        return Transpiler::$target === 'php'
            ? $this->operand($first) . ' === ' . $this->operand($second)
            : $this->operand($first) . ' == ' . $this->operand($second);
    }

    /**
     * `<a navigated value> === null` for the fields php-parser makes nullable, or null when this is not one.
     *
     * Split out of {@see nullComparison()} to keep it under the limit, and the group is a real one: every arm
     * here is a *field of the tree* the rule reads as possibly absent, where the arms left behind are about
     * values a helper produced. The comments on each say what the absence means.
     *
     * @param Descriptor $subject
     */
    private function nullTestOfANavigatedValue(array $subject, int $line): ?string
    {
        // `$docComment === null` is `instanceof Doc` the other way round, and the descriptor is already the text.
        if ($subject['kind'] === 'docblock') {
            return $this->operand($subject) . ' === null';
        }

        // `$parameters[$i] ?? null === null` asks whether the method declares a parameter at that position at
        // all, which a call passing more arguments than the method takes does not.
        if ($subject['kind'] === 'parameter') {
            return '! ' . $this->parameterQuestion('has_parameter_at', $subject, $line);
        }

        // `$node->stmts === null` on a method declaration is *whether it has a body*: an abstract method and
        // an interface method have none, and php-parser spells that absence as a null statement list.
        // {@see Support::bodyOf} answers the same null, and its comment records what had to be measured to
        // make it do so.
        if ($subject['kind'] === 'subtree') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a body test, which only the PHP target carries', $line);
            }

            return $this->operand($subject) . ' === null';
        }

        // `$case->cond === null` on a switch case is *whether it is the `default`*. php-parser spells the
        // default that way and {@see Runtime\Switches::switchCaseCondition()} answers the same null, because
        // a `SwitchDefaultCase` has no `Expression` child at all -- measured with the syntax probe rather
        // than assumed from the kind list.
        //
        // Gated on the base being a switch case, for the reason the arm below gives: most navigations that
        // resolve to an `expr` always find something, and letting every `expr` compare to null would emit a
        // guard that can never hold.
        if ($subject['kind'] === 'expr' && str_contains($subject['php'] ?? '', 'switchCaseCondition')) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a switch-case default test, which only the PHP target carries', $line);
            }

            return $this->operand($subject) . ' === null';
        }

        // `$node->if === null` on a ternary is *whether it has a middle arm*: an elvis has none, and php-parser
        // spells that absence as a null. {@see Support::conditionalThen} answers the same null, by counting the
        // arms rather than reading a position — see its comment for why position cannot tell the two apart.
        //
        // Gated on the field, not on the `expr` kind: most navigations that resolve to one always find
        // something, and letting every `expr` compare to null would emit guards that can never hold.
        if ($subject['kind'] === 'expr'
            && ($subject['key'] ?? null) === '$node->if'
            && $this->context->nodeKind === 'Conditional'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a ternary middle-arm test, which only the PHP target carries', $line);
            }

            return $this->operand($subject) . ' === null';
        }

        // A record materialised across a loop is null exactly when its fields are, because they are declared
        // null before the loop and assigned together inside it. Asked of one materialised field rather than
        // of a separate flag: a second variable tracking the same fact is a second thing that can disagree
        // with it. See {@see foldRecordInLoop}.
        if ($subject['kind'] === 'record') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a record materialised across a loop, which only the PHP target carries', $line);
            }

            /** @var RecordFields $fields */
            $fields = $subject['record'] ?? [];

            return $this->materialisedWitness($fields, $line) . ' === null';
        }

        return null;
    }

    /** Whether an expression is the bare `$scope->getFunction()`. */
    private function isScopeGetFunction(Expr $expr): bool
    {
        return $expr instanceof MethodCall
            && $expr->args === []
            && $expr->var instanceof Variable
            && $expr->var->name === 'scope'
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getFunction';
    }

    /**
     * The enclosing function's name, which is what `$scope->getFunction()` reduces to here.
     *
     * Null outside a function, the same answer PHPStan gives — so the `=== null` guard a rule opens with
     * translates through the byte comparison rather than needing a kind of its own.
     *
     * @return Descriptor
     */
    private function enclosingFunctionNameDescriptor(int $line): array
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('the enclosing function, which only the PHP target carries', $line);
        }

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'bytes',
            'php' => 'Support::enclosingFunctionName($context, $node)',
        ];
    }

    /**
     * `Strings::match($subject, $pattern)` or `preg_match($pattern, $subject)` as a boolean, or null.
     *
     * Only the yes-or-no half. A caller reading a capture — `$match[1]` — is asking a second question this
     * does not answer, and falls through to the refusal that names the construct.
     *
     * The pattern has to be a literal at transpile time, which every caller in the corpus writes as a class
     * constant. A pattern built while the plugin runs would be a different capability.
     *
     * `Regex::match($subject, $pattern)` is the same question under a third name. It answers `[]` rather than
     * null for no match, which {@see saysNoMatch()} keeps apart; as a condition the two are one answer.
     */
    private function patternTest(Expr $expr, int $line): ?string
    {
        if ($expr instanceof StaticCall && $this->patternHelper($expr) !== null) {
            [$subject, $pattern] = $expr->getArgs();
        } elseif ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'preg_match'
            && count($expr->getArgs()) === 2
        ) {
            [$pattern, $subject] = $expr->getArgs();
        } else {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a pattern test, which only the PHP target carries', $line);
        }

        // `bytesValue()` rather than `bytes()` on the raw literal. A pattern is the one string in the corpus
        // that is *about* backslashes — `#\\Php\d+\\#` matches a namespace separator — and `PhpBackend::bytes()`
        // undoes Rust's two escape sequences on what it is handed. Passing the value straight in emitted one
        // backslash where the rule has two, which is a different regex and a PCRE warning at analysis time.
        return $this->context->backend->call('matches_pattern', [
            $this->nameText($this->resolve($subject->value, $line), $line),
            $this->bytesValue($pattern->value, $line),
        ]);
    }

    /**
     * Whether an expression is the written literal `-1`.
     *
     * Its own test rather than `intLiteral()`, which reads an `Int_` and `-1` is not one: php-parser gives a
     * unary minus around `1`. Widening `intLiteral()` to fold negation would change what every other caller
     * accepts, and none of them wants a negative.
     */
    private function isNegativeOne(Expr $expr): bool
    {
        return $expr instanceof UnaryMinus && $expr->expr instanceof Int_ && $expr->expr->value === 1;
    }

    /**
     * The group a `$matches[..]` read names, as the literal the emitted call passes.
     *
     * An int offset or a string name and nothing else: a computed group would mean the plugin holding a
     * match array, which {@see boundPatternMatch()} deliberately does not produce.
     */
    private function groupOffset(Expr $dim, int $line): string
    {
        if ($dim instanceof Int_) {
            return (string) $dim->value;
        }

        if ($dim instanceof String_) {
            return $this->context->backend->bytes($dim->value);
        }

        throw new Refusal('a match group that is not a written offset or name', $line);
    }

    /**
     * `Strings::match($subject, $pattern)` bound to a local, as the two halves a rule then reads.
     *
     * The boolean half is {@see patternTest()}; a rule that keeps the result asks a second question of it —
     * `$matches[1]` — so the descriptor carries the pattern and the subject rather than a value, and each
     * read re-asks. That is why the kind is its own: anything navigating a `regex-match` other than the two
     * readings below meets the ordinary "no mapping" refusal instead of a guess.
     *
     * The same restrictions {@see patternTest()} states apply and for the same reasons: exactly two
     * arguments, because Nette's `$utf8` appends the `u` modifier and `$captureOffset` changes the array's
     * shape; and a pattern that is a literal at transpile time, because it is copied into the plugin.
     *
     * One divergence, stated rather than hidden: Nette routes `preg_match` through its own wrapper and turns
     * a PCRE runtime error — a backtrack limit, say — into a thrown exception, where `preg_match` returns
     * false and this reads as "no match". The port is silent where the original raises, which is the
     * under-reporting direction.
     *
     * @return Descriptor|null
     */
    private function boundPatternMatch(Expr $expr, int $line): ?array
    {
        $helper = $expr instanceof StaticCall ? $this->patternHelper($expr) : null;
        if (! $expr instanceof StaticCall || $helper === null) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a pattern match, which only the PHP target carries', $line);
        }

        [$subject, $pattern] = $expr->getArgs();

        // No `php` key, deliberately. `PHP_ONLY` is the *string* `/* PHP target only */`, so a descriptor
        // carrying it as its php operand splices a comment into whatever expression asks for one — a rule
        // reading this match some third way would emit `sprintf('..', /* PHP target only */)`. Omitting the
        // key makes {@see operand()} refuse by name instead, which is what the two readings below rely on
        // being the default for every other read.
        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'regex-match',
            'patternPhp' => $this->bytesValue($pattern->value, $line),
            'subjectPhp' => $this->nameText($this->resolve($subject->value, $line), $line),
            'of' => $helper,
        ];
    }

    /** The class behind a two-argument `Strings::match()` or `Regex::match()`, or null for any other call. */
    private function patternHelper(StaticCall $call): ?string
    {
        $class = $call->class instanceof Name ? $call->class->getLast() : null;

        return in_array($class, ['Strings', 'Regex'], true)
            && $this->memberName($call->name, $call->getStartLine()) === 'match'
            && count($call->getArgs()) === 2
            ? $class
            : null;
    }

    /**
     * `<a pattern match> === <what it answers when nothing matched>`, or null for any other left-hand side.
     *
     * Each helper has its own way of saying no: Nette's `Strings::match()` answers null and Entropy's
     * `Regex::match()` answers `[]`. The other way round is refused rather than read as a no, because the
     * comparison is then false whatever the subject is.
     */
    private function saysNoMatch(Expr $left, string $sentinel, int $line): ?string
    {
        $match = $this->patternTest($left, $line);
        $helper = $left instanceof StaticCall ? $this->patternHelper($left) : null;

        if ($match === null && $left instanceof Variable) {
            $subject = $this->resolve($left, $line);
            if ($subject['kind'] !== 'regex-match') {
                return null;
            }

            $helper = $subject['of'] ?? null;
            $match = $this->context->backend->call(
                'matches_pattern',
                [$subject['subjectPhp'] ?? '', $subject['patternPhp'] ?? ''],
            );
        }

        if ($match === null) {
            return null;
        }

        if ($sentinel !== ($helper === 'Regex' ? '[]' : 'null')) {
            throw new Refusal("a pattern match compared against {$sentinel}, which it never answers", $line);
        }

        return '! ' . $match;
    }

    /**
     * `<a nullable string> === null`, or null when the right-hand side is not the null literal.
     *
     * The shape a rule uses before asking anything of a value. Real rules null-check the namespace before
     * comparing it, and refusing that would push them into handing a possibly-null value to a string
     * function.
     */
    private function nullComparison(Expr $left, Expr $right, int $line): ?string
    {
        if (! $right instanceof ConstFetch || strtolower($right->name->toString()) !== 'null') {
            return null;
        }

        // `Strings::match($subject, $pattern) === null` is "the pattern does not match", spelled through the
        // return value. Nette hands back the capture array or null, and with two arguments and the defaults
        // that is exactly `preg_match()`'s own answer — read from `Strings::match()` rather than assumed:
        // the `u` modifier it can append is behind a `$utf8` parameter neither caller passes. A call with
        // more arguments than the two is refused below, where an unknown static helper is.
        //
        // `$matches === null` on a bound match is the same test, the boolean half of the call
        // {@see boundPatternMatch()} carries both halves of.
        $noMatch = $this->saysNoMatch($left, 'null', $line);
        if ($noMatch !== null) {
            return $noMatch;
        }

        $subject = $this->resolve($left, $line);

        // A value producer's `=== null` check is the caller re-asking what the producer already answered: every
        // way the producer returns null is a guard that has already bailed by the time this is reached, and
        // what it does return — `count($args) - 1` — is an int. So the check cannot hold.
        if ($subject['kind'] === 'int') {
            return $this->unreachable('an index produced behind guards is never null once those guards have run');
        }

        // `$scope->getClassReflection() === null` inside a class-declaration hook. The hook fires *on* a
        // class-like, so there is always one — the same argument the produced-value cases above make, and
        // gated on the hook's kind because in any other hook the scope may genuinely have no class.
        if ($subject['kind'] === 'class-reflection'
            && $this->everyHookKindIsInAClass()
        ) {
            return $this->unreachable(
                'this hook fires on a class-like or on one of its members, so the scope it carries always has '
                . 'a class reflection',
            );
        }

        // A navigated value that is absent rather than empty: each of these is a php-parser field the rule
        // reads as nullable, and each resolves to a descriptor whose helper answers the same null.
        $absence = $this->nullTestOfANavigatedValue($subject, $line);
        if ($absence !== null) {
            return $absence;
        }

        // `$error === null` where `$error` holds what an inlined check handed back. The check returns whether
        // it reported, so "no error" is "it did not report" -- and the caller inverts this for `!== null`,
        // which is how `if ($error !== null) { .. continue; }` becomes a guard over the check.
        if ($subject['kind'] === 'check-result') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a check answering whether it reported, which only the PHP target carries', $line);
            }

            return '! ' . $this->operand($subject);
        }

        // `$parentClass === null` on a class the rule reached through `getParentClass()`. The descriptor is a
        // name and the helper behind it answers null for a class-like that extends nothing, so the test is the
        // literal one. Not the same question as `instanceof ClassReflection` on a named class, which asks
        // whether the codebase *knows* the name: PHPStan's `getParentClass()` returns null in both cases and
        // the two rules asking spell it the two ways.
        if ($subject['kind'] === 'named-class') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a parent-class null test, which only the PHP target carries', $line);
            }

            return $this->operand($subject) . ' === null';
        }

        // Two handles whose "nothing found" the rule spells as null, lifted out together so this method
        // stays under its complexity limit -- a new per-function baseline entry is the one thing the
        // baseline discipline here forbids.
        $absence = $this->absenceTest($subject, $line);
        if ($absence !== null) {
            return $absence;
        }

        if (! in_array($subject['kind'], ['bytes', 'class-name'], true)) {
            // Names what was written as well as what it resolved to. `null comparison against a subtree` told a
            // reader nothing: the one rule refusing that way asks `$node->stmts === null`, which is *whether the
            // declaration has a body* — a question with an answer, where `subtree` reads as an internal state.
            throw new Refusal(sprintf(
                'null comparison against %s, which resolved to a %s',
                $this->describe($left),
                $subject['kind'],
            ), $line);
        }

        return Transpiler::$target === 'php'
            ? $this->operand($subject) . ' === null'
            : $subject['rust'] . '.is_none()';
    }

    /**
     * The pieces of a property declaration: the names it declares, and one name's text.
     *
     * `protected $a = 1, $b = 2;` is one declaration with two names, which php-parser calls `$node->props`.
     * Mago spells the same list as `PropertyItem` children of a `PlainProperty`, read from a probe of the tree
     * rather than assumed.
     *
     * @param Descriptor $base
     *
     * @return array{rust: string, kind: string, key?: string, php?: string, as?: string}|null
     */
    private function resolvePropertyDeclaration(array $base, string $property, string $key, int $line): ?array
    {
        if ($base['kind'] === 'property-item' && $property === 'name') {
            return [
                'rust' => "support::property_item_name({$base['rust']})",
                'kind' => 'bytes',
                'key' => $key,
                'php' => $this->context->backend->call('property_item_name', [$this->operand($base)]),
            ];
        }

        // `$node->attrGroups` — the attributes on the method this hook fired for. php-parser nests them one
        // level deeper, groups each holding attributes, and metadata carries them flattened. Exact for the
        // question `NoReturnSetterMethodRule` asks, because a declaration has an empty group list exactly when
        // it has no attributes — measured rather than assumed, since the two sides read different sources: the
        // rule reads the syntax tree and this reads metadata, which mago is known to leave thin for a class
        // whose parent it cannot resolve. `GoodAttributedSetters.php` carries that row beside a resolvable
        // one, because an under-reading here lets the guard through and reports where the rule skips.
        //
        // Method only, though the same field exists on a class-like: `NoEntityOutsideEntityNamespaceRule` is
        // the class-like case and this does not carry it, because it walks *both* levels to reach each
        // attribute's name. Answering that from a flattened list would take an `->attrs` and a `->name` that
        // each hand back what they were given — three mappings pretending the tree has a shape it does not,
        // where one wrong step reads as a rule that works. It refuses instead, and the refusal now names
        // `->attrs` on a flattened list rather than the field.
        if ($base['kind'] === 'hook-node' && $property === 'attrGroups' && $this->context->nodeKind === 'Method') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("a declaration's attributes, which only the PHP target carries", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'attribute-names',
                'key' => $key,
                'php' => 'Support::attributeNames($context, $node)',
            ];
        }

        // `$node->namespacedName` on a class-like declaration — the fully qualified name PHPStan's name
        // resolution put there. `enclosingClassName()` reads it off the CST rather than out of metadata, so the
        // case survives: measured as `App\Forms\ContactFormType`, which matters because both rules reaching
        // this do a case-sensitive `str_ends_with` on it.
        //
        // PHPStan makes it null for an anonymous class, and both rules guard on that. The port never sees one:
        // `AnonymousClass` is a node kind of its own in Mago and a class-like hook registers `Class`, `Enum`
        // and `Interface`, so the declaration never arrives. Probed — a `Class` hook over a file holding one
        // fired exactly once, for the named class.
        if ($base['kind'] === 'hook-node' && $property === 'namespacedName'
            && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("a declaration's qualified name, which only the PHP target carries", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'class-name',
                'key' => $key,
                'php' => 'Support::enclosingClassName($context, $node)',
            ];
        }

        // `$classLike->implements` — the interfaces the declaration writes. Only from a class-like hook: on
        // anything else the property is not this question.
        if ($base['kind'] === 'hook-node' && $property === 'implements'
            && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('the interfaces a declaration writes, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'class-names',
                'key' => $key,
                // The provenance, so a loop over this list can say what its items already are. Metadata
                // resolved every name here, which is what makes `instanceof FullyQualified` hold for each of
                // them and what makes the comparison after it fold case.
                'as' => 'metadata-name',
                'php' => 'Support::directInterfaceNames($context, $node)',
            ];
        }

        return $this->resolveMemberField($base, $property, $key, $line);
    }

    /**
     * A field of a *member* declaration — a method the rule found, or the property list of the hook's own.
     *
     * Split from {@see resolvePropertyDeclaration()} to keep it under the complexity limit, and the group is
     * a real one: these are fields of a declaration's members, where the arms left behind are fields of the
     * declaration itself.
     *
     * @param Descriptor $base
     *
     * @return array{rust: string, kind: string, key?: string, php?: string, as?: string}|null
     */
    private function resolveMemberField(array $base, string $property, string $key, int $line): ?array
    {
        // `$classMethod->params` on a method the rule reached in a loop. The same list `getParams()` gives —
        // php-parser exposes both spellings and rules write both, so the field resolves to the same
        // navigation rather than to a second reading of it.
        if ($base['kind'] === 'method-decl' && $property === 'params') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("a found method's parameters, which only the PHP target carries", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'param-decls',
                'key' => $key,
                'php' => 'Support::declaredParams($context, ' . $this->operand($base) . ')',
            ];
        }

        if ($base['kind'] === 'hook-node' && $property === 'props') {
            return [
                'rust' => 'support::property_items(context, node)',
                'kind' => 'property-items',
                'key' => $key,
                'php' => $this->context->backend->call('property_items', ['$context', '$node']),
            ];
        }

        return null;
    }

    /**
     * `$scope->getNamespace()`, or null when the expression is something else.
     *
     * Answered from the file's own text, which only the PHP runtime reads. `support.rs` has no counterpart,
     * and emitting a call to a helper that does not exist would produce Rust that cannot compile — worse
     * than a refusal, because the count would still say emitted.
     *
     * @return array{rust: string, kind: string, key?: string, php?: string}|null
     */
    private function resolveScopeNamespace(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof MethodCall
            || ! $expr->var instanceof Variable
            || $expr->var->name !== 'scope'
            || $this->memberName($expr->name, $expr->getStartLine()) !== 'getNamespace'
        ) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('getNamespace() is answered from the file text, which only the PHP target reads', $line);
        }

        return [
            'rust' => 'support::enclosing_namespace(context)',
            'kind' => 'bytes',
            'key' => '$scope->getNamespace()',
            'php' => 'Support::enclosingNamespace($context)',
        ];
    }

    /**
     * One of the rule's own constructor properties, as the generated plugin would read it.
     *
     * Null means "not a constructor property", so the caller carries on with its other paths. A property
     * that *is* one but cannot be carried refuses here instead, naming which of the three obstacles it hit:
     * a PHPStan service, a value derived in the constructor body, or configuration the package never wired.
     *
     * @return array{rust: string, kind: string, key?: string, php?: string}|null
     */
    private function resolveOwnProperty(PropertyFetch $expr, string $property, string $key, int $line): ?array
    {
        if (! $expr->var instanceof Variable || $expr->var->name !== 'this') {
            return null;
        }

        if (isset($this->context->injected[$property])) {
            throw new Refusal(
                "\${$property} holds the PHPStan service {$this->context->injected[$property]}, which has no "
                . 'injectable equivalent; its uses have to be translated instead',
                $line,
            );
        }

        if (isset($this->context->finders[$property])) {
            return ['rust' => self::PHP_ONLY, 'kind' => 'node-finder', 'key' => $key, 'php' => self::PHP_ONLY];
        }

        if (isset($this->context->pure[$property])) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal(
                    "\${$property} is derived in the constructor, which only the PHP target can carry",
                    $line,
                );
            }

            $this->context->usesConfiguration = true;

            return [
                'rust' => 'self.' . Emitter::snake($property),
                'kind' => 'config-list',
                'key' => $key,
                'php' => '$this->' . $property,
            ];
        }

        // A class handle the constructor derived, recorded by {@see Transpiler::classHandleBehind()}. Every
        // question the body asks of a `ClassReflection` here is a question about the class it names, so the
        // descriptor is the name.
        if (isset($this->context->classHandles[$property])) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal(
                    "\${$property} holds a class handle, which only the PHP target carries",
                    $line,
                );
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'named-class',
                'key' => $key,
                'php' => $this->context->backend->bytes($this->context->classHandles[$property]),
            ];
        }

        if (isset($this->context->unresolvedParameters[$property])) {
            throw new Refusal(
                "\${$property} is wired to the container parameter %{$this->context->unresolvedParameters[$property]}%, "
                . "which the package's own neon does not declare — so there is no value to carry, and the "
                . 'name of the parameter is not one. Its value is a function of which PHPStan extensions '
                . 'the analysed project installs, each contributing to it, so there is nothing a plugin '
                . 'could read and nothing correct to carry '
                . '(see Vocabulary::CORE_PARAMETER_DEFAULTS for the measurement)',
                $line,
            );
        }

        if (isset($this->context->derived[$property])) {
            throw new Refusal(
                "\${$property} is computed in the constructor and {$this->context->derived[$property]}",
                $line,
            );
        }

        if (isset($this->context->conflicting[$property])) {
            throw new Refusal(
                sprintf(
                    '$%s is wired by %d neons the package ships and they disagree — %s — so which value a '
                    . 'consumer gets depends on which config file it includes, and there is no single one for '
                    . 'a generated plugin to carry',
                    $property,
                    count($this->context->conflicting[$property]),
                    implode(' and ', $this->context->conflicting[$property]),
                ),
                $line,
            );
        }

        if (isset($this->context->unwired[$property])) {
            // Which of the two facts is the cause. An unregistered rule has no wiring *because* nothing
            // registers it, so naming the missing wiring alone reads as a gap to close and is a symptom.
            $cause = $this->context->ruleIsUnregistered
                ? ', and no neon the package ships names this rule at all — so there is nothing to wire it '
                    . 'from, and a consumer that wants it registers and configures it itself'
                : ', and its type names no PHPStan service, so there is no value for the generated plugin to '
                    . 'carry';

            throw new Refusal(
                "\${$property} is a constructor parameter the package's neon does not wire for "
                . $this->context->unwired[$property] . $cause,
                $line,
            );
        }

        if (! isset($this->context->configured[$property])) {
            return null;
        }

        $this->context->usesConfiguration = true;

        return [
            'rust' => 'self.' . Emitter::snake($property),
            'kind' => $this->context->configured[$property]['kind'],
            'key' => $key,
            'php' => '$this->' . $property,
        ];
    }

    /**
     * Records a map constant's keys, which is how the corpus spells a set.
     *
     * `['dump' => true, 'dd' => true]` answers `isset(self::X[$name])`. Kept apart from a list constant
     * because the question asked of it is membership in the keys, and the values carry nothing. A single
     * non-string key makes the whole constant unusable as a set, so none of it is recorded.
     */
    private function collectConstantKeys(string $name, Array_ $value): void
    {
        $keys = [];
        foreach ($value->items as $item) {
            if ($item === null || ! $item->key instanceof String_) {
                return;
            }

            $keys[] = $item->key->value;
        }

        if ($keys === []) {
            return;
        }

        $this->context->constantKeys[$name] = $keys;

        // Only a map whose values are literals is recorded as one, because a *carried* constant is copied
        // into the plugin verbatim: `['x' => self::LIMIT]` would emit a map naming a constant the plugin does
        // not declare, and an imported class constant would resolve in the wrong namespace there. Membership
        // above needs the keys alone and is unaffected; a rule reading a value out of anything richer refuses
        // rather than emitting a copy that cannot stand on its own.
        foreach ($value->items as $entry) {
            if ($entry !== null && ! $this->isLiteralConstantValue($entry->value)) {
                return;
            }
        }

        $this->context->constantMaps[$name] = $value;
    }

    /** Whether a constant-map value is a literal, and so survives being copied into the generated plugin. */
    private function isLiteralConstantValue(Expr $value): bool
    {
        if ($value instanceof ConstFetch) {
            return in_array(strtolower($value->name->toString()), ['true', 'false', 'null'], true);
        }

        return $value instanceof Int_ || $value instanceof String_ || $value instanceof Float_;
    }

    public function collectConstants(ClassLike $class): void
    {
        // The hierarchy, not just the class: `self::METHOD_DEBUG_STATEMENTS` is declared on the abstract rule
        // three of `hihaho/phpstan-rules`' own rules extend, and PHP resolves it from there. Collected
        // nearest-first so a class that redeclares a constant wins, as it does at runtime.
        foreach (array_reverse($this->hierarchy()->selfAndAncestors($class)) as $declaring) {
            $this->collectOwnConstants($declaring);
        }
    }

    private function collectOwnConstants(ClassLike $class): void
    {
        foreach ($class->getConstants() as $const) {
            foreach ($const->consts as $c) {
                $this->collectOneConstant((string) $c->name, $c->value, $c->getStartLine());
            }
        }

        $this->collectFixedProperties($class);
    }

    /**
     * Whether a `generalize()` call names the one precision measured to be the identity here.
     *
     * `GeneralizePrecision::lessSpecific()` is what the corpus writes. A different precision refuses at the
     * caller rather than folding, because the fold rests on a measurement of what mago's types already are
     * and that measurement was taken for this one.
     */
    private function generalizesLessSpecifically(MethodCall $expr, int $line): bool
    {
        $argument = $expr->getArgs()[0] ?? null;
        if (! $argument instanceof Arg || ! $argument->value instanceof StaticCall) {
            return false;
        }

        $precision = $argument->value;

        return $precision->class instanceof Name
            && $precision->class->getLast() === 'GeneralizePrecision'
            && $this->memberName($precision->name, $line) === 'lessSpecific';
    }

    /**
     * A node predicate that can never hold, folded to `false`, or null where none applies.
     *
     * Split out to keep {@see instanceofPredicate()} under its complexity limit -- a new per-function
     * baseline entry is the one thing the baseline discipline here forbids.
     *
     * `instanceof Cast\Void_` inside a cast hook. `(void)` is a token php-parser's lexer produces and
     * PHP's parser rejects -- `$x = (void) 1;` is a parse error -- so no file mago can analyse holds
     * one, and the guard cannot be true. Folded rather than refused, and the fold is about the
     * language rather than about this transpiler: the gate on the hook lists every cast PHP accepts
     * and `(void)` is not among them because it is not one.
     */
    private function impossibleNodePredicate(string $wanted, int $line): ?string
    {
        if ($wanted === 'PHPStan\\Node\\Printer\\Void_' || $wanted === 'PhpParser\\Node\\Expr\\Cast\\Void_') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a void-cast test, which only the PHP target carries', $line);
            }

            return $this->unreachable(
                'a `(void)` cast is a parse error in PHP, so no analysable file holds one and the guard '
                . 'reading for it cannot hold',
            );
        }

        return null;
    }

    /**
     * `<handle> === null` for the two handles whose absent value the rule reads as null, or null for the rest.
     *
     * Both are cases where the original's absent value and the port's are the same fact spelled differently,
     * which is why they fold into the null test rather than comparing against something the helper never
     * returns.
     *
     * @param Descriptor $subject
     */
    private function absenceTest(array $subject, int $line): ?string
    {
        // `$node === null` on a normalised call, which is the guard the argument normaliser's failure is
        // read through. It fails only where an argument is named -- all three of its null paths sit after
        // the `$hasNamedArgs` early return, phar `:213` -- so the test becomes the named-argument question
        // directly. Wider than the original by construction: PHPStan reorders a named call successfully
        // where it can and reports on the reordered positions, and this skips every named call.
        // {@see Runtime\Arguments::hasNamedArgument()} carries what that costs on a real corpus, which is
        // nothing on the one measured and not nothing in principle.
        if ($subject['kind'] === 'normalised-call') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('an argument-normalisation guard, which only the PHP target carries', $line);
            }

            $this->context->runtimeHelpers['Support'] = true;

            return 'Support::hasNamedArgument($context, $node)';
        }

        // `$tag === null` on the head of a tag list, which is absent rather than empty. The helper answers
        // null for a tag nobody wrote and the empty string for one written with no value, and the original
        // tells those apart too: `array_shift()` on an empty list is null, and `(string) $tag->value` on a
        // bare tag is ''.
        if ($subject['kind'] === 'doc-tag') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a docblock tag null test, which only the PHP target carries', $line);
            }

            return $this->operand($subject) . ' === null';
        }

        return null;
    }

    /**
     * Every property the constructor writes, by name, whether by assignment or by promotion.
     *
     * The half of {@see collectFixedProperties()} that decides what is *not* fixed. Split out because that
     * method crossed the per-function complexity limit with it inline, and a new baseline entry is the one
     * thing this repository's baseline discipline forbids -- a rising number on an existing entry is the cost
     * of coverage, a new entry is a class or method that has stopped being readable.
     *
     * @return array<string, true>
     */
    private function propertiesTheConstructorSets(ClassLike $class): array
    {
        $constructor = $class->getMethod('__construct');
        if (! $constructor instanceof ClassMethod) {
            return [];
        }

        $assigned = [];
        foreach ((new NodeFinder())->findInstanceOf([$constructor], Assign::class) as $assign) {
            if ($assign->var instanceof PropertyFetch && $this->isThis($assign->var->var)) {
                $name = $this->identifierName($assign->var->name);
                if ($name !== null) {
                    $assigned[$name] = true;
                }
            }
        }

        // A promoted parameter is an assignment PHP writes for the rule, so it counts the same way.
        foreach ($constructor->params as $parameter) {
            if ($parameter->flags !== 0 && $parameter->var instanceof Variable && is_string($parameter->var->name)) {
                $assigned[$parameter->var->name] = true;
            }
        }

        return $assigned;
    }

    /**
     * A property initialised to a literal and never assigned again, which is a constant wearing `$this->`.
     *
     * `StrictFunctionCallsRule` writes its function-to-position table as `private array $functionArguments =
     * ['in_array' => 2, ..]` where another rule would write `private const`. Nothing wires it, nothing
     * assigns it, and the rule reads it exactly as it reads a constant map -- `array_key_exists($name,
     * $this->functionArguments)` and then the value.
     *
     * **Only where the constructor cannot have changed it**, which is the whole condition: a property the
     * constructor assigns is a configured value and belongs to the tables that carry a package's wiring,
     * where a *default* the constructor never touches is fixed at transpile time. Reading a reassigned one
     * as fixed would emit a plugin carrying the declaration's value while the original carries the
     * constructor's.
     */
    private function collectFixedProperties(ClassLike $class): void
    {
        $assigned = $this->propertiesTheConstructorSets($class);

        foreach ($class->getProperties() as $declaration) {
            foreach ($declaration->props as $property) {
                $name = (string) $property->name;
                if (isset($assigned[$name]) || ! $property->default instanceof Array_) {
                    continue;
                }

                $this->collectConstantArray($name, $property->default, $property->getStartLine());
            }
        }
    }

    /**
     * One `const NAME = <value>;`, into whichever table its value shape belongs to.
     *
     * A value this cannot resolve is left uncollected rather than refused here: the refusal belongs at the
     * use site, which names the constant that failed and the line that reached for it.
     */
    private function collectOneConstant(string $name, Expr $value, int $line): void
    {
        if ($value instanceof String_) {
            $this->context->constants[$name] = $value->value;

            return;
        }

        // `const FOO = Bar::class;` is a string constant whose value is statically known, and the resolver
        // already turns `Bar::class` into an FQCN through the rule file's own imports. Refusing it as "not a
        // string constant" was a claim about the language rather than about the rule, and the kind of refusal
        // that sizes work wrongly: it named an obstacle that was not there and hid the one that was.
        if ($value instanceof ClassConstFetch) {
            try {
                $this->context->constants[$name] = $this->resolveClassConstant($value, $value->getStartLine());
            } catch (Refusal) {
            }

            return;
        }

        if ($value instanceof Int_) {
            $this->context->intConstants[$name] = $value->value;

            return;
        }

        if ($value instanceof Array_) {
            $this->collectConstantArray($name, $value, $line);
        }
    }

    /** The string members of a constant array, or nothing when any member is not resolvable to one. */
    private function collectConstantArray(string $name, Array_ $value, int $line): void
    {
        $this->collectConstantKeys($name, $value);

        $values = [];
        foreach ($value->items as $item) {
            if ($item === null) {
                return;
            }

            try {
                $values[] = $this->rawStringLiteral($item->value, $line);
            } catch (Refusal) {
                return; // not resolvable to strings; leave the constant unresolved
            }
        }

        $this->context->arrayConstants[$name] = $values;
    }

    /**
     * Translates the argument of `RuleErrorBuilder::message()` into a Rust expression producing the
     * message. `Issue::error` takes `impl Into<String>`, so a literal and a `format!` both fit.
     */
    private function translateMessageExpression(Expr $expr): string
    {
        if ($expr instanceof String_) {
            return '"' . addcslashes($expr->value, '"\\') . '"';
        }

        if ($expr instanceof ClassConstFetch) {
            return '"' . addcslashes($this->selfConstant($expr), '"\\') . '"';
        }

        if ($expr instanceof Variable && is_string($expr->name)) {
            $local = $this->context->locals[$expr->name] ?? null;
            if (($local['kind'] ?? null) === 'message') {
                return $local['rust'];
            }

            throw new Refusal("\${$expr->name} is not a message built in this rule", $expr->getStartLine());
        }

        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'sprintf'
        ) {
            return $this->translateSprintf($expr);
        }

        // `"{$a} uses {$b} but does not implement {$c}."` — a message written as an interpolation rather than
        // through `sprintf()`. The same pieces, joined the way the target joins strings; each interpolated part
        // goes through the message-argument renderer, so a part with no string rendering refuses by its kind.
        if ($expr instanceof InterpolatedString) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('an interpolated message, which only the PHP target carries', $expr->getStartLine());
            }

            $parts = [];
            foreach ($expr->parts as $part) {
                if ($part instanceof InterpolatedStringPart) {
                    $parts[] = $this->context->backend->bytes($part->value);

                    continue;
                }

                if (! $part instanceof Expr) {
                    throw new Refusal('a message interpolates something that is not an expression', $expr->getStartLine());
                }

                $parts[] = $this->stringValue($part, $expr->getStartLine());
            }

            $this->context->messageIsExpression = true;

            return implode(' . ', $parts);
        }

        // `$this->includeOperandTypesInErrorMessage ? sprintf('.. %s ..', $a) : '..'` — a rule whose message
        // shape is a configured choice rather than a fact about the subject. Both arms are messages and the
        // condition is the rule's own flag, so the emitted plugin carries the same ternary and a consumer
        // gets whichever arm their configuration selects.
        //
        // Not resolved at emit time against the package default: that bakes one configuration into the file
        // and makes the other unreachable, which is the `emitted: 4` against `emitted: 3` mistake this
        // repository already recorded once. A message belongs to its configuration as much as a count does.
        if ($expr instanceof Ternary && $expr->if instanceof Expr) {
            return $this->messageChosenByAFlag($expr);
        }

        throw new Refusal('message expression outside the vocabulary: ' . $this->describe($expr), $expr->getStartLine());
    }

    /**
     * A message whose shape a configured flag chooses, carried as the same ternary.
     *
     * `$this->includeOperandTypesInErrorMessage ? sprintf('.. %s ..', $a) : '..'` in
     * `DisallowedLooseComparisonRule`. Both arms are messages and the condition is the rule's own flag, so
     * the emitted plugin keeps the choice and a consumer gets whichever arm their configuration selects.
     *
     * Not resolved at emit time against the package default: that bakes one configuration into the file and
     * makes the other unreachable, which is the `emitted: 4` against `emitted: 3` mistake this repository
     * already recorded once. A message belongs to its configuration as much as a count does.
     */
    private function messageChosenByAFlag(Ternary $expr): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a message chosen by a flag, which only the PHP target carries', $expr->getStartLine());
        }

        if (! $expr->if instanceof Expr) {
            throw new Refusal('a short ternary as a message', $expr->getStartLine());
        }

        $condition = $this->predicate($expr->cond);
        $whenTrue = $this->translateMessageExpression($expr->if);
        $whenFalse = $this->translateMessageExpression($expr->else);
        $this->context->messageIsExpression = true;

        return '(' . $condition . ' ? ' . $whenTrue . ' : ' . $whenFalse . ')';
    }

    /** `sprintf(<format>, <args>)` -> `format!("...", ...)`, with PHP's specifiers rewritten. */
    private function translateSprintf(FuncCall $expr): string
    {
        $args = $expr->getArgs();
        if ($args === []) {
            throw new Refusal('sprintf() without a format', $expr->getStartLine());
        }

        $formatArg = $args[0]->value;

        // `<a description the port cannot read> ?? '<literal>'`. `getDeprecatedDescription()` is PHPStan
        // reading the `@deprecated` text out of a docblock, and mago's `ConstantMetadata` carries the flag
        // and no text at all — checked field by field. So the left side is always null here and the format is
        // always the literal, which is what PHPStan itself uses for every built-in constant, none of which
        // has a docblock. A user-defined constant with `@deprecated Use X instead.` gets that sentence from
        // PHPStan and the generic one from the port: a message divergence at a site both engines report, not
        // a finding either of them misses.
        if ($formatArg instanceof Coalesce && $formatArg->right instanceof String_) {
            $formatArg = $formatArg->right;
        }

        $format = match (true) {
            $formatArg instanceof String_ => $formatArg->value,
            $formatArg instanceof ClassConstFetch => $this->selfConstant($formatArg),
            default => throw new Refusal('sprintf() format is not a literal or a class constant', $expr->getStartLine()),
        };

        [$rustFormat, $expected] = $this->rustFormat($format, $expr->getStartLine());
        $values = array_slice($args, 1);
        if (count($values) !== $expected) {
            throw new Refusal(
                sprintf('sprintf() has %d placeholders but %d arguments', $expected, count($values)),
                $expr->getStartLine(),
            );
        }

        $translated = [];
        foreach ($values as $value) {
            $translated[] = $this->stringValue($value->value, $expr->getStartLine());
        }

        if (Transpiler::$target === 'php') {
            // PHP keeps its own format string, so the placeholders do not need translating; only the
            // values do, and those have already been rendered for this target.
            return 'sprintf(' . $this->context->backend->bytes($format)
                . ($translated === [] ? '' : ', ' . implode(', ', $translated)) . ')';
        }

        return 'format!("' . $rustFormat . '"' . ($translated === [] ? '' : ', ' . implode(', ', $translated)) . ')';
    }

    /**
     * PHP's format specifiers as Rust's, plus the escaping each language needs.
     *
     * @return array{string, int} the Rust format string and how many arguments it consumes
     */
    private function rustFormat(string $format, int $line): array
    {
        $out = '';
        $count = 0;
        $length = strlen($format);
        for ($i = 0; $i < $length; ++$i) {
            $char = $format[$i];
            if ($char === '{' || $char === '}') {
                $out .= $char . $char; // Rust escapes braces by doubling them

                continue;
            }

            if ($char === '"' || $char === '\\') {
                $out .= '\\' . $char;

                continue;
            }

            if ($char !== '%') {
                $out .= $char;

                continue;
            }

            $rest = substr($format, $i);
            if (str_starts_with($rest, '%%')) {
                $out .= '%';
                ++$i;

                continue;
            }

            if (preg_match('/^%(?:\.(\d+))?([sdf])/', $rest, $match) !== 1) {
                throw new Refusal('unsupported sprintf specifier near "' . substr($rest, 0, 6) . '"', $line);
            }

            $out .= $match[1] === '' ? '{}' : '{:.' . $match[1] . '}';
            ++$count;
            $i += strlen($match[0]) - 1;
        }

        return [$out, $count];
    }

    /**
     * Whether every element of a written list is a `::class` fetch.
     *
     * The provenance decides what the comparison is *against*. `[Name::class, FullyQualified::class]` is a
     * list of class names, and PHPStan compares it to `$node->class->toString()` — which php-parser has
     * already resolved through the file's imports. Mago's tree keeps the name as written, so comparing the
     * written text to a fully-qualified list is silent on exactly the imported spelling the rule targets.
     * {@see oneOf} asks the resolved name instead when this holds.
     *
     * A mixed list is refused rather than guessed: half the elements would need one operand and half the
     * other, and there is no single comparison that answers both.
     *
     * Only literal `::class` fetches count. `SensioClass::IS_GRANTED` folds to a fully-qualified *string* and
     * is indistinguishable from one a rule wrote out, which is why this reads the node and not the value.
     */
    private function classNameList(Expr $expr, int $line): bool
    {
        if (! $expr instanceof Array_ || $expr->items === []) {
            return false;
        }

        $classNames = 0;
        foreach ($expr->items as $item) {
            if ($item !== null
                && $item->value instanceof ClassConstFetch
                && $this->memberName($item->value->name, $line) === 'class'
            ) {
                ++$classNames;
            }
        }

        if ($classNames !== 0 && $classNames !== count($expr->items)) {
            throw new Refusal('list mixes ::class fetches with other elements, which compare against different operands', $line);
        }

        return $classNames !== 0;
    }

    /**
     * `SomeClass::A_LIST` where the class is one the index can find and the constant is a list of strings.
     *
     * Read by collecting that class's own constants into a scratch scope rather than by reaching into the
     * current one: a constant of the same name on both classes must not shadow, and the collector already
     * walks a hierarchy nearest-first for exactly that reason.
     *
     * @return list<string>|null null when the expression is not that shape, so the caller carries on
     */
    private function namedClassStringList(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof ClassConstFetch
            || ! $expr->class instanceof Name
            || in_array($expr->class->toString(), ['self', 'static', 'parent'], true)
        ) {
            return null;
        }

        $found = $this->findClassByName($expr->class->getLast());
        if ($found === null) {
            return null;
        }

        $constant = $this->memberName($expr->name, $line);
        $saved = $this->context->arrayConstants;
        $savedConstants = $this->context->constants;
        $savedInts = $this->context->intConstants;
        $this->context->arrayConstants = [];
        $this->context->constants = [];
        $this->context->intConstants = [];

        try {
            $this->collectConstants($found['class']);

            return $this->context->arrayConstants[$constant] ?? null;
        } finally {
            $this->context->arrayConstants = $saved;
            $this->context->constants = $savedConstants;
            $this->context->intConstants = $savedInts;
        }
    }

    /**
     * `preg_split(<pattern>, <text>, -1, PREG_SPLIT_NO_EMPTY)` as a descriptor over the pieces.
     *
     * The flags are checked rather than ignored. `PREG_SPLIT_NO_EMPTY` is what the one caller in the corpus
     * writes and what {@see Runtime\Text::splitByPattern()} implements; any other limit or flag set produces
     * a different list, and answering with this one would hand the rule pieces it did not ask for.
     *
     * @return Descriptor
     */
    private function splitByPattern(FuncCall $value, int $line): array
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a runtime split, which only the PHP target carries', $line);
        }

        $args = $value->getArgs();
        if (count($args) !== 4
            || ! $args[2]->value instanceof UnaryMinus
            || ! $args[2]->value->expr instanceof Int_
            || $args[2]->value->expr->value !== 1
            || ! $args[3]->value instanceof ConstFetch
            || $args[3]->value->name->toString() !== 'PREG_SPLIT_NO_EMPTY'
        ) {
            throw new Refusal(
                'preg_split() with a limit or flags other than `-1, PREG_SPLIT_NO_EMPTY`, which split into '
                . 'different pieces',
                $line,
            );
        }

        $pattern = $this->bytesValue($args[0]->value, $line);
        $subject = $this->resolve($args[1]->value, $line);
        if (! in_array($subject['kind'], ['bytes', 'class-name'], true)) {
            throw new Refusal("preg_split() over a {$subject['kind']}", $line);
        }

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'text-parts',
            'php' => 'Support::splitByPattern(' . $this->operand($subject) . ', ' . $pattern . ')',
        ];
    }

    /**
     * A list of string literals, written inline or as one of the rule's own constants.
     *
     * @return list<string>
     */
    private function stringList(Expr $expr, int $line): array
    {
        if ($expr instanceof ClassConstFetch
            && $expr->class instanceof Name
            && in_array($expr->class->toString(), ['self', 'static'], true)
            && isset($this->context->arrayConstants[$this->memberName($expr->name, $expr->getStartLine())])
        ) {
            return $this->context->arrayConstants[$this->memberName($expr->name, $expr->getStartLine())];
        }

        // The same constant on a *named* class in the same package. `DoctrineEvents::ORM_LIST` is the shape:
        // a plain array of strings, known at transpile time exactly as `self::` one is, and the only reason it
        // was refused is that the arm above reads the constants the current class collected. Resolved through
        // the same index the static-helper inliner uses, so a name that resolves to no file still refuses.
        $named = $this->namedClassStringList($expr, $line);
        if ($named !== null) {
            return $named;
        }

        if ($expr instanceof Array_) {
            $values = [];
            foreach ($expr->items as $item) {
                if ($item === null) {
                    throw new Refusal('list contains a hole rather than a string literal', $line);
                }

                // A constant standing for a string, resolved the same way a name argument is: the rules that
                // reach here list `SensioClass::IS_GRANTED` and `SymfonyFunctionName::SERVICE`, constants on
                // *other* classes in the same package, and `Name::class`. Each is known at transpile time
                // exactly as a literal would be, so the emitted comparison is against the value. Not a
                // catch-all: `rawStringLiteral()` refuses a variable, an array and a dynamic class alike, and
                // the item is named in the refusal so a new shape says which one stopped it.
                if (! $item->value instanceof String_) {
                    try {
                        $values[] = $this->rawStringLiteral($item->value, $line);

                        continue;
                    } catch (Refusal) {
                        throw new Refusal(sprintf(
                            'list contains %s rather than a string literal',
                            $this->describe($item->value),
                        ), $line);
                    }
                }

                $values[] = $item->value->value;
            }

            return $values;
        }

        // A property the *package* supplies no single value for, where the deeper answer is the operative
        // one: which of the four ways it is unsupplied. Resolving it raises that refusal instead of this
        // one, which describes the expression and says nothing about why no list exists.
        if ($this->readsAnUnsuppliedProperty($expr)) {
            $this->resolve($expr, $line);
        }

        throw new Refusal('not a resolvable list of strings', $line);
    }

    /** Records something survey mode took for granted, once per distinct assumption. */
    public function assume(string $note): void
    {
        if (! in_array($note, $this->context->assumed, true)) {
            $this->context->assumed[] = $note;
        }
    }

    /**
     * Enters a helper being inlined, refusing one that reaches itself.
     *
     * {@see $inlining} says why this is a cycle check rather than a depth cap. `$what` names the relation in
     * the refusal, because "following" and "inlining" are different failures to read.
     */
    private function enterInline(string $name, string $what, int $line): void
    {
        if (in_array($name, $this->context->inlining, true)) {
            throw new Refusal("{$what} {$name}() reaches {$name}() again, so it cannot be inlined", $line);
        }

        if (count($this->context->inlining) >= self::INLINE_DEPTH_LIMIT) {
            throw new Refusal("{$what} {$name}() nests deeper than " . self::INLINE_DEPTH_LIMIT, $line);
        }

        $this->context->inlining[] = $name;
        ++$this->context->inlineDepth;
    }

    /** Leaves the helper {@see enterInline()} entered. */
    private function leaveInline(): void
    {
        array_pop($this->context->inlining);
        --$this->context->inlineDepth;
    }

    /**
     * Inlines a PHP method whose source we can find, as a Rust boolean expression.
     *
     * This replaces hand-written translations of helper predicates. A helper is just a function in a
     * file: parse it, bind its parameters to the caller's arguments, and translate its body with the
     * same vocabulary as the rule itself. Only two body shapes are accepted — a single `return`, and
     * a chain of `if (..) { return <bool>; }` ending in a `return` — because anything else is a
     * different feature (loops, accumulators) rather than a different helper.
     *
     * @param list<Arg> $args
     * @param array<string, string>|null $uses the `use` map of the file the helper is declared in, so a name
     *                                         written there resolves against its own imports rather than the
     *                                         calling rule's
     */
    private function inlineMethod(ClassLike $class, string $methodName, array $args, int $line, ?array $uses = null): string
    {
        $method = null;
        foreach ($class->getMethods() as $candidate) {
            if ((string) $candidate->name === $methodName) {
                $method = $candidate;
                break;
            }
        }

        if ($method === null) {
            throw new Refusal("no method {$methodName}() to inline", $line);
        }

        // Bind the parameters, then translate the body in the helper's own constant scope.
        $savedLocals = $this->context->locals;
        $savedLiterals = $this->context->literals;
        $savedCaches = $this->context->caches;
        $savedConstants = $this->context->constants;
        $savedInts = $this->context->intConstants;
        $savedArrayConstants = $this->context->arrayConstants;
        $savedClass = $this->context->currentClass;
        $savedUses = $this->context->useMap;

        $this->context->locals = $this->bindParameters($method, $args, $methodName, $line);
        $this->context->constants = [];
        $this->context->intConstants = [];
        $this->context->arrayConstants = [];
        $this->context->currentClass = $class;
        if ($uses !== null) {
            $this->context->useMap = $uses;
        }

        $this->collectConstants($class);
        $this->enterInline($methodName, 'inlining', $line);

        try {
            return $this->translateMethodAsPredicate($method, $line);
        } finally {
            $this->leaveInline();
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
            $this->context->constants = $savedConstants;
            $this->context->intConstants = $savedInts;
            $this->context->arrayConstants = $savedArrayConstants;
            $this->context->currentClass = $savedClass;
            $this->context->useMap = $savedUses;
        }
    }

    /**
     * Bind a helper's parameters to the caller's arguments, as descriptors the body can then resolve.
     *
     * @param array<Arg> $args
     *
     * @return array<string, Descriptor>
     */
    private function bindParameters(ClassMethod $method, array $args, string $methodName, int $line): array
    {
        $bound = [];
        $args = array_values($args);
        foreach ($method->params as $index => $param) {
            if (! $param->var instanceof Variable || ! is_string($param->var->name)) {
                throw new Refusal("{$methodName}() has a parameter that is not a simple variable", $line);
            }

            if (! isset($args[$index])) {
                // A parameter with a default is optional, and a call that omits it is ordinary PHP. Refusing
                // those made the *reason* a rule was refused depend on which version of an unrelated vendor
                // package was installed — `Strings::match()` grew a third parameter — which CI caught as an
                // unstable census rather than as anything about the rule.
                if ($param->default instanceof Expr) {
                    continue;
                }

                throw new Refusal("{$methodName}() is called with fewer arguments than it declares", $line);
            }

            $argument = $args[$index]->value;

            // A literal argument is also known at transpile time, and a helper may use it where a literal is
            // required — `rtrim($namespace, '\\') . '\\'` with `$namespace` bound to `'App'`. Recorded
            // alongside the descriptor rather than instead of it, since the same parameter may be read either
            // way in the same body.
            try {
                $literal = $this->rawStringLiteral($argument, $line);
            } catch (Refusal) {
                $literal = null;
            }

            if ($literal !== null) {
                $this->context->literals[$param->var->name] = $literal;
                $bound[$param->var->name] = [
                    'rust' => $this->context->backend->bytes($literal),
                    'kind' => 'bytes',
                    'php' => $this->context->backend->bytes($literal),
                ];

                continue;
            }

            unset($this->context->literals[$param->var->name]);

            // A PHPStan service the rule was constructed with is not a value the plugin carries, and reading
            // one refuses. Its *calls* do translate though — `$reflectionProvider->hasClass()` becomes a
            // codebase question — so the parameter binds to the service by name and the inlined body's
            // `$reflectionProvider->..` reaches the same translation `$this->reflectionProvider->..` does.
            $service = $this->serviceArgument($argument, $line);
            if ($service !== null) {
                $bound[$param->var->name] = ['rust' => self::PHP_ONLY, 'kind' => 'service', 'service' => $service];

                continue;
            }

            // A parameter the helper declares `bool` takes a condition, not a value, and the two are
            // translated by different halves of this class: `$node->isAbstract()` answers as a predicate and
            // refuses as an access path. Gated on the *declared* type rather than on the argument's shape,
            // because translating speculatively can inline a helper as a side effect and leave its lines
            // behind when the value turns out not to be a condition — the same reason the assignment path
            // restricts itself to expressions that can only be conditions.
            if ($param->type instanceof Identifier && $param->type->toLowerString() === 'bool') {
                $condition = '(' . $this->translateCondition($argument) . ')';
                $bound[$param->var->name] = ['rust' => $condition, 'kind' => 'bool', 'php' => $condition];

                continue;
            }

            // `$scope` is the analysis context on both sides, so it needs no descriptor.
            $descriptor = $argument instanceof Variable && $argument->name === 'scope'
                ? ['rust' => 'context', 'kind' => 'scope']
                : $this->resolve($argument, $line);

            // What the caller's own `instanceof` established travels with the argument. The narrowing is
            // recorded against the *caller's* variable, and the helper reads a differently named parameter, so
            // without this the fact stops at the call: `NoProtectedClassStmtRule` tests
            // `$classStmt instanceof ClassMethod`, hands the member to a helper taking `ClassMethod`, and the
            // helper's `->name` read is then asked of the mixed member again.
            $narrowed = $this->context->narrowedKinds[$this->exprKey($argument)] ?? null;
            if ($narrowed !== null && ! isset($descriptor['as'])) {
                $descriptor['as'] = $narrowed;
            }

            $bound[$param->var->name] = $descriptor;
        }

        return $bound;
    }

    /**
     * The PHPStan service an argument holds, or null when it holds something else.
     *
     * Reads both spellings: the rule's own `$this->reflectionProvider`, and a parameter already bound to the
     * service by an outer inlining — a shim passes one on, and the depth is unbounded in principle.
     */
    private function serviceArgument(Expr $argument, int $line): ?string
    {
        if ($argument instanceof PropertyFetch
            && $argument->var instanceof Variable
            && $argument->var->name === 'this'
        ) {
            return $this->context->injected[$this->memberName($argument->name, $line)] ?? null;
        }

        if ($argument instanceof Variable && is_string($argument->name)) {
            $local = $this->context->locals[$argument->name] ?? null;

            return ($local['kind'] ?? null) === 'service' ? ($local['service'] ?? null) : null;
        }

        return null;
    }

    /**
     * `foreach (<items> as $item) { if (<cond>) { return true; } }` as one "any of them" expression.
     *
     * The shape a predicate helper uses to ask whether *some* member satisfies something —
     * `NoEloquentWithPropertyRule::declaresWithProperty()` asks it of a property's declared names. It is the
     * same question `array_any()` asks, so it emits the same combinator rather than a loop: a helper is
     * inlined as an expression, and a loop is not one.
     */
    private function foreachAsAny(Foreach_ $statement, int $depth = 0): string
    {
        // `foreach ($x->attrGroups as $g) { foreach ($g->attrs as $a) { if ($a->name->toString() === <lit>) ... } }`
        // — two loops and a comparison that together ask one question: does the declaration carry that
        // attribute. Recognised whole rather than mapped field by field, which is what `->attrGroups` refuses
        // to do and says so: metadata carries the names flattened and resolved, so answering `->attrs` and
        // `->name` from that list would be three mappings pretending the tree has a shape it does not.
        //
        // The literal still comes from the rule's own source, so no table holds the package's constant.
        $attribute = $this->attributeGroupsAsQuestion($statement);
        if ($attribute !== null) {
            return $attribute;
        }

        if ($statement->byRef || $statement->keyVar instanceof Expr) {
            throw new Refusal('a foreach in an inlined helper that binds a key or a reference', $statement->getStartLine());
        }

        $item = $statement->valueVar;
        if (! $item instanceof Variable || ! is_string($item->name)) {
            throw new Refusal('a foreach in an inlined helper over something other than a simple variable', $statement->getStartLine());
        }

        $body = $statement->stmts;

        $subject = $this->resolve($statement->expr, $statement->getStartLine());

        // The classes a type names, iterated: the same list a loop in the rule's own body gets, and for the
        // same reason — the single-class reduction would go quiet on a union receiver.
        if ($subject['kind'] === 'sole-class' && Transpiler::$target === 'php') {
            $subject = [
                'rust' => self::PHP_ONLY,
                'kind' => 'class-names',
                'php' => $this->handlePart($subject, 'listPhp', $statement->getStartLine()),
            ];
        }

        if (! isset(Vocabulary::ITERABLES[$subject['kind']])) {
            throw new Refusal(
                $this->noIterationRefusal($statement->expr, $subject['kind']) . ', in an inlined helper',
                $statement->getStartLine(),
            );
        }

        $saved = $this->context->locals;
        // The loop variable shadows anything of the same name, including a literal an *earlier* inline bound
        // to a parameter called the same thing. `ChecksNamespace` binds `$namespace` to `'App'` for the
        // singular check and iterates a configured list under the same name for the plural one, so without
        // this the second check compares every item against the first check's literal.
        $savedLiterals = $this->context->literals;
        $savedCaches = $this->context->caches;
        unset($this->context->literals[$item->name]);
        $bound = 'item' . ($depth === 0 ? '' : (string) $depth);
        $this->context->locals[$item->name] = [
            'rust' => $bound,
            'kind' => Vocabulary::ITERABLES[$subject['kind']]['item'],
            'php' => '$' . $bound,
        ] + (isset($subject['as']) ? ['as' => $subject['as']] : []);

        try {
            $predicate = $this->anyBodies($body, $depth);
        } finally {
            $this->context->locals = $saved;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
        }

        if (Transpiler::$target === 'php') {
            return $this->context->backend->call('any_of', [
                $this->operand($subject),
                "static fn (\${$bound}): bool => {$predicate}",
            ]);
        }

        $iterable = str_replace('{rust}', $subject['rust'], Vocabulary::ITERABLES[$subject['kind']]['iter']);

        return "{$iterable}.any(|{$bound}| {$predicate})";
    }

    /**
     * A loop body reduced to the predicate "this item matches".
     *
     * One guard is the common shape. A longer body is accepted when every statement before the last is either
     * a `continue` guard — a reason this item does *not* match — or a local binding the last one reads:
     * `isDebugHelperMethodCall()` skips a class with no such method, reads the declaring class, then matches on
     * its prefix. Folded, that is `! skipped && matched`, which is what the loop computes.
     *
     * @param array<Stmt> $body
     */
    private function anyBodies(array $body, int $depth): string
    {
        if ($body === []) {
            throw new Refusal('a foreach in an inlined helper with an empty body');
        }

        $last = array_pop($body);
        $conditions = [];
        $matches = [];
        foreach ($body as $statement) {
            // A binding the final condition reads. Bound rather than emitted: this is one expression.
            if ($statement instanceof Expression && $statement->expr instanceof Assign) {
                $this->bindLocal($statement->expr, $statement->getStartLine());

                continue;
            }

            if ($statement instanceof If_
                && $statement->elseifs === []
                && ! $statement->else instanceof Else_
                && count($statement->stmts) === 1
                && $statement->stmts[0] instanceof Continue_
            ) {
                // `continue` says this item does not match, so the loop matches when the guard does *not* hold.
                $conditions[] = '!(' . $this->stripOuterParentheses($this->translateCondition($statement->cond)) . ')';

                continue;
            }

            // `if (<cond>) { return true; }` before the last statement says the opposite of a `continue`: this
            // item matches, and the rest of the body is not reached. So it is a *disjunct*, where a `continue`
            // guard is a conjunct. `DoctrineEventSubscriberAnalyzer::detect()` is the shape — two membership
            // tests, either of which answers the loop — and the old refusal named the statement rather than
            // the mix.
            if ($this->isMatchingReturnGuard($statement)) {
                /** @var If_ $statement */
                $matches[] = $this->stripOuterParentheses($this->translateCondition($statement->cond));

                continue;
            }

            throw new Refusal(
                'a foreach in an inlined helper whose body is not a guard chain: ' . $this->describe($statement),
                $statement->getStartLine(),
            );
        }

        // Both kinds in one body is not a flat combination: a `continue` after a matching return only guards
        // what comes *after* it, so the answer nests rather than joins. Refused by name until a rule needs it.
        if ($conditions !== [] && $matches !== []) {
            throw new Refusal(
                'a foreach in an inlined helper mixing `continue` guards with returns that match, which do not '
                . 'combine flatly: the `continue` guards only what follows it',
            );
        }

        // A bare `return <the match value>;` after the guards: every guard passed, so this item matches and
        // there is no further condition to add. `NoConstructorAndRequiredTogetherRule::hasAutowiredMethod()`
        // is the shape — four `continue` guards and then `return true` — and `anyBody()` required the last
        // statement to be a guard of its own, which named the statement rather than the shape.
        if ($conditions !== [] && $matches === [] && $this->isMatchingReturn($last)) {
            return count($conditions) === 1 ? $conditions[0] : '(' . implode(' && ', $conditions) . ')';
        }

        $reached = $this->anyBody($last, $depth);
        if ($matches !== []) {
            $matches[] = $reached;

            return '(' . implode(' || ', $matches) . ')';
        }

        $conditions[] = $reached;

        return count($conditions) === 1 ? $conditions[0] : '(' . implode(' && ', $conditions) . ')';
    }

    /**
     * The nested attribute walk as the one question it asks, or null when the loop is not that shape.
     *
     * Every part is matched against the source rather than assumed: the two field names, the single-statement
     * bodies, and the `===` against a literal. Anything else falls through to the ordinary reading, which
     * refuses `->attrGroups` by name — so a walk that asks something *else* of an attribute is still refused
     * rather than answered with this.
     */
    private function attributeGroupsAsQuestion(Foreach_ $statement): ?string
    {
        $groups = $statement->expr;
        if (! $groups instanceof PropertyFetch
            || $this->memberName($groups->name, $statement->getStartLine()) !== 'attrGroups'
            || count($statement->stmts) !== 1
        ) {
            return null;
        }

        $inner = $statement->stmts[0];
        if (! $inner instanceof Foreach_
            || ! $inner->expr instanceof PropertyFetch
            || $this->memberName($inner->expr->name, $inner->getStartLine()) !== 'attrs'
            || $inner->stmts === []
        ) {
            return null;
        }

        $line = $statement->getStartLine();

        // One guard per name the walk accepts. `NoEntityOutsideEntityNamespaceRule` writes two — `Entity` and
        // `Embeddable` — and they are the same question asked of two names, so they join with `||` rather
        // than needing a second shape. A body holding anything that is not one of these guards falls through
        // to the ordinary reading, which refuses `->attrGroups` by name.
        // Guards answering differently are not checked here, and that is measured rather than assumed:
        // {@see tests/Fixtures/Rules/DisagreeingAttributeWalkRule.php} writes one `true` and one `false`, and
        // the inliner refuses it either way — "a foreach in an inlined helper returning both booleans", which
        // names the shape better than a second check here would. The polarity of an agreeing walk is carried
        // by the caller, which wraps this condition in the literal the guards returned.
        $names = [];
        foreach ($inner->stmts as $guard) {
            $named = $this->attributeNameGuard($guard, $inner->valueVar, $line);
            if ($named === null) {
                return null;
            }

            $names[] = $named;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('an attribute-name walk, which only the PHP target carries', $line);
        }

        $subject = $this->resolve($groups->var, $line);
        if ($subject['kind'] !== 'hook-node') {
            throw new Refusal("an attribute-name walk over a {$subject['kind']}", $line);
        }

        $asked = [];
        foreach ($names as $name) {
            $asked[] = 'Support::hasAttributeNamed($context, ' . $this->operand($subject) . ', ' . $name . ')';
        }

        return implode(' || ', $asked);
    }

    /**
     * `if (<the loop item>->name->toString() === '<a literal>') { return <a boolean>; }`, as the name it tests.
     *
     * Every part is matched rather than assumed — the read, the `===`, the literal, the single-statement
     * body — so a walk asking something *else* of an attribute falls through to the ordinary reading, which
     * refuses `->attrGroups` by name. The boolean is not returned: the caller carries the walk's answer.
     */
    private function attributeNameGuard(Stmt $guard, Expr $item, int $line): ?string
    {
        if (! $guard instanceof If_ || $guard->elseifs !== [] || $guard->else instanceof Else_) {
            return null;
        }

        $returned = $this->soleReturn($guard->stmts);
        if (! $returned instanceof Expr || $this->isBooleanLiteral($returned) === null) {
            return null;
        }

        $condition = $guard->cond;
        if (! $condition instanceof Identical || $this->attributeNameRead($condition->left, $item) === null) {
            return null;
        }

        return $this->bytesValue($condition->right, $line);
    }

    /** Whether an expression is `<the loop item>->name->toString()`, which is the attribute's resolved name. */
    private function attributeNameRead(Expr $expr, Expr $item): bool|null
    {
        if (! $expr instanceof MethodCall
            || $this->memberName($expr->name, $expr->getStartLine()) !== 'toString'
            || $expr->getArgs() !== []
            || ! $expr->var instanceof PropertyFetch
            || $this->memberName($expr->var->name, $expr->getStartLine()) !== 'name'
        ) {
            return null;
        }

        return $expr->var->var instanceof Variable
            && $item instanceof Variable
            && $expr->var->var->name === $item->name
            ? true
            : null;
    }

    /** `return <a boolean literal>;` — the loop's answer for an item that reached the end of the body. */
    private function isMatchingReturn(Stmt $statement): bool
    {
        return $statement instanceof Return_
            && $statement->expr instanceof Expr
            && $this->isBooleanLiteral($statement->expr) !== null;
    }

    /** `if (<cond>) { return <a boolean literal>; }` — an item that matches, ending the loop. */
    private function isMatchingReturnGuard(Stmt $statement): bool
    {
        if (! $statement instanceof If_ || $statement->elseifs !== [] || $statement->else instanceof Else_) {
            return false;
        }

        $returned = $this->soleReturn($statement->stmts);

        return $returned instanceof Expr && $this->isBooleanLiteral($returned) !== null;
    }

    /**
     * What a loop answers when an item matches, as the boolean literal it returns.
     *
     * Every return inside the loop has to agree: two polarities in one loop is a different shape, and folding
     * it into one "any of them" would answer the opposite question for half the items.
     */
    private function loopMatchValue(Foreach_ $statement): string
    {
        $values = [];
        foreach ((new NodeFinder())->findInstanceOf([$statement], Return_::class) as $return) {
            $literal = $return->expr instanceof Expr ? $this->isBooleanLiteral($return->expr) : null;
            if ($literal === null) {
                throw new Refusal('a foreach in an inlined helper returning something other than a boolean', $return->getStartLine());
            }

            $values[$literal] = true;
        }

        if (count($values) !== 1) {
            throw new Refusal('a foreach in an inlined helper returning both booleans', $statement->getStartLine());
        }

        return array_key_first($values);
    }

    private function anyBody(Stmt $body, int $depth): string
    {
        if ($body instanceof Foreach_) {
            if ($depth >= self::INLINE_DEPTH_LIMIT) {
                throw new Refusal('an "any of them" loop nested deeper than ' . self::INLINE_DEPTH_LIMIT, $body->getStartLine());
            }

            return $this->stripOuterParentheses($this->foreachAsAny($body, $depth + 1));
        }

        if (! $body instanceof If_ || $body->elseifs !== [] || $body->else instanceof Else_) {
            throw new Refusal('a foreach in an inlined helper whose body is not a single guard', $body->getStartLine());
        }

        $returned = $this->soleReturn($body->stmts);
        if (! $returned instanceof Expr || $this->isBooleanLiteral($returned) === null) {
            throw new Refusal('a foreach in an inlined helper that does not return a boolean when it matches', $body->getStartLine());
        }

        return $this->stripOuterParentheses($this->translateCondition($body->cond));
    }

    /**
     * The expression a memoised helper memoises, or null when the body is not that shape.
     *
     * A cache around a pure question is invisible to the answer, so the generated plugin computes the question
     * and is done. Two spellings, both in the corpus:
     *
     *     static $cache = []; if (! array_key_exists($k, $cache)) { $cache[$k] = <expr>; } return $cache[$k];
     *     static $cache = []; $k = ..; if (array_key_exists($k, $cache)) { return $cache[$k]; }
     *                         return $cache[$k] = <expr>;
     *
     * Recognised as a whole rather than statement by statement, because `static $cache` on its own says nothing
     * about whether dropping it is sound.
     */
    private function memoisedExpression(ClassMethod $method): ?Expr
    {
        $statements = $method->stmts ?? [];

        // The second spelling binds the key between the declaration and the cache logic. The binding is dropped
        // with the cache, so it may only serve the key: an expression reading it would lose its value.
        $keyed = $this->keyedMemoisation($statements);
        if ($keyed instanceof Expr) {
            return $keyed;
        }

        if (count($statements) !== 3
            || ! $statements[0] instanceof Static_
            || ! $statements[1] instanceof If_
            || ! $statements[2] instanceof Return_
        ) {
            return null;
        }

        [$declaration, $fill, $return] = $statements;
        if (count($declaration->vars) !== 1 || ! $declaration->vars[0]->var instanceof Variable) {
            return null;
        }

        $cache = $declaration->vars[0]->var->name;
        if (! is_string($cache)
            || ! $return->expr instanceof ArrayDimFetch
            || ! $return->expr->var instanceof Variable
            || $return->expr->var->name !== $cache
            || count($fill->stmts) !== 1
        ) {
            return null;
        }

        $only = $fill->stmts[0];
        if (! $only instanceof Expression
            || ! $only->expr instanceof Assign
            || ! $only->expr->var instanceof ArrayDimFetch
            || ! $only->expr->var->var instanceof Variable
            || $only->expr->var->var->name !== $cache
        ) {
            return null;
        }

        return $only->expr->expr;
    }

    /**
     * The expression memoised by the read-first spelling of the cache, or null when the body is not it.
     *
     * `static $cache = []; $k = ..; if (array_key_exists($k, $cache)) { return $cache[$k]; }
     * return $cache[$k] = <expr>;`
     *
     * @param array<Stmt> $statements
     */
    private function keyedMemoisation(array $statements): ?Expr
    {
        if (count($statements) < 3 || ! $statements[0] instanceof Static_) {
            return null;
        }

        $declaration = $statements[0];
        if (count($declaration->vars) !== 1 || ! $declaration->vars[0]->var instanceof Variable) {
            return null;
        }

        $cache = $declaration->vars[0]->var->name;
        if (! is_string($cache)) {
            return null;
        }

        $rest = array_slice($statements, 1);

        // Any bindings between the declaration and the cache logic serve the key, and the key goes away with
        // the cache. Collected so the memoised expression can be checked against them.
        $bound = [];
        while (($rest[0] ?? null) instanceof Expression
            && $rest[0]->expr instanceof Assign
            && $rest[0]->expr->var instanceof Variable
            && is_string($rest[0]->expr->var->name)
        ) {
            $bound[] = $rest[0]->expr->var->name;
            array_shift($rest);
        }

        if (count($rest) !== 2 || ! $rest[0] instanceof If_ || ! $rest[1] instanceof Return_) {
            return null;
        }

        [$hit, $miss] = $rest;
        if (! $this->readsCache($hit, $cache) || ! $miss->expr instanceof Assign) {
            return null;
        }

        $fill = $miss->expr;
        if (! $fill->var instanceof ArrayDimFetch
            || ! $fill->var->var instanceof Variable
            || $fill->var->var->name !== $cache
        ) {
            return null;
        }

        foreach ((new NodeFinder())->findInstanceOf([$fill->expr], Variable::class) as $read) {
            if (is_string($read->name) && in_array($read->name, $bound, true)) {
                return null;
            }
        }

        return $fill->expr;
    }

    /** `if (array_key_exists($k, $cache)) { return $cache[$k]; }` — the cache-hit branch, and nothing else. */
    private function readsCache(If_ $hit, string $cache): bool
    {
        if ($hit->elseifs !== [] || $hit->else instanceof Else_ || count($hit->stmts) !== 1) {
            return false;
        }

        $only = $hit->stmts[0];

        return $only instanceof Return_
            && $only->expr instanceof ArrayDimFetch
            && $only->expr->var instanceof Variable
            && $only->expr->var->name === $cache
            && $hit->cond instanceof FuncCall
            && $hit->cond->name instanceof Name
            && $hit->cond->name->toString() === 'array_key_exists'
            // The table asked about has to be the cache this recognised. Without it a body checking one array
            // and returning from another would be read as a memoisation of neither.
            && ($hit->cond->getArgs()[1]->value ?? null) instanceof Variable
            && $hit->cond->getArgs()[1]->value->name === $cache;
    }

    /**
     * `if (outer) { <bindings> if (inner) return <bool>; }` folded into the helper's guard chain.
     *
     * A guard that exits is `if (cond) return <bool>;` and folds to one `[cond, value]` pair. A helper that
     * groups two such guards under a shared condition — `hasClass()` before asking what kind of class it is —
     * is the same question written one level in, and folds to `[outer && inner, value]` per inner guard.
     *
     * The bindings between them are the reason the shape exists: `$classReflection = getClass($name)` is only
     * meaningful once `hasClass($name)` holds. `&&` short-circuits, so anding the outer condition into each
     * pair keeps that order — and the names are scoped to the block, because a later statement reading one
     * would be reading a value the outer condition does not guarantee.
     *
     * Null rather than a refusal when the body is some other shape, so the caller's message still names it.
     *
     * @return list<array{string, string}>|null
     */
    private function nestedGuards(If_ $outer): ?array
    {
        $saved = [$this->context->locals, $this->context->literals, $this->context->caches];
        $guards = [];

        try {
            $condition = $this->translateCondition($outer->cond);

            foreach ($outer->stmts as $statement) {
                if ($statement instanceof Expression && $statement->expr instanceof Assign) {
                    $this->bindLocal($statement->expr, $statement->getStartLine());

                    continue;
                }

                if ($this->takesACacheStatement($statement)) {
                    continue;
                }

                if (! $statement instanceof If_
                    || $statement->elseifs !== []
                    || $statement->else instanceof Else_
                    || count($statement->stmts) !== 1
                    || ! $statement->stmts[0] instanceof Return_
                ) {
                    return null;
                }

                $returned = $statement->stmts[0]->expr;
                if (! $returned instanceof ConstFetch) {
                    return null;
                }

                // A nested guard whose own condition cannot fail adds nothing but `&& true` to the
                // conjunction, which is correct and which nobody should have to read in a generated plugin --
                // the same reason the guard-chain fold drops a constantly-false condition. It arises from a
                // predicate the model cannot satisfy ({@see Vocabulary::MODEL_UNSATISFIABLE_PREDICATES}),
                // negated by the guard that reads it.
                $nested = $this->translateCondition($statement->cond);
                $guards[] = [
                    $this->stripOuterParentheses($nested) === 'true'
                        ? $condition
                        : '(' . $condition . ' && ' . $nested . ')',
                    strtolower($returned->name->toString()) === 'true' ? 'true' : 'false',
                ];
            }
        } finally {
            [$this->context->locals, $this->context->literals, $this->context->caches] = $saved;
        }

        return $guards === [] ? null : $guards;
    }

    /**
     * `if (COND) { $x = <expr>; return <a boolean expression>; }` as one guard.
     *
     * Two things separate this from the single-statement guard above, and a rule narrowing a php-parser node
     * writes both together. The binding is there for PHPStan's own narrowing — `$classConstFetch =
     * $firstArg->value;` after `$firstArg->value instanceof ClassConstFetch` — so it names a value already in
     * scope and contributes nothing to emit; it is bound and dropped, scoped to this guard the way
     * {@see nestedGuards()} scopes its own. And the answer is computed rather than a literal, which the
     * guard list already carries: its second element is rendered into the `then` of a conditional, so any
     * expression fits there.
     *
     * The answer has to be a *boolean* one, which is what the literal requirement was standing in for.
     * `translateCondition()` will render whatever it is handed, so the shape is checked here instead: only
     * expressions PHP guarantees are boolean are taken, and anything else falls through to the refusal that
     * names the body.
     *
     * @return array{string, string}|null
     */
    private function boundGuard(If_ $statement): ?array
    {
        if ($statement->elseifs !== [] || $statement->else instanceof Else_ || count($statement->stmts) < 2) {
            return null;
        }

        $body = $statement->stmts;
        $last = array_pop($body);
        if (! $last instanceof Return_ || ! $last->expr instanceof Expr || ! $this->isBooleanByConstruction($last->expr)) {
            return null;
        }

        foreach ($body as $leading) {
            if (! $leading instanceof Expression || ! $leading->expr instanceof Assign) {
                return null;
            }
        }

        $saved = [$this->context->locals, $this->context->literals, $this->context->caches];

        try {
            foreach ($body as $leading) {
                /** @var Expression $leading */
                /** @var Assign $assignment */
                $assignment = $leading->expr;
                $this->bindLocal($assignment, $leading->getStartLine());
            }

            return [$this->translateCondition($statement->cond), $this->translateCondition($last->expr)];
        } finally {
            [$this->context->locals, $this->context->literals, $this->context->caches] = $saved;
        }
    }

    /**
     * Whether PHP guarantees an expression evaluates to a boolean, from its shape alone.
     *
     * Not "whether it reads as a condition" — a property fetch does, and its value is whatever it holds.
     * These are the operators whose result type is `bool` however their operands are typed, which is what
     * lets a guard's answer be rendered into a conditional beside `true` and `false`.
     */
    private function isBooleanByConstruction(Expr $expr): bool
    {
        return $expr instanceof Instanceof_
            || $expr instanceof BooleanNot
            || $expr instanceof Isset_
            || $expr instanceof Empty_
            || $expr instanceof BooleanAnd
            || $expr instanceof BooleanOr
            || $expr instanceof Identical
            || $expr instanceof NotIdentical
            || $expr instanceof Equal
            || $expr instanceof NotEqual
            || $expr instanceof Greater
            || $expr instanceof GreaterOrEqual
            || $expr instanceof Smaller
            || $expr instanceof SmallerOrEqual;
    }

    /** The accepted helper shapes, as one Rust expression. */
    private function translateMethodAsPredicate(ClassMethod $method, int $line): string
    {
        // A helper folds to one expression, so anything it appends to the statement list lands *before* the
        // whole condition, at the caller's position. For a statement that exits, that inverts the helper: a
        // binding which cannot be made makes the helper answer false — the finding stands — while the hoisted
        // form returns from the hook and the rule reports nothing. Measured on `NoRoutingPrefixRule`, where
        // `$parentCaller->getArgs()[0]->value` hoisted an argument binding whose bail fired on every call
        // whose receiver is not a call at all, which is the ordinary case the rule exists for.
        $before = count($this->context->lines);
        ++$this->context->predicateDepth;

        try {
            $predicate = $this->predicateFrom($method, $line);
        } finally {
            --$this->context->predicateDepth;
        }

        // After the body, not in a `finally`: a refusal raised in there replaces whatever the body was
        // refusing on, and the hoist is the less specific of the two reasons.
        $this->refuseAHoistedExit($before, $method, $line);

        return $predicate;
    }

    /**
     * Refuses when translating a predicate helper left an exiting statement at the caller's position.
     *
     * The check rather than the fix, deliberately: expressing the exit inside the expression means deciding
     * what the helper answers when the binding fails, and that answer is the helper's own — `return false`
     * here, but a helper that bails to `true` reads the other way. A refusal that names the statement is the
     * honest outcome until a rule needs the other shape.
     */
    private function refuseAHoistedExit(int $before, ClassMethod $method, int $line): void
    {
        foreach (array_slice($this->context->lines, $before) as $statement) {
            if ($statement instanceof Stm && in_array($statement->kind, self::EXITING_STATEMENTS, true)) {
                throw new Refusal(sprintf(
                    '%s() needs a %s statement, which an inlined predicate has no position for',
                    $method->name->toString(),
                    $statement->kind,
                ), $line);
            }
        }
    }

    /**
     * The body of {@see translateMethodAsPredicate()}, which wraps it to check what it emitted.
     *
     * @return string a PHP or Rust expression
     */
    private function predicateFrom(ClassMethod $method, int $line): string
    {
        $memoised = $this->memoisedExpression($method);
        if ($memoised instanceof Expr) {
            return '(' . $this->translateCondition($memoised) . ')';
        }

        return $this->predicateFromStatements($method->stmts ?? [], $method->name->toString() . '()', $line);
    }

    /**
     * A guard chain folded into one boolean expression.
     *
     * Split from {@see predicateFrom()} when a *closure* needed the same walk: a search filter is a body of
     * `if (..) { return false; }` guards ending in a boolean, which is the shape this already folded for an
     * inlined helper. The label is what a refusal names, and a closure has no name of its own — its caller
     * supplies one.
     *
     * @param array<Stmt> $statements
     */
    private function predicateFromStatements(array $statements, string $label, int $line): string
    {
        /** @var list<array{string, string}> condition and the value returned when it holds */
        $guards = [];
        $final = null;

        foreach ($statements as $statement) {
            if ($final !== null) {
                throw new Refusal('statements after the return of an inlined helper', $statement->getStartLine());
            }

            if ($statement instanceof Expression && $statement->expr instanceof Assign) {
                $this->bindLocal($statement->expr, $statement->getStartLine());

                continue;
            }

            // A cache declared and filled part-way through a predicate helper. Neither statement contributes to
            // the expression this folds to: the reads carry what the cache stood for.
            if ($this->takesACacheStatement($statement)) {
                continue;
            }

            if ($statement instanceof If_
                && $statement->elseifs === []
                && ! $statement->else instanceof Else_
                && count($statement->stmts) === 1
                && $statement->stmts[0] instanceof Return_
            ) {
                $returned = $statement->stmts[0]->expr;
                if (! $returned instanceof ConstFetch) {
                    throw new Refusal('early return from a helper that is not a boolean literal', $statement->getStartLine());
                }

                $guards[] = [
                    $this->translateCondition($statement->cond),
                    strtolower($returned->name->toString()) === 'true' ? 'true' : 'false',
                ];

                continue;
            }

            // The same guard written with the narrowing re-binding php-parser rules put in front of the
            // answer. {@see boundGuard()} says why the binding is not a statement worth keeping.
            if ($statement instanceof If_) {
                $bound = $this->boundGuard($statement);
                if ($bound !== null) {
                    $guards[] = $bound;

                    continue;
                }
            }

            if ($statement instanceof Return_ && $statement->expr instanceof Expr) {
                // A predicate helper that ends `return false;` is the common closing line, and a bare
                // boolean is not a condition to translate — it is the answer.
                $literal = $this->isBooleanLiteral($statement->expr);
                $final = $literal ?? $this->translateCondition($statement->expr);

                continue;
            }

            if ($statement instanceof Foreach_) {
                // The polarity is the loop's own: a search returns `true` on a hit, and a "nothing disqualifies
                // it" check returns `false` on one and `true` after the loop. Both are "any of them matches";
                // what differs is the answer, so reading it here is what keeps the second from inverting.
                $guards[] = [$this->foreachAsAny($statement), $this->loopMatchValue($statement)];

                continue;
            }

            if ($statement instanceof If_ && $statement->elseifs === [] && ! $statement->else instanceof Else_) {
                $nested = $this->nestedGuards($statement);
                if ($nested !== null) {
                    foreach ($nested as $guard) {
                        $guards[] = $guard;
                    }

                    continue;
                }
            }

            // Named, because a line number alone does not say *which* helper: two rules refused at "line 50"
            // and the file was a different one each time, which cost a reader a wrong conclusion about what
            // the refusal was asking for.
            throw new Refusal(sprintf(
                'statement in %s outside the vocabulary: %s',
                $label,
                $statement instanceof If_ ? $this->ifShape($statement) : $this->describe($statement),
            ), $statement->getStartLine());
        }

        if ($final === null) {
            throw new Refusal('inlined helper does not return a value', $line);
        }

        $expression = $final;
        foreach (array_reverse($guards) as [$condition, $value]) {
            // A guard that cannot hold contributes nothing but noise. `hasRouteAnnotationOrAttribute()` opens
            // with `$node instanceof ClassMethod && ! $node->isPublic()`, which is constantly false for its
            // class-like caller — emitted unfolded that reads `false ? false : …`, which is correct and which
            // nobody should have to read in a generated plugin.
            if ($this->stripOuterParentheses($condition) === 'false') {
                continue;
            }

            $expression = $this->context->backend->conditional($condition, $value, $expression);
        }

        return '(' . $expression . ')';
    }

    /** `(bool) $tags` — a list used as a condition, which means "there is at least one". */
    private function boolCast(Bool_ $expr): string
    {
        $subject = $this->resolve($expr->expr, $expr->getStartLine());
        if ($subject['kind'] !== 'docblock-tags') {
            throw new Refusal("a bool cast of a {$subject['kind']}", $expr->getStartLine());
        }

        return $this->operand($subject) . ' !== []';
    }

    /**
     * A declaration as the part the docblock helpers navigate, whatever it arrived as.
     *
     * @param Descriptor $subject
     *
     * @return Descriptor
     */
    private function asDeclarationPart(array $subject): array
    {
        if ($subject['kind'] !== 'hook-node') {
            return $subject;
        }

        return ['rust' => self::PHP_ONLY, 'kind' => 'method-decl', 'php' => 'Support::asPart($context, $node)'];
    }

    /**
     * A collaborator call a runtime helper answers, or null when this is not one.
     *
     * {@see Vocabulary::COLLABORATOR_CALLS} says which, and the helper takes the file's CST plus whatever the
     * call was handed — the analyzer it stands in for reads only syntax, so that is everything it needs.
     *
     * @return Descriptor|null
     */
    private function resolveCollaboratorCall(MethodCall $expr, int $line): ?array
    {
        if (Transpiler::$target !== 'php') {
            return null;
        }

        $method = $this->memberName($expr->name, $line);

        // On a collaborator property, or on the rule itself. `$this->resolveFunctionName(…)` is the same
        // question one owner along, and keying both on the declaring class means one table rather than two.
        $declaring = $this->collaboratorClass($expr->var, $line)
            ?? ($this->isThis($expr->var) ? $this->declaringOf($method) : null);
        if ($declaring === null) {
            return null;
        }

        $entry = Vocabulary::COLLABORATOR_CALLS[$this->fullyQualified($declaring) . '::' . $method] ?? null;
        if ($entry === null) {
            return null;
        }

        $arguments = $this->collaboratorArguments($entry, $expr->getArgs(), $method, $line);

        // A helper that reports for itself needs the identifier the original reports under, and that is read
        // out of the collaborator rather than named here: the message and the identifier are the two things a
        // reader checks a port against, and a table holding either would drift from the package silently.
        if ($entry['kind'] === 'reports') {
            // A collaborator reporting under one identifier has it passed in; one reporting under several
            // chooses per finding, so the runtime class declares the set and this asserts its own reading
            // against that. The assertion is the reason the identifier is not tabulated: an upstream rename
            // fails here rather than emitting a plugin reporting under a name the package has dropped.
            if (($entry['identifiers'] ?? null) === 'declared') {
                foreach ($this->declaredIdentifiersMatching($entry['helper'], $declaring['class'], $line) as $identifier) {
                    $this->context->identifiers[] = $identifier;
                }
            } else {
                $identifier = $this->reportedIdentifierIn($declaring['class'], $line);
                $arguments[] = $this->context->backend->bytes($identifier);
                $this->context->identifiers[] = $identifier;
            }
        }

        $call = $entry['helper'] . '(' . implode(', ', $arguments) . ')';
        $this->context->runtimeHelpers[explode('::', $entry['helper'])[0]] = true;

        return ['rust' => self::PHP_ONLY, 'kind' => $entry['kind'], 'php' => $call];
    }

    /**
     * The whole argument list a runtime helper is called with, in the order the helper declares it.
     *
     * Shared by the two call shapes, because a helper stands in for one method however that method is
     * reached: `$this->helper->m(…)` goes through {@see resolveCollaboratorCall()} and `Analyzer::m(…)`
     * through {@see staticHelperStandIn()}. The static path used to hardcode `($context, $node)`, which was
     * true of the only entry it had and would have silently dropped the arguments of the next one.
     *
     * @param array{helper: string, kind: string, takes: string, arguments: list<int>, types?: list<int>,
     *     flags?: list<string>, receiverType?: bool, expressionTypes?: bool, identifiers?: string} $entry
     * @param array<Arg> $args
     *
     * @return list<string>
     */
    private function collaboratorArguments(array $entry, array $args, string $method, int $line): array
    {
        $arguments = match ($entry['takes']) {
            'context' => ['$context'],
            // A ported helper that navigates from the node the hook fired for rather than over the whole
            // file: the scope questions PHPStan answers off `$scope` are answered here by walking up from
            // the node, so the helper needs both.
            'context-node' => ['$context', '$node'],
            'none' => [],
            default => ['$context->source'],
        };

        foreach ($entry['arguments'] as $position) {
            $arguments[] = $this->operand($this->resolve($this->collaboratorArgument($args, $position, $method, $line), $line));
        }

        // An argument the helper reads as a *type* rather than as the expression itself. Asked for by node
        // through `ExpressionTypes`, the same route `$scope->getType(<expr>)` takes, so the two cannot drift.
        foreach ($entry['types'] ?? [] as $position) {
            $of = $this->resolve($this->collaboratorArgument($args, $position, $method, $line), $line);

            // Unless the rule already asked. `$t = $scope->getType($x); Analyzer::m($t)` hands this position
            // a descriptor that *is* a type, and wrapping it again would ask for the inferred type of an
            // inferred type. The requirement is registered where that descriptor was made, so it is not
            // registered a second time here either.
            if ($of['kind'] === 'type') {
                $arguments[] = $this->operand($of);

                continue;
            }

            $this->context->usesExpressionTypes = true;
            $arguments[] = 'Support::expressionType($context, ' . $this->operand($of) . ')';
            $this->context->runtimeHelpers['Support'] = true;
        }

        // A capability the ported helper needs of the analysis. Opt-in, like every other requirement: unset,
        // the helper reads a null receiver type and answers the same thing for every call.
        if ($entry['receiverType'] ?? false) {
            $this->context->usesReceiverType = true;
        }

        // The same thing one capability along. A ported helper that reads an inferred type asks for it inside
        // the runtime, where no `Support::expressionType(..)` is emitted for the translator to notice, so the
        // requirement has to be declared by the entry instead. Without it the helper reads a null type and the
        // rule goes quiet on every subject -- the silent-plugin shape, not a wrong finding.
        if ($entry['expressionTypes'] ?? false) {
            $this->context->usesExpressionTypes = true;
        }

        // A container parameter the ported helper's answer depends on. Declared as a configured value so the
        // emitted plugin takes it in its constructor at PHPStan's own default, which is what lets a consumer
        // pass the value its own project runs rather than inherit whichever corpus was measured last.
        foreach ($entry['flags'] ?? [] as $flag) {
            $this->context->configured[$flag] = ['parameter' => $flag, 'kind' => 'config-bool', 'default' => false];
            $this->context->usesConfiguration = true;
            $arguments[] = '$this->' . $flag;
        }

        return $arguments;
    }

    /**
     * One argument of a collaborator call, refused by position rather than resolved to something else.
     *
     * @param array<Arg> $args
     */
    private function collaboratorArgument(array $args, int $position, string $method, int $line): Expr
    {
        $argument = $args[$position] ?? null;
        if (! $argument instanceof Arg) {
            throw new Refusal("{$method}() has no argument {$position} for its runtime helper", $line);
        }

        return $argument->value;
    }

    /** Whether an expression is the bare `$this`. */
    private function isThis(Expr $expr): bool
    {
        return $expr instanceof Variable && $expr->name === 'this';
    }

    /** The descriptor kind a configured default belongs to, in one place so the two callers cannot drift. */
    public function configKind(mixed $default): string
    {
        return match (true) {
            is_array($default) => 'config-list',
            is_bool($default) => 'config-bool',
            is_int($default), is_float($default) => 'config-number',
            default => 'config-bytes',
        };
    }

    /**
     * The first of a getter's parameter paths the package actually declares, as a configured value.
     *
     * A getter may name more than one, in fallback order — `$this->parameters['param'] ??
     * $this->parameters['param_type']` is an alias, and the package declares one of the two. Taking the first
     * declared is what {@see ConfigurationObject} documents; naming none is a refusal, because a plugin
     * carrying a value nobody declared would be a guess.
     *
     * @param list<string> $paths
     *
     * @return Descriptor
     */
    private function configuredFromPath(array $paths, string $getter, int $line): array
    {
        $configuration = PackageConfiguration::forRuleFile($this->file);
        foreach ($paths as $path) {
            if (! $configuration instanceof PackageConfiguration || ! $configuration->hasParameter($path)) {
                continue;
            }

            $segments = explode('.', $path);
            $property = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', end($segments)))));
            $default = $configuration->defaultFor($path);
            $this->context->configured[$property] ??= [
                'parameter' => $path,
                'default' => $default,
                'kind' => $this->configKind($default),
            ];

            $this->context->usesConfiguration = true;

            return [
                'rust' => 'self.' . Emitter::snake($property),
                'kind' => $this->context->configured[$property]['kind'],
                'php' => '$this->' . $property,
            ];
        }

        throw new Refusal(
            "{$getter}() reads " . implode(' or ', $paths) . ", which this package's neon does not declare",
            $line,
        );
    }

    /**
     * A getter on a configuration value object, resolved to the neon parameter it reads.
     *
     * The plugin then carries that parameter as a constructor default, exactly as a directly configured value
     * would be — so the value object never exists at analysis time and its getters never need translating.
     *
     * @return Descriptor|null
     */
    private function resolveValueObjectGetter(MethodCall $expr, string $method, int $line): ?array
    {
        if (! $expr->var instanceof PropertyFetch
            || ! $expr->var->var instanceof Variable
            || $expr->var->var->name !== 'this'
        ) {
            return null;
        }

        $valueObject = $this->context->valueObjects[$this->memberName($expr->var->name, $line)] ?? null;
        if (! $valueObject instanceof ConfigurationObject) {
            return null;
        }

        $paths = $valueObject->pathsFor($method);
        if ($paths === []) {
            return $this->resolveDerivedGetter($valueObject, $method, $line);
        }

        return $this->configuredFromPath($paths, $method, $line);
    }

    /**
     * A configuration getter that reads no parameter of its own, but asks a question about one that does.
     *
     * `isDependencyTreeEnabled()` is `getDependencyTreeTypes() !== []`. The old refusal said the plugin has
     * nothing to carry for it, which read like a vocabulary gap. It is not one: the parameter behind it is
     * carried already, so the question is answerable at analysis time from the value the plugin holds.
     *
     * Answering it *at transpile time* instead — reading the package default and folding the getter to `true`
     * or `false` — would be wrong, not merely lazy: the plugin takes that parameter as a constructor argument
     * and a consumer's worker overrides it, so a constant baked in here answers for a configuration the plugin
     * may never run under. So the comparison is emitted, and stays a comparison.
     *
     * @return Descriptor
     */
    private function resolveDerivedGetter(ConfigurationObject $valueObject, string $method, int $line): array
    {
        $emptiness = $valueObject->emptinessFor($method);
        if ($emptiness === null) {
            throw new Refusal(
                "{$method}() on this package's configuration reads no parameter, so there is nothing for the "
                . 'plugin to carry',
                $line,
            );
        }

        $paths = $valueObject->pathsFor($emptiness['getter']);
        if ($paths === []) {
            throw new Refusal(
                "{$method}() asks whether {$emptiness['getter']}() is empty, and that getter reads no "
                . 'parameter either, so nothing decides the answer',
                $line,
            );
        }

        $subject = $this->configuredFromPath($paths, $emptiness['getter'], $line);
        if ($subject['kind'] !== 'config-list') {
            throw new Refusal(
                "{$method}() compares {$emptiness['getter']}() against an empty array, and that getter reads a "
                . 'configured value this package does not declare as a list, so the comparison would not mean '
                . 'what it says',
                $line,
            );
        }

        $negation = $emptiness['expects'] === 'empty' ? '' : '!';
        $descriptor = ['rust' => $negation . $subject['rust'] . '.is_empty()', 'kind' => 'bool'];
        if (isset($subject['php'])) {
            $descriptor['php'] = $subject['php'] . ($emptiness['expects'] === 'empty' ? ' === []' : ' !== []');
        }

        return $descriptor;
    }

    /**
     * The class behind `$this-><property>`, when that property holds a collaborator this package can read.
     *
     * @return Declaration|null
     */
    private function collaboratorClass(Expr $receiver, int $line): ?array
    {
        // A collaborator the helper built for itself, held in a local. The class is the same, and so is
        // everything that follows from it — only the receiver's shape differs.
        if ($receiver instanceof Variable && is_string($receiver->name)) {
            $built = $this->context->localCollaborators[$receiver->name] ?? null;

            return $built === null ? null : $this->findClassByName($built);
        }

        if (! $receiver instanceof PropertyFetch
            || ! $receiver->var instanceof Variable
            || $receiver->var->name !== 'this'
        ) {
            return null;
        }

        $property = $this->memberName($receiver->name, $line);
        $type = $this->context->collaborators[$property] ?? null;

        return $type === null ? null : $this->findClassByName($type);
    }

    /**
     * `$classReflection->getTraits(true)` — every trait the declaration picks up.
     *
     * The `true` asks PHPStan to include traits reached through a parent class or through another trait. Mago's
     * `usedTraits` already answers that: probed on a class using a trait that uses another, and on a subclass
     * using neither itself, and both listed both. So there is no walk to write, and the flag is what the field
     * already means rather than something to reproduce.
     *
     * Metadata lowercases the names, so every comparison against one folds case.
     *
     * @return Descriptor|null
     */
    private function resolveUsedTraitNames(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof MethodCall
            || $this->memberName($expr->name, $expr->getStartLine()) !== 'getTraits'
        ) {
            return null;
        }

        $base = $this->resolve($expr->var, $line);
        if ($base['kind'] !== 'class-reflection') {
            throw new Refusal('getTraits() on something other than a class reflection', $line);
        }

        // Without the flag the question is "traits written on this declaration", which `usedTraits` does not
        // answer: it is already transitive, so answering with it would be wider than the rule.
        $arguments = $expr->getArgs();
        if (count($arguments) !== 1 || $this->isBooleanLiteral($arguments[0]->value) !== 'true') {
            throw new Refusal('getTraits() without the flag that asks for inherited traits too', $line);
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('the traits a declaration uses, which only the PHP target carries', $line);
        }

        return ['rust' => self::PHP_ONLY, 'kind' => 'class-names', 'php' => 'Support::usedTraitNames($context, $node)'];
    }

    /**
     * `$classReflection->getParentClassesNames()` — the ancestry a rule walks.
     *
     * @return Descriptor|null
     */
    private function resolveParentClassNames(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof MethodCall
            || $this->memberName($expr->name, $expr->getStartLine()) !== 'getParentClassesNames'
            || $expr->args !== []
        ) {
            return null;
        }

        $base = $this->resolve($expr->var, $line);
        if ($base['kind'] !== 'class-reflection') {
            throw new Refusal('getParentClassesNames() on something other than a class reflection', $line);
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('the parent class names, which only the PHP target carries', $line);
        }

        return ['rust' => self::PHP_ONLY, 'kind' => 'class-names', 'php' => 'Support::parentClassNames($context, $node)'];
    }

    /**
     * `$classLike->getMethod($name)` — php-parser's own lookup in a class body.
     *
     * Not the same call as `getMethod()` on a reflection: this one hands back the declaration as written, and
     * null when the class declares no such method. Null here when the expression is something else, so the
     * caller keeps looking.
     *
     * @return Descriptor|null
     */
    private function resolveMethodLookup(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof MethodCall
            || $this->memberName($expr->name, $expr->getStartLine()) !== 'getMethod'
            || count($expr->getArgs()) !== 1
        ) {
            return null;
        }

        $base = $this->resolve($expr->var, $line);
        if ($base['kind'] !== 'hook-node' || ! in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a method looked up by name, which only the PHP target carries', $line);
        }

        // A written name as readily as a computed one. The first rule to reach here looked a method up by a
        // name it read out of a docblock, so only the computed shape was resolved — and
        // `$node->getMethod('__construct')` then refused on its own string literal.
        $named = $expr->getArgs()[0]->value instanceof String_
            ? $this->context->backend->bytes($expr->getArgs()[0]->value->value)
            : $this->operand($this->resolvedName($expr->getArgs()[0]->value, $line));

        return [
            'rust' => self::PHP_ONLY,
            // Not plain `method-decl`: a lookup by name answers null when the class declares no such method,
            // and `instanceof ClassMethod` on the result is the rule asking exactly that.
            'kind' => 'maybe-method-decl',
            'php' => 'Support::methodNamed($context, ' . $this->operand($base) . ', ' . $named . ')',
        ];
    }

    /**
     * A computed method name for {@see resolveMethodLookup()}, refused when it is not one.
     *
     * @return Descriptor
     */
    private function resolvedName(Expr $expr, int $line): array
    {
        $named = $this->resolve($expr, $line);
        if (! in_array($named['kind'], ['bytes', 'message'], true)) {
            throw new Refusal("getMethod() of a {$named['kind']}", $line);
        }

        return $named;
    }

    /**
     * Whether a branch returns a written string rather than a computed value.
     *
     * The recogniser has to be narrow: a helper returning `$firstItemType` also looks like a two-branch choice,
     * and rendering a *type* as a string is not a translation, it is a wrong answer.
     *
     * @phpstan-assert-if-true Expr $expr
     */
    private function isChoiceValue(?Node $expr): bool
    {
        return $expr instanceof String_
            || $expr instanceof InterpolatedString
            || $expr instanceof ClassConstFetch
            || ($expr instanceof FuncCall && $expr->name instanceof Name && $expr->name->toString() === 'sprintf');
    }

    private function choiceValue(Expr $expr): string
    {
        if ($expr instanceof String_) {
            return $this->context->backend->bytes($expr->value);
        }

        if ($expr instanceof InterpolatedString) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('an interpolated value, which only the PHP target carries', $expr->getStartLine());
            }

            $parts = [];
            foreach ($expr->parts as $part) {
                $parts[] = $part instanceof InterpolatedStringPart
                    ? $this->context->backend->bytes($part->value)
                    : $this->stringValue($part, $expr->getStartLine());
            }

            return '(' . implode(' . ', $parts) . ')';
        }

        return $this->translateMessageExpression($expr);
    }

    /**
     * `Helper::method(..)` in value position, inlined from the helper's own source.
     *
     * Null when the class is not one this package can find or the method is not on it, so the caller keeps
     * looking — a static call is also how `TypeCombinator` and friends are spelled, and those have their own
     * translations rather than a body to inline.
     *
     * @return Descriptor|null
     */
    /**
     * `findTypeToCheck($scope, <expr>, '', <criteria>)` as the narrowed receiver type, or null when it is not
     * that shape.
     *
     * The criteria closure decides which member of a union PHPStan checks, and
     * {@see Runtime\RuleLevel::narrowedReceiverType()} states why not applying it is behaviour-preserving for
     * these two callers. What is *not* safe is serving a different criteria from the same stand-in, so the
     * closure is matched structurally: a static closure or arrow function of one parameter whose body is
     * `$t->canCallMethods()->yes() && $t->hasMethod(<name>)->yes()`. Anything else refuses, naming the
     * criteria rather than the chain, because a criteria this does not implement is a different question.
     *
     * @return Descriptor|null
     */
    private function narrowedReceiverType(MethodCall $call, int $line): ?array
    {
        $args = $call->getArgs();

        // Anchored on an injected collaborator rather than on the resolved class: `RuleLevelHelper` ships
        // inside `phpstan.phar`, so {@see collaboratorClass()} finds no source for it and answered null for
        // the only two rules this exists to serve. The criteria check below is the discriminator that matters
        //  a `findTypeToCheck()` with four arguments and *that* closure is this question and nothing else.
        if (count($args) !== 4 || ! $call->var instanceof PropertyFetch || ! $this->isThis($call->var->var)) {
            return null;
        }

        if (! $this->isTheCallableCriteria($args[3]->value)) {
            throw new Refusal(
                'findTypeToCheck() with a criteria this port does not implement; only the '
                . '`canCallMethods() && hasMethod()` pair the two dynamic-call rules pass is ported',
                $line,
            );
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a narrowed receiver type, which only the PHP target carries', $line);
        }

        $subject = $this->resolve($args[1]->value, $line);
        $this->context->usesExpressionTypes = true;

        foreach (['checkNullables', 'checkUnionTypes', 'checkThisOnly'] as $flag) {
            $this->context->configured[$flag] = ['parameter' => $flag, 'kind' => 'config-bool', 'default' => false];
            $this->context->usesConfiguration = true;
        }

        $this->context->runtimeHelpers['RuleLevel'] = true;

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'type',
            'php' => 'RuleLevel::narrowedReceiverType(Support::expressionType($context, '
                . $this->operand($subject) . '), $this->checkNullables, $this->checkUnionTypes, $this->checkThisOnly)',
        ];
    }

    /** Whether a criteria argument is exactly `fn ($t) => $t->canCallMethods()->yes() && $t->hasMethod(..)->yes()`. */
    private function isTheCallableCriteria(Expr $criteria): bool
    {
        $body = match (true) {
            $criteria instanceof ArrowFunction => $criteria->expr,
            $criteria instanceof Closure => (count($criteria->stmts) === 1 && $criteria->stmts[0] instanceof Return_)
                ? $criteria->stmts[0]->expr
                : null,
            default => null,
        };

        if (! $body instanceof BooleanAnd) {
            return false;
        }

        return $this->isTrinaryYesOf($body->left, 'canCallMethods')
            && $this->isTrinaryYesOf($body->right, 'hasMethod');
    }

    /** Whether an operand is `<subject>-><method>(..)->yes()`. */
    private function isTrinaryYesOf(Expr $operand, string $method): bool
    {
        return $operand instanceof MethodCall
            && $operand->name instanceof Identifier
            && $operand->name->toString() === 'yes'
            && $operand->var instanceof MethodCall
            && $operand->var->name instanceof Identifier
            && $operand->var->name->toString() === $method;
    }

    /**
     * `Helper::method(..)` in value position, inlined from the helper's own source.
     *
     * Null when the class is not one this package can find or the method is not on it, so the caller keeps
     * looking — a static call is also how `TypeCombinator` and friends are spelled, and those have their own
     * translations rather than a body to inline.
     *
     * @return Descriptor|null
     */
    private function inlineStaticProducer(StaticCall $expr, int $line): ?array
    {
        $method = $this->memberName($expr->name, $expr->getStartLine());

        // `NamingHelper::getName($node)` — the name a node writes, or null. Answered rather than inlined:
        // the helper's body is three `return`s of three different expressions, which the choice recogniser
        // does not take (it folds *literals*) and the producer path refuses on the first of them. The
        // question itself is one navigation, and `NamingHelper::isName()` next to it is already answered the
        // same way.
        if ($expr->class instanceof Name && $expr->class->getLast() === 'NamingHelper' && $method === 'getName'
            && count($expr->getArgs()) === 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a written name as text, which only the PHP target carries', $line);
            }

            $of = $this->resolve($expr->getArgs()[0]->value, $line);

            // A *name* position answers the resolved name, and this is the one place the distinction bites.
            // PHPStan resolves names before a rule sees the tree, so `getName()` on the class side of
            // `Widget::class` hands back `Examples\Wiring\Widget` — measured: the original reports
            // `set(Widget::class, \Examples\Wiring\Widget::class)` as a duplicate and a port comparing the
            // written spellings stayed silent on it. Everywhere else the written name is what php-parser
            // gives, which is what a variable's own name is.
            $helper = $of['kind'] === 'name-expr' ? 'nameAfterResolution' : 'writtenName';

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::' . $helper . '($context, ' . $this->operand($of) . ')',
            ];
        }

        $found = $expr->class instanceof Name ? $this->findClassByName($expr->class->getLast()) : null;
        if ($found === null) {
            return null;
        }

        // A runtime helper stands in for it, asked before inlining. This is the third path that needed the
        // same correction  the condition path asks the table at `staticHelperStandIn()` and the `$this->` path
        // at `methodPredicate()`, and a static helper reached as an *assignment value* arrived here and was
        // inlined regardless. `RepeatedServiceAdderCallNameFinder::find()` is the case: the rule writes
        // `$name = Finder::find($stmt->expr);`, so inlining refused inside the finder's own body on the walk
        // the port exists to replace.
        $stood = $this->staticHelperStandIn($found, $method, $expr->getArgs(), $line);
        if ($stood !== null) {
            return ['rust' => self::PHP_ONLY, 'kind' => Vocabulary::COLLABORATOR_CALLS[$this->fullyQualified($found) . '::' . $method]['kind'], 'php' => $stood];
        }

        try {
            $helper = $this->findMethod($found['class'], $method);
        } catch (Refusal) {
            return null;
        }

        return $this->inlineValueProducer($helper, $found, $method, $expr->getArgs(), $line);
    }

    /**
     * A helper that returns one of several string literals, folded into one expression.
     *
     * `resolveReflectionMethodVisibilityAsStrings()` is the shape: three `if (c) return '<word>';` and a
     * closing `return '<word>';`, which is a choice rather than a computation. Returns null when the body is
     * anything else, so the ordinary producer path still gets its chance — this is a recogniser, not a
     * fallback.
     *
     * @param array<Arg> $args
     *
     * @return array{rust: string, kind: string, php?: string}|null
     */
    private function translateMethodAsChoice(ClassMethod $helper, array $args, string $name, int $line): ?array
    {
        $statements = $helper->stmts ?? [];
        if ($statements === []) {
            return null;
        }

        /** @var list<array{Expr, Expr}> $guards */
        $guards = [];
        $final = null;
        $bindings = [];
        foreach ($statements as $statement) {
            // A local the branches read: `$firstArg = $node->getArgs()[0]->value;` before choosing on it.
            // Collected rather than bound here, because binding is a side effect and the shape is not settled
            // until every statement has been seen.
            if ($statement instanceof Expression && $statement->expr instanceof Assign) {
                $bindings[] = $statement->expr;

                continue;
            }

            if ($statement instanceof If_
                && $statement->elseifs === []
                && ! $statement->else instanceof Else_
                && count($statement->stmts) === 1
                && $statement->stmts[0] instanceof Return_
                && $this->isChoiceValue($statement->stmts[0]->expr)
            ) {
                $guards[] = [$statement->cond, $statement->stmts[0]->expr];

                continue;
            }

            if ($statement instanceof Return_ && $this->isChoiceValue($statement->expr)) {
                $final = $statement->expr;

                continue;
            }

            return null;
        }

        if (! $final instanceof Expr || $guards === []) {
            return null;
        }

        // Translated only once the shape is settled, because translating a condition can inline another helper
        // and there is no undoing that if the body turns out not to be a choice after all.
        $savedLocals = $this->context->locals;
        $savedLiterals = $this->context->literals;
        $savedCaches = $this->context->caches;
        $this->context->locals = $this->bindParameters($helper, $args, $name, $line) + $this->context->locals;

        try {
            foreach ($bindings as $binding) {
                $this->bindLocal($binding, $line);
            }

            // Each branch is rendered the way a message is: a written word, a class constant, or a string built
            // from something read off the node. `requestHelperCallLabel()` returns `request('key')` or
            // `request(...)`, and the first of those is an interpolation.
            $expression = $this->choiceValue($final);
            foreach (array_reverse($guards) as [$condition, $value]) {
                $expression = $this->context->backend->conditional(
                    $this->translateCondition($condition),
                    $this->choiceValue($value),
                    $expression,
                );
            }
        } finally {
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
        }

        return ['rust' => '(' . $expression . ')', 'kind' => 'bytes', 'php' => '(' . $expression . ')'];
    }

    /**
     * The parsed class behind a name, with its own import list.
     *
     * The import list matters: a helper resolves `ClassReflection` or `SymfonyClass::COMMAND` through
     * the `use` statements of *its* file, not the calling rule's. Sharing the caller's map silently
     * resolved names to the wrong thing, or failed to resolve them at all.
     *
     * @return Declaration|null
     */
    private function findClassByName(string $shortName): ?array
    {
        return $this->context->index->find($shortName, $this->file);
    }

    /**
     * Whether this statement is a cache's own bookkeeping, recording it if so.
     *
     * The declaration and the keyed fill both are: neither says anything the emitted plugin has to do, and what
     * the cache stood for is settled by the fill and read back at each use.
     */
    private function takesACacheStatement(Stmt $statement): bool
    {
        if ($statement instanceof If_) {
            return $this->fillsACache($statement);
        }

        if (! $statement instanceof Static_) {
            return false;
        }

        $name = $this->emptyStaticCacheName($statement);
        if ($name === null) {
            throw new Refusal(
                'a static variable that is not an empty cache: a cache is dropped because it cannot change the '
                . 'answer, and a seeded one carries data that can',
                $statement->getStartLine(),
            );
        }

        $this->context->caches[$name] = ['rust' => self::PHP_ONLY, 'kind' => 'unfilled-cache', 'php' => self::PHP_ONLY];

        return true;
    }

    /**
     * The name a `static $x = [];` declares, or null when the statement is not that.
     *
     * One variable, initialised to an empty array. Two variables, or a seeded one, is not a cache this can drop.
     */
    private function emptyStaticCacheName(Static_ $statement): ?string
    {
        if (count($statement->vars) !== 1) {
            return null;
        }

        $variable = $statement->vars[0];
        if (! $variable->var instanceof Variable || ! is_string($variable->var->name)) {
            return null;
        }

        return $variable->default instanceof Array_ && $variable->default->items === []
            ? $variable->var->name
            : null;
    }

    /**
     * `return [<the errors>];` — the report it stands for, wherever the builder was written.
     *
     * Two spellings, and one question about each. The builder is either in the return or in a temporary a
     * line above it, which changes nothing. Where the report goes does change: inside a loop or a
     * conditional report the finding is emitted here, because a trailing report would run after the loop and
     * fire whichever way its guards went; outside one the emitter writes it at the end, and this only has to
     * say so.
     *
     * @return bool whether the return was fully accounted for, so the caller emits nothing more for it
     */
    private function takesTheReturnedErrors(Return_ $stmt): bool
    {
        if (! $stmt->expr instanceof Array_) {
            return false;
        }

        // The temporary spelling. The message was taken at the assignment, so there is nothing to take here.
        if (count($stmt->expr->items) === 1
            && ($sole = $stmt->expr->items[0]) !== null
            && $sole->value instanceof Variable
            && $this->context->pendingReport !== null
            && $sole->value->name === $this->context->pendingReport
        ) {
            $this->markTheTrailingReport();
            $this->context->pendingReport = null;

            return true;
        }

        foreach ($stmt->expr->items as $item) {
            if ($item === null || ! $this->isRuleErrorBuilder($item->value)) {
                continue;
            }

            $this->takeMessage($item->value);
            if (! $this->context->inLoop && ! $this->context->inConditionalReport) {
                $this->markTheTrailingReport();

                continue;
            }

            $this->context->lines[] = $this->reportNode();
            $this->context->lines[] = new Stm('bail', [], $this->context->indent);
            $this->context->reportedInline = true;
            // The message is now accounted for, so the *next* branch may take another one. Without this a
            // rule with two branches that each report their own thing refused on "a second identifier before
            // the first was reported" — which was false: the first had been reported, two lines up.
            $this->context->reportTaken = true;
        }

        return false;
    }

    /**
     * Record that the emitter still owes the rule a trailing report.
     *
     * Only from the rule's own body. A branch check and an inlined helper each report inside their own
     * method and the rule around them may end `return [];` — `NoDynamicNameRule` does, and marking its
     * branches' builders as the tail gave the plugin an unconditional report on every expression it saw.
     * Measured: without the test its emission gains one, which is how the condition was found.
     */
    private function markTheTrailingReport(): void
    {
        if ($this->atTheRulesOwnTail()) {
            $this->context->tailReportPending = true;
        }
    }

    /**
     * Whether translation is in the rule's own body rather than inside something it extracted.
     *
     * A branch check and an inlined helper both report from their own method, and the rule around them is
     * free to end `return [];`. So a builder taken in one of those says nothing about whether the emitter
     * still owes a trailing report — only one taken out here does.
     */
    private function atTheRulesOwnTail(): bool
    {
        return ! $this->context->checkMode && $this->context->inlineDepth === 0;
    }

    /**
     * Whether a statement is `if (<name> !== null) { $errors[] = <name>; }` for the name the previous
     * statement assigned.
     *
     * Structural on purpose: the same shape reached at translation time goes through
     * {@see isReportedErrorBookkeeping()}, which checks the name against the errors a reporter actually bound.
     * Here the binding has not happened yet, so the pairing with the preceding assignment is what stands in
     * for it  and a block whose last statement collects a name nothing above it assigned is not this shape.
     */
    private function appendsTheNameJustBound(Stmt $statement, Stmt $previous): bool
    {
        if (! $statement instanceof If_ || $statement->elseifs !== [] || $statement->else instanceof Else_
            || count($statement->stmts) !== 1
            || ! $previous instanceof Expression
            || ! $previous->expr instanceof Assign
            || ! $previous->expr->var instanceof Variable
            || ! is_string($name = $previous->expr->var->name)
        ) {
            return false;
        }

        $tested = $statement->cond;
        $subject = match (true) {
            $tested instanceof NotIdentical => $tested->left,
            $tested instanceof Instanceof_ => $tested->expr,
            default => null,
        };

        if (! $subject instanceof Variable || $subject->name !== $name) {
            return false;
        }

        $only = $statement->stmts[0];

        return $only instanceof Expression
            && $only->expr instanceof Assign
            && $only->expr->var instanceof ArrayDimFetch
            && ! $only->expr->var->dim instanceof Expr
            && $only->expr->expr instanceof Variable
            && $only->expr->expr->name === $name;
    }

    /** Whether a condition tests a variable that holds what a reporter already reported. */
    private function testsAReportedError(Expr $condition): bool
    {
        $subject = match (true) {
            $condition instanceof Identical, $condition instanceof NotIdentical => $condition->left,
            $condition instanceof Instanceof_ => $condition->expr,
            $condition instanceof BooleanNot => $condition->expr,
            default => null,
        };

        return $subject instanceof Variable
            && is_string($subject->name)
            && isset($this->context->passReported[$subject->name]);
    }

    /**
     * `if (COND) { $e = <a built error>; return [$e]; }` written as the one-statement guard it is.
     *
     * The temporary is the rule author's line-length break, not a step: it is assigned once, returned once,
     * and read nowhere else. Every reading below already handles `if (COND) { return [<a built error>]; }`,
     * so this normalises to that shape rather than teaching each of them a second one — which is also why it
     * runs before the branch and helper readings rather than beside them.
     *
     * Anything else is handed back untouched. The name has to match, the array has to hold exactly the one
     * item, and the assigned value has to be a built error: a temporary the body uses for something else is
     * a step, and dropping it would emit a rule that skipped work.
     */
    private function withoutTheReportTemporary(If_ $stmt): If_
    {
        if ($stmt->elseifs !== [] || $stmt->else instanceof Else_ || count($stmt->stmts) !== 2) {
            return $stmt;
        }

        [$first, $second] = $stmt->stmts;
        if (! $first instanceof Expression || ! $first->expr instanceof Assign
            || ! $first->expr->var instanceof Variable || ! is_string($first->expr->var->name)
            || ! $this->returnedRuleError($first->expr->expr) instanceof Expr
        ) {
            return $stmt;
        }

        if (! $second instanceof Return_ || ! $second->expr instanceof Array_ || count($second->expr->items) !== 1) {
            return $stmt;
        }

        $item = $second->expr->items[0];
        if ($item === null || $item->value instanceof Variable === false
            || $item->value->name !== $first->expr->var->name
        ) {
            return $stmt;
        }

        $returned = new Return_(new Array_([new ArrayItem($first->expr->expr)]), $second->getAttributes());

        return new If_($stmt->cond, ['stmts' => [$returned]], $stmt->getAttributes());
    }

    /**
     * Whether this `if` fills a cache declared above it, recording what the cache stands for.
     *
     * `if (! array_key_exists($k, $cache)) { $cache[$k] = <expr>; }`, and the `try`/`catch` variant where the
     * computation can throw and the catch stores null — `DetectsFacadeAlias` writes the second. Both mean the
     * same thing to a reader of the cache, so both record the same expression; a computation that cannot be
     * translated then refuses at the expression, which is where the real obstacle is.
     */
    private function fillsACache(If_ $statement): bool
    {
        if ($statement->elseifs !== [] || $statement->else instanceof Else_ || count($statement->stmts) !== 1) {
            return false;
        }

        $cache = $this->cacheMissCondition($statement->cond);
        if ($cache === null) {
            return false;
        }

        $stored = $this->storedIntoCache($statement->stmts[0], $cache);
        if (! $stored instanceof Expr) {
            return false;
        }

        $this->context->caches[$cache] = $this->resolve($stored, $statement->getStartLine());

        return true;
    }

    /** `! array_key_exists($k, $cache)` where `$cache` was declared a cache above: the name, or null. */
    private function cacheMissCondition(Expr $condition): ?string
    {
        if (! $condition instanceof BooleanNot
            || ! $condition->expr instanceof FuncCall
            || ! $condition->expr->name instanceof Name
            || $condition->expr->name->toString() !== 'array_key_exists'
            || count($condition->expr->getArgs()) !== 2
        ) {
            return null;
        }

        $table = $condition->expr->getArgs()[1]->value;
        if (! $table instanceof Variable || ! is_string($table->name)) {
            return null;
        }

        return ($this->context->caches[$table->name]['kind'] ?? null) === 'unfilled-cache' ? $table->name : null;
    }

    /**
     * `try { $x = <a lookup>; } catch (<anything>) { return []; }` as the binding plus the guard it implies.
     *
     * The rule writes a `try` because PHPStan's lookup throws where it finds nothing, and the catch is how it
     * declines. A plugin's equivalent lookup returns null instead, so the two halves translate to a binding
     * and a null guard — the catch is *not* dropped, which would widen the rule onto every name the codebase
     * does not know.
     *
     * Narrow on purpose. One statement in the `try`, a plain local binding, and every catch doing nothing but
     * taking the rule's own exit; anything else falls through to the refusal that names the statement. A
     * `finally`, or a catch that does work, is a different shape and this does not guess at it.
     *
     * @return bool whether the statement was taken, so the caller emits nothing more for it
     */
    private function bindsThroughACatch(TryCatch $stmt): bool
    {
        if ($stmt->finally instanceof Finally_ || $stmt->catches === [] || count($stmt->stmts) !== 1) {
            return false;
        }

        $bound = $stmt->stmts[0];
        if (! $bound instanceof Expression || ! $bound->expr instanceof Assign) {
            return false;
        }

        $assignment = $bound->expr;
        if (! $assignment->var instanceof Variable || ! is_string($assignment->var->name)) {
            return false;
        }

        $name = $assignment->var->name;

        foreach ($stmt->catches as $catch) {
            if (! $this->isReturnEmptyArray($catch->stmts)) {
                return false;
            }
        }

        $this->bindLocal($assignment, $bound->getStartLine());

        $local = $this->context->locals[$name] ?? null;
        if ($local === null) {
            throw new Refusal('a caught binding whose value the plugin does not carry', $stmt->getStartLine());
        }

        // The rewrite is only sound where the plugin's own reading answers *null* for exactly the failure the
        // catch was there to take. That is a fact about the reading, not about the `try`, so the kinds are
        // listed rather than inferred from the shape: any other assignment reaching here would get a null
        // guard that fires where the original continued, or never fires where the original caught — silent
        // in both directions. A rule wanting one is refused until its reading is known to answer null.
        $caught = self::NULL_ON_LOOKUP_FAILURE[$local['kind']] ?? null;
        if ($caught === null) {
            throw new Refusal(
                "a caught binding of a {$local['kind']}, whose reading is not known to answer null where the "
                . 'catch would have taken over',
                $stmt->getStartLine(),
            );
        }

        // The catch has to be the one the failure raises. A rule catching something else — a `LogicException`
        // around this lookup — still lets `FunctionNotFoundException` out, so replacing that catch with a null
        // guard makes the plugin bail where the rule does not. Compared on the written last segment, which is
        // how the rule spells it after importing.
        foreach ($stmt->catches as $catch) {
            foreach ($catch->types as $type) {
                if (! in_array($type->getLast(), $caught, true)) {
                    throw new Refusal(
                        'a catch of ' . $type->getLast() . ', which is not the failure this lookup reports as '
                        . 'null — replacing it would bail where the rule carries on',
                        $stmt->getStartLine(),
                    );
                }
            }
        }

        // Emitted as a guard directly rather than through a synthesised `isset()`: the value is a local the
        // plugin computed, and `isset()` in this vocabulary reads an array offset.
        $this->context->lines[] = new Stm('guard', [
            'condition' => $this->operand($local) . ' === null',
            'exit' => $this->context->backend->bail(),
        ], $this->context->indent);

        return true;
    }

    /**
     * What a fill body stores into the cache, or null when it stores something else.
     *
     * Either one assignment, or a `try` storing the computation with a `catch` storing null. The catch is not
     * translated: a plugin has no throwing computation to catch, and where the computation itself cannot be
     * carried the refusal lands on it.
     */
    private function storedIntoCache(Stmt $body, string $cache): ?Expr
    {
        if ($body instanceof TryCatch) {
            return count($body->stmts) === 1 ? $this->storedIntoCache($body->stmts[0], $cache) : null;
        }

        if (! $body instanceof Expression
            || ! $body->expr instanceof Assign
            || ! $body->expr->var instanceof ArrayDimFetch
            || ! $body->expr->var->var instanceof Variable
            || $body->expr->var->var->name !== $cache
        ) {
            return null;
        }

        return $body->expr->expr;
    }

    /**
     * `if (COND) { return []; }`, or inside a loop `if (COND) { continue; }`, or in an error helper
     * `if (COND) { return <error>; }`.
     */
    private function translateIf(If_ $stmt): void
    {
        // A guard on a name a reporter already reported. `if ($m === null) { continue; }` asks whether the
        // helper produced a finding, and here the helper *is* the report  so the answer is not available
        // and is not needed: the plugin reported where the reporter ran, and both branches of this guard lead
        // to the same place. The append that follows it is dropped for the same reason.
        if ($this->testsAReportedError($stmt->cond)) {
            return;
        }

        $stmt = $this->withoutTheReportTemporary($stmt);

        // `if (! array_key_exists($k, $cache)) { $cache[$k] = <expr>; }` — filling a cache declared above.
        // Nothing is emitted; the expression is resolved here, in the scope it was written in, and every later
        // read of `$cache[$k]` resolves to it.
        if ($this->fillsACache($stmt)) {
            return;
        }

        // A branch handling one of several node kinds the plugin registers for, with its own guards and its own
        // report. Its own method, so `return []` inside it declines that branch rather than the whole rule.
        if ($this->context->checkMode && $this->context->inlineDepth === 0 && $this->isBranchCheck($stmt)) {
            $this->translateBranchCheck($stmt);

            return;
        }

        // Inside an error helper the same `if (COND) { return [<error>]; }` is the condition to report *under*,
        // not a conditional report. A helper's return takes the message and emits nothing — the report comes
        // after its guards — so translating it as a block leaves an empty `if` and lets the next branch
        // overwrite the message. Asked before the block shape, and a no-op outside a helper because
        // {@see takeReportCondition} tests that first.
        if ($this->takesTheReportCondition($stmt)) {
            return;
        }

        // `if (A || B) { $x = ..; if (C) return null; return <error>; }` at the tail of an error helper: the
        // block is the helper's whole answer, so its condition is a guard. Emitting it as a block instead
        // leaves the report to the helper's tail, where it lands *after* the branch and fires for a subject
        // the branch excluded. Only at the tail — {@see TranslationContext::$atHelperTail} carries why.
        if ($this->foldsATerminalReportBlock($stmt)) {
            return;
        }

        // if (COND) { $message = ..; $errors[] = RuleErrorBuilder::..; }  — a conditional report rather than a
        // guard. A rule that reports two different things about the same subject writes one of these per
        // finding, and each carries its own message and identifier.
        if ($stmt->elseifs === [] && ! $stmt->else instanceof Else_ && $this->isConditionalReport($stmt->stmts)) {
            $this->translateConditionalReport($stmt);

            return;
        }

        if ($this->takenByALaterBranchReading($stmt)) {
            return;
        }

        if ($this->translatesAnOperatorDispatch($stmt)) {
            return;
        }

        // An `if`/`elseif` chain inside a conditional report, emitted as the chain it is. Sound for the same
        // reason the branch before the report is: a real `if-open`/`else`/`block-close` is written, so each
        // arm's own exit stays inside its arm and what follows the chain still runs. Outside a conditional
        // report the guard-folding paths assume a single-statement guard, so the refusal below stands there.
        //
        // `ArrayFilterStrictRule` writes it: a union arm that computes and conditionally bails, then two arms
        // that bail on a whole-type shape, then the report after the chain. Folding the arms into a guard
        // chain would be wrong for a reason the arms make plain -- an `elseif` is reached only when every
        // earlier condition was false, and a folded guard is reached regardless.
        if ($stmt->elseifs !== [] && $this->context->inConditionalReport) {
            $this->translateBranchChain($stmt);

            return;
        }

        if ($stmt->elseifs !== [] || count($stmt->stmts) !== 1
            || ($stmt->else instanceof Else_ && ! $this->isFlagAssignment($stmt->stmts[0]))
        ) {
            throw new Refusal('if statement that is not a single-statement guard, but ' . $this->guardBodyShape($stmt), $stmt->getStartLine());
        }

        $only = $stmt->stmts[0];

        // if (COND) { $flag = ..; } [else { $flag = ..; }]  — not a guard, a branch.
        if ($this->isFlagAssignment($only)) {
            $this->translateFlagBranch($stmt);

            return;
        }

        // In an error helper a guard that returns the error is the report condition, not an exit.
        if ($this->takeReportCondition($stmt, $only)) {
            return;
        }

        // `if ($e instanceof RuleError) { $errors[] = $e; }` where `$e` holds an error an inlined helper
        // already reported. The original is collecting what it will hand back; the plugin has nothing to
        // collect, so this is bookkeeping and translates to nothing.
        if ($this->isReportedErrorBookkeeping($stmt)) {
            return;
        }

        // `return $errors;` — an early return of the findings accumulated so far, which is what a rule that
        // checks several things in one pass writes when it decides to stop looking. Every one of those findings
        // was already reported where it was found, so this is the same exit as `return []`: the difference is
        // in what the *original* still has to hand back, and the emitted plugin hands back nothing.
        if ($this->isReturnAccumulator($stmt->stmts)) {
            $this->translateGuard($stmt->cond, $this->context->backend->bail());

            return;
        }

        $this->translateGuard($stmt->cond, $this->guardExit($stmt, $only));

    }

    /**
     * The branch readings that come after the block shapes, tried in order.
     *
     * Extracted only to keep {@see translateIf()} under the complexity limit when the last-branch reading
     * joined it  a new entry in the baseline is the thing this repository watches for, and a list of
     * `if (..) return;` readings is exactly what splits without changing what any of them does.
     */
    private function takenByALaterBranchReading(If_ $stmt): bool
    {
        // `if (COND) { $x = A; } else { $x = B; }` — one name bound two ways, which is a ternary written long.
        if ($this->bindConditionalValue($stmt)) {
            return true;
        }

        // `if (str_contains($name, '\\')) { $name = Strings::after($name, '\\', -1); }` — a name shortened
        // to its last segment, written as a branch because the helper form would need a helper.
        if ($this->takesTheLastSegment($stmt)) {
            return true;
        }

        // A block every path of which ends the iteration, which is `if (COND) { continue; }` however many
        // statements it holds.
        if ($this->alwaysEndsTheIteration($stmt)) {
            return true;
        }

        // `if (COND) { $flag = true; continue; }` — a flag the loop carries, set and then done with this
        // item. `NoServiceAutowireDuplicateRule` opens its loop with one: the statement that turns autowiring
        // on is not itself a finding, and every statement after it is judged differently.
        if ($this->setsAFlagAndEndsTheIteration($stmt)) {
            return true;
        }

        // if (COND) { $x = ..; if (OTHER) { return []; } return [<error>]; } — the rule's *last* branch,
        // holding a guard chain of its own. `DynamicCallOnStaticMethodsRule` writes one: the static test opens
        // it, a prototype exemption exits from inside it, and the report is its tail.
        //
        // Folded into the surrounding guard chain rather than translated as a block, because a plugin has one
        // exit and `return []` inside the branch means the same thing there as outside it. That is only true
        // while **nothing follows the branch**, which is what {@see isTheRulesLastBranch()} checks: hoist an
        // exit out of a branch with statements after it and the plugin skips them, which no snapshot would
        // show because the emitted file would still look like a rule.
        return $this->takesTheLastBranchAsAGuardChain($stmt);
    }

    /**
     * `if (COND) { <assignments and guards> return [<error>]; }` as the tail of a guard chain.
     *
     * Every statement before the report has to be one the surrounding chain can already take: an assignment,
     * or a guard whose body is `return []`. Anything else  a loop, a nested branch that does not exit, a
     * second report  is a shape this does not implement, and it refuses under the message below rather than
     * being flattened into something that reads like the rule and is not.
     */
    private function takesTheLastBranchAsAGuardChain(If_ $stmt): bool
    {
        if ($stmt->elseifs !== [] || $stmt->else instanceof Else_ || count($stmt->stmts) < 2) {
            return false;
        }

        if (! $this->isTheRulesLastBranch($stmt)) {
            return false;
        }

        $body = $stmt->stmts;
        $last = $body[count($body) - 1];
        if (! $this->isSingleErrorReturn($last)) {
            return false;
        }

        foreach (array_slice($body, 0, -1) as $leading) {
            $isAssignment = $leading instanceof Expression && $leading->expr instanceof Assign;
            $isExitingGuard = $leading instanceof If_
                && $leading->elseifs === []
                && ! $leading->else instanceof Else_
                && $this->isReturnEmptyArray($leading->stmts);

            if (! $isAssignment && ! $isExitingGuard) {
                return false;
            }
        }

        // Negated: the branch is entered *when* the condition holds, so the guard in front of the flattened
        // body has to exit when it does not. `translateGuard()` is same-polarity  — it exists for
        // `if (COND) { return []; }`, where the condition already names the exit  — and passing this one
        // through unnegated emitted a plugin that returned on every static method and reported on the
        // instance ones. It read as a guard and was the rule inside out.
        $this->translateGuard(new BooleanNot($stmt->cond), $this->context->backend->bail());

        foreach ($body as $inner) {
            $this->translateStatement($inner);
        }

        return true;
    }

    /**
     * Whether this `if` is the last thing the rule's own body does.
     *
     * The precondition for folding a branch into the guard chain around it. `return []` after the branch is
     * the rule saying it found nothing, which is what the plugin does by falling off the end  so a trailing
     * one is allowed and anything else is not.
     *
     * Compared by identity against the method's own statement list, so a branch of the same shape written
     * anywhere else answers no. {@see atTheRulesOwnTail()} is the other half: inside an inlined helper or a
     * check method the surrounding chain is not the rule's, and hoisting an exit out of one has a position
     * `refuseAHoistedExit()` already refuses.
     */
    private function isTheRulesLastBranch(If_ $stmt): bool
    {
        if (! $this->atTheRulesOwnTail() || ! $this->context->currentMethod instanceof ClassMethod) {
            return false;
        }

        $statements = array_values($this->context->currentMethod->stmts ?? []);
        $position = array_search($stmt, $statements, true);
        if (! is_int($position)) {
            return false;
        }

        $after = array_slice($statements, $position + 1);

        return $after === [] || (count($after) === 1 && $this->isReturnEmptyArray($after));
    }

    /**
     * Which exit a guard takes, from what its body does.
     *
     * `return []` leaves the whole rule; `continue` only ends this iteration. Which one it is comes from the
     * guard's own body, not from whether we happen to be in a loop.
     */
    private function guardExit(If_ $stmt, Stmt $only): string
    {
        if ($this->isReturnEmptyArray($stmt->stmts)) {
            return $this->context->backend->bail();
        }

        // `return null` in an inlined helper means "no value", not "stop the rule" — but only when the
        // enclosing loop belongs to the caller. Then it is the current item's answer and the iteration ends;
        // the rule's own check on the produced value follows, so both agree on what null means. A loop the
        // helper opened itself is the other case, and leaving it has to leave the helper.
        if (($this->context->isCollector || $this->context->inErrorHelper) && $this->isReturnNull($stmt->stmts)) {
            return $this->context->loopDepth > 0 && $this->context->loopDepth === $this->context->helperLoopFloor
                ? 'continue;'
                : $this->context->backend->bail();
        }

        // `if (! $scope->isInClass()) { throw new ShouldNotHappenException(); }` — an assertion the dispatch
        // already guarantees, not a decision the rule makes. `throw` is an expression in PHP 8, so php-parser
        // wraps it in a `Stmt_Expression` and the old refusal named that wrapper rather than the throw.
        //
        // It takes the exit `return []` takes. On every input where the assertion holds — all of them, or the
        // author would not have written it as one — the two engines agree; where it does not hold PHPStan
        // raises and the plugin declines, which is the under-reporting direction this repository takes when
        // one must be chosen. `Transpiler::throwsOnly()` already reads a throw-only guard the same way when
        // it walks a constructor.
        if ($only instanceof Expression && $only->expr instanceof Throw_) {
            return $this->context->backend->bail();
        }

        if ($only instanceof Continue_ && ! $only->num instanceof Expr) {
            if (! $this->context->inLoop) {
                throw new Refusal('continue outside a loop', $stmt->getStartLine());
            }

            return 'continue;';
        }

        // Says what the body *is*. "neither X nor Y" told a reader only what it is not, and the shape that
        // reaches here is usually a helper returning a value rather than a rule declining — a difference the
        // old message left them to find by opening the file.
        throw new Refusal(
            'guard body is neither `return []` nor `continue`, but ' . $this->describe($only),
            $stmt->getStartLine(),
        );
    }

    /**
     * What an `if` this cannot translate actually is, in the terms someone would build against.
     *
     * The bare message was the largest cluster in the census — sixteen registered rules — and it is not one
     * capability. Six are the withdrawn arithmetic family; of the remaining ten, every body is two statements
     * with no else, and those two statements are four different things: a flag then `continue`, a binding
     * then `return`, a binding then a nested `if`, two bindings. The emitted handling differs for each, so a
     * reader counting the label was sizing four jobs as one.
     *
     * Named the way the sibling refusal names a guard body — "but Stmt_Return" — so the four are countable
     * by grepping the whole line, which is what the census header asks for and this message made impossible.
     *
     * Distinct from {@see ifShape()}, which answers the same question for an `if` inside an *inlined helper*,
     * where the shape that matters is whether the body exits rather than what its statements are.
     */
    private function guardBodyShape(If_ $stmt): string
    {
        if ($stmt->elseifs !== []) {
            return sprintf(
                'a chain of %d elseif%s',
                count($stmt->elseifs),
                $stmt->else instanceof Else_ ? ' and an else' : '',
            );
        }

        if ($stmt->else instanceof Else_ && count($stmt->stmts) === 1) {
            return 'one statement and an else: ' . $stmt->stmts[0]->getType();
        }

        $kinds = array_map(static fn (Stmt $inner): string => $inner->getType(), $stmt->stmts);

        return sprintf(
            '%d statements%s: %s',
            count($kinds),
            $stmt->else instanceof Else_ ? ' and an else' : '',
            implode(' + ', $kinds),
        );
    }

    /**
     * Whether an `if` only files an already-reported error into an accumulator.
     *
     * Both halves are checked: the condition has to be an `instanceof` on a local this transpiler knows was
     * reported, and the body has to append *that* local and nothing else. A looser match would silently drop
     * a guard that does something.
     */
    private function isReportedErrorBookkeeping(If_ $stmt): bool
    {
        // `!== null` as readily as `instanceof RuleError`. A rule collecting what a reporter already reported
        // writes whichever null test its helper\'s return type invites  `?IdentifierRuleError` gets the
        // comparison, `RuleError` gets the instanceof, and both are the same bookkeeping.
        $condition = $stmt->cond;
        if ($condition instanceof NotIdentical
            && $condition->right instanceof ConstFetch
            && strtolower($condition->right->name->toString()) === 'null'
        ) {
            $condition = new Instanceof_($condition->left, new Name('PHPStan\\Rules\\RuleError'));
        }

        if (! $condition instanceof Instanceof_
            || ! $condition->expr instanceof Variable
            || ! is_string($condition->expr->name)
            || ! isset($this->context->reportedErrors[$condition->expr->name])
            || count($stmt->stmts) !== 1
            || $stmt->elseifs !== []
            || $stmt->else instanceof Else_
        ) {
            return false;
        }

        $only = $stmt->stmts[0];

        return $only instanceof Expression
            && $only->expr instanceof Assign
            && $only->expr->var instanceof ArrayDimFetch
            && ! $only->expr->var->dim instanceof Expr
            && $only->expr->expr instanceof Variable
            && $only->expr->expr->name === $condition->expr->name;
    }

    /**
     * Whether a block is `return <a report accumulator>;`.
     *
     * Only a *report* accumulator: a list a rule built holds nodes, and returning one of those is a value the
     * caller reads rather than an exit.
     *
     * @param array<Stmt> $statements
     */
    private function isReturnAccumulator(array $statements): bool
    {
        if (count($statements) !== 1) {
            return false;
        }

        $only = $statements[0];

        return $only instanceof Return_
            && $only->expr instanceof Variable
            && is_string($only->expr->name)
            && ($this->context->locals[$only->expr->name]['kind'] ?? null) === 'accumulator'
            && ! isset($this->context->listAccumulators[$only->expr->name]);
    }

    /**
     * Whether a block binds some locals and then appends exactly one finding, as its last statement.
     *
     * @param array<Stmt> $statements
     */
    private function isConditionalReport(array $statements): bool
    {
        if ($statements === []) {
            return false;
        }

        foreach ($statements as $index => $statement) {
            $last = $index === count($statements) - 1;

            // The other way a block ends in one finding: `return [<error>];` rather than `$errors[] = <error>`.
            // A rule that reports at most one thing writes the first; one that collects several writes the
            // second. Nineteen rules across the installed packages write the first, and it was refused as a
            // guard body that is not `return []` — which named the statement rather than what it does.
            if ($last && $this->isSingleErrorReturn($statement)) {
                return true;
            }

            // The third way a block ends in one finding: `if ($m !== null) { $errors[] = $m; }`, where `$m`
            // holds what a *reporter* already reported. A rule whose helper builds the finding writes this
            // instead of appending directly, and the collecting is what the original has to hand back rather
            // than anything a plugin does  {@see isReportedErrorBookkeeping()} translates it to nothing once
            // the assignment above has bound the name. Accepted structurally here, because that binding
            // happens while the body is translated and this runs before it.
            if ($last && $index > 0 && $this->appendsTheNameJustBound($statement, $statements[$index - 1])) {
                return true;
            }

            // The fourth: `$e = RuleErrorBuilder::..; return [$e];` -- the same finding as
            // {@see isSingleErrorReturn()} with the builder bound to a name first, which a rule writes when the
            // chain is too long for one line. Accepted structurally only; the *translation* already handles it,
            // because `translateConditionalReport()` sets `inConditionalReport` and the return path reports
            // against `pendingReport` there. `NoDuplicateArgAutowireByTypeRule` writes it two branches deep.
            if ($last && $index > 0 && $this->returnsTheNameJustBound($statement, $statements[$index - 1])) {
                return true;
            }

            // A conditional report nested one level: `if (A) { $t = ..; if (B) { <report> } }`. The block
            // form this predicate admits translates its body statements *recursively*, so an inner
            // conditional report needs no new emission -- only this acceptance.
            //
            // `NoDuplicateArgAutowireByTypeRule` writes it, binding the constructor type it then compares
            // against. Sound here for the reason the outer block is: what follows the branch still runs,
            // because a real `if-open`/`block-close` is emitted rather than the branch being folded into the
            // guard chain. {@see NonTerminalReportBranchRule} is the fixture that pins the difference.
            if ($last && $this->isNestedConditionalReport($statement)) {
                return true;
            }

            if (! $this->belongsInAConditionalReport($statement, $last)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `if (COND) { return null; }` or `{ return []; }` — a guard that declines rather than reporting.
     *
     * The two spellings are the same statement in different positions: a helper returning `?RuleError` writes
     * the first and a rule returning a list writes the second. Neither builds a finding, which is what lets
     * one sit among the statements of a conditional report without ending it.
     */
    private function isBailingGuard(Stmt $statement): bool
    {
        if (! $statement instanceof If_
            || $statement->elseifs !== []
            || $statement->else instanceof Else_
            || count($statement->stmts) !== 1
        ) {
            return false;
        }

        $only = $statement->stmts[0];
        if (! $only instanceof Return_ || ! $only->expr instanceof Expr) {
            return false;
        }

        return $this->isNullLiteralExpression($only->expr)
            || ($only->expr instanceof Array_ && $only->expr->items === []);
    }

    /** Whether an expression is the literal `null`. */
    private function isNullLiteralExpression(Expr $expr): bool
    {
        return $expr instanceof ConstFetch && strtolower($expr->name->toString()) === 'null';
    }

    /** `return [<one built error>];` — a block that reports and exits rather than collecting. */
    /**
     * A conditional report nested one level: `if (B) { <report> }` as the last statement of a branch body.
     *
     * Extracted so {@see isConditionalReport()} stays inside the method-complexity limit rather than earning
     * a baseline entry -- the split this repository prefers over a row.
     */
    private function isNestedConditionalReport(Stmt $statement): bool
    {
        return $statement instanceof If_
            && $statement->elseifs === []
            && ! $statement->else instanceof Else_
            && $this->isConditionalReport($statement->stmts);
    }

    /** `$e = RuleErrorBuilder::..->build(); return [$e];` — one finding, bound to a name first. */
    private function returnsTheNameJustBound(Stmt $statement, Stmt $previous): bool
    {
        if (! $statement instanceof Return_
            || ! $statement->expr instanceof Array_
            || count($statement->expr->items) !== 1
        ) {
            return false;
        }

        $only = $statement->expr->items[0];
        if (! $only instanceof ArrayItem || ! $only->value instanceof Variable || ! is_string($only->value->name)) {
            return false;
        }

        return $previous instanceof Expression
            && $previous->expr instanceof Assign
            && $previous->expr->var instanceof Variable
            && $previous->expr->var->name === $only->value->name
            && $this->isRuleErrorBuilder($previous->expr->expr);
    }

    private function isSingleErrorReturn(Stmt $statement): bool
    {
        if (! $statement instanceof Return_) {
            return false;
        }

        // Inside an error helper the finding is returned bare, because the helper's own return type is
        // `?IdentifierRuleError` rather than a list. Both spellings are one finding and the translation is
        // the same; only the wrapper differs, so accepting one and not the other refused a rule on where it
        // put its brackets. `MockMethodCallRule::checkCallOnType()` writes the bare form.
        if ($this->context->inErrorHelper && $statement->expr instanceof Expr) {
            return $this->isRuleErrorBuilder($statement->expr);
        }

        if (! $statement->expr instanceof Array_ || count($statement->expr->items) !== 1) {
            return false;
        }

        $only = $statement->expr->items[0];

        return $only instanceof ArrayItem && $this->isRuleErrorBuilder($only->value);
    }

    /**
     * `in_array($x, $this->configuredList, true)` where the list arrived as a configured lookup.
     *
     * Its own method so {@see inArrayPredicate()} stays under the complexity limit; the branch is unchanged.
     *
     * @param Descriptor  $haystack
     * @param array<Arg>  $args
     */
    private function membershipInALookup(array $haystack, array $args, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('in_array() over a lookup, which only the PHP target carries', $line);
        }

        return $this->context->backend->call('lookup_has_value', [
            $this->operand($haystack),
            $this->stringValue($args[0]->value, $line),
        ]);
    }

    /**
     * `in_array(A::class, $type->getObjectClassNames(), true)` -- membership over every class a type names.
     *
     * The descriptor for that call is `sole-class`, because most rules ask `count(..) === 1` and then use the
     * single name; it carries the list rendering alongside for the rules that iterate, and this is a third
     * way to ask it. The single-class reduction is the wrong one here: an intersection like `MockObject&Foo`
     * has no sole class, so reducing would answer null and the membership test would go quiet on exactly the
     * type `MockMethodCallRule` exists to report on.
     *
     * @param Descriptor $haystack
     */
    private function membershipInTheClassesATypeNames(array $haystack, Expr $needle, bool $strict, int $line): string
    {
        if (! $strict) {
            throw new Refusal('in_array() without strict comparison, over the classes a type names', $line);
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('in_array() over the classes a type names, which only the PHP target carries', $line);
        }

        return $this->context->backend->call('names_contain', [
            $this->handlePart($haystack, 'listPhp', $line),
            $this->nameText($this->resolve($needle, $line), $line),
        ]);
    }

    /**
     * Whether one statement of a candidate conditional-report block belongs in it.
     *
     * A bail among the statements before the finding -- `if (count($mockClasses) === 0) { return null; }` --
     * says "no finding from here" and is not itself a report, so it neither ends the block nor disqualifies
     * it. `MockMethodCallRule` writes one between binding the classes it will name and building the message
     * about them.
     *
     * Only inside an error helper, which is where that rule writes it. Accepting it in a rule's own body
     * admitted blocks that were already translating as a folded guard chain and rerouted them through
     * {@see translateConditionalReport()} instead -- `DynamicCallOnStaticMethodsRule` moved from two guards
     * and a report to a nested block, the same behaviour in a different file, for a rule that needed nothing.
     */
    /**
     * Whether a statement before the report belongs in a conditional report's block.
     *
     * Assignments, and a bailing guard inside an error helper. **Not any branch, tried and refuted by this
     * repository's own fixture.** `ArrayFilterStrictRule`'s one-argument block is
     * `$a = ..; $b = ..; if (..) {..} elseif ..; return [<error>];`, so accepting a mid-block `If_` is the
     * obvious first step toward it -- and accepting one makes `NonTerminalReportBranchRule` emit, a fixture
     * written *to be refused*. Its docblock is the argument: something follows its branch, so folding the
     * branch into the guard chain would return on every call whose name is not `first` and leave a reader
     * looking at a guard chain that appears correct. The same acceptance restructured
     * `DynamicCallOnStaticMethodsRule`, an emitting rule, from a guard chain into a conditional report --
     * equivalent by reading, and a shipped rule's emitted bytes moved on nothing but my reading.
     *
     * So the precondition that acceptance has to satisfy is the one the fixture pins: nothing may follow the
     * branch. A mid-block branch in a conditional report does have the report after it, which is why the
     * naive acceptance is unsound rather than merely wide.
     */
    private function belongsInAConditionalReport(Stmt $statement, bool $last): bool
    {
        if (! $last && $this->context->inErrorHelper && $this->isBailingGuard($statement)) {
            return true;
        }

        // A branch before the report, translated by the ordinary statement path. Sound for the reason
        // {@see isNestedConditionalReport()} gives: `translateConditionalReport()` emits a real
        // `if-open`/`block-close`, so what follows the branch still runs -- unlike a fold into the guard
        // chain, which is what `NonTerminalReportBranchRule`'s docblock was written against.
        if (! $last && $statement instanceof If_) {
            return true;
        }

        if (! $statement instanceof Expression || ! $statement->expr instanceof Assign) {
            return false;
        }

        $appends = $statement->expr->var instanceof ArrayDimFetch
            && ! $statement->expr->var->dim instanceof Expr
            && $this->isRuleErrorBuilder($statement->expr->expr);

        return $last === $appends;
    }

    /**
     * Whether an `if` inside an error helper is a condition to report *under* rather than a block.
     *
     * The single-statement form, which {@see takeReportCondition()} collects. Its own predicate so the shape
     * test sits beside the two other report-block shapes rather than inside the statement dispatch.
     */
    private function takesTheReportCondition(If_ $stmt): bool
    {
        return $stmt->elseifs === []
            && ! $stmt->else instanceof Else_
            && count($stmt->stmts) === 1
            && $this->takeReportCondition($stmt, $stmt->stmts[0]);
    }

    /**
     * Fold a terminal report block's condition into the guard chain, and say whether it applied.
     *
     * `if (A || B) { $x = ..; if (C) return null; return <error>; }` at the tail of an error helper is the
     * helper's whole answer, so its condition is a guard and folding it is exactly equivalent. Emitting it
     * as a block instead leaves the report to the helper's tail, where it lands *after* the branch and fires
     * for a subject the branch excluded -- `MockMethodCallRule` would have reported every method call whose
     * method it could not resolve, mock or not.
     *
     * Only at the tail. What follows a non-terminal branch still runs, so folding its condition would
     * decline the rest of the helper, and {@see NonTerminalReportBranchRule} is the fixture that pins the
     * difference.
     */
    private function foldsATerminalReportBlock(If_ $stmt): bool
    {
        if (! $this->context->inErrorHelper
            || ! $this->context->atHelperTail
            || $stmt->elseifs !== []
            || $stmt->else instanceof Else_
            || count($stmt->stmts) < 2
            || ! $this->isConditionalReport($stmt->stmts)
        ) {
            return false;
        }

        $this->context->lines[] = new Stm('guard', [
            'condition' => '!(' . $this->translateCondition($stmt->cond) . ')',
            'exit' => $this->context->backend->bail(),
        ], $this->context->indent);

        $atTail = $this->context->atHelperTail;
        $this->context->atHelperTail = false;

        try {
            foreach ($stmt->stmts as $inner) {
                $this->translateStatement($inner);
            }
        } finally {
            $this->context->atHelperTail = $atTail;
        }

        return true;
    }

    private function translateConditionalReport(If_ $stmt): void
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a conditional report, which only the PHP target carries', $stmt->getStartLine());
        }

        // What the condition established holds *inside* the block and not after it, which is the same rule
        // {@see keepNarrowingsOf()} applies inside a connective and {@see translateGuard()} applies to an
        // exiting guard. This block is entered where the condition held, so its statements see the narrowing;
        // the statements after it are reached whether or not it held, so they must not.
        //
        // Without the restore a narrowing leaked from one conditional report into the next, and a rule that
        // asks two different questions about the same local is exactly where that shows. Reproduced at
        // thirty lines: two `instanceof` helpers over one argument, each clean alone, and together the second
        // one's field read resolves against the first one's kind — `instanceof Identifier on a name-expr`
        // with the calls one way round and `instanceof Name on a member selector` with them the other, so the
        // refusal follows whichever ran first. `AssertSameWithCountRule` is the rule in the corpus that
        // writes it, testing its argument for `count(...)` and then for `->count()`.
        //
        // A refusal is the good outcome here and it is not the only one available: the field read can also
        // *resolve* against the wrong kind, which emits a plugin that asks the wrong question and reports.
        // {@see rememberNarrowedKind()} records the same hazard from the other side.
        //
        // The restore covers the *condition* too, not only the block. A condition that refuses partway has
        // already recorded whatever it narrowed before the refusal, and in survey mode the statement is
        // stepped over and translation carries on -- so a rollback that starts after the condition leaves the
        // stale kind standing for every later statement. `AssertSameWithCountRule` is that case: its first
        // condition narrows the argument to a `FuncCall` and then refuses on `->yes()`, and its second
        // condition reads the same argument as a `MethodCall`.
        $indent = $this->context->indent;
        $narrowings = $this->context->narrowedKinds;
        $inConditionalReport = $this->context->inConditionalReport;

        try {
            $condition = $this->translateCondition($stmt->cond);
            $this->context->lines[] = new Stm('if-open', ['condition' => $condition], $this->context->indent);
            $this->context->indent += 4;
            $this->context->inConditionalReport = true;

            foreach ($stmt->stmts as $statement) {
                $this->translateStatement($statement);
            }

            $this->context->indent -= 4;
        } catch (Refusal $refusal) {
            $this->context->indent = $indent;

            throw $refusal;
        } finally {
            $this->context->inConditionalReport = $inConditionalReport;
            $this->context->narrowedKinds = $narrowings;
        }

        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
    }

    /**
     * `$this->something(...)`, with a plain method name.
     *
     * @phpstan-assert-if-true MethodCall&object{name: Identifier} $value
     */
    public function isOwnMethodCall(Expr $value): bool
    {
        return $value instanceof MethodCall
            && $value->var instanceof Variable
            && $value->var->name === 'this'
            && $value->name instanceof Identifier;
    }

    /**
     * `if (COND) { return <error>; }` inside an error helper: a condition to report under, not an exit.
     */
    private function takeReportCondition(If_ $stmt, Stmt $only): bool
    {
        $built = $this->context->inErrorHelper && $only instanceof Return_ && $only->expr instanceof Expr
            ? $this->returnedRuleError($only->expr)
            : null;
        if (! $built instanceof Expr) {
            return false;
        }

        // Read after taking the message, so each branch records the message and identifier *it* reports
        // under rather than whichever was taken last.
        $this->takeMessage($built);
        $this->context->reportConditions[] = [
            'condition' => $this->stripOuterParentheses($this->translateCondition($stmt->cond)),
            'message' => $this->reportedMessage(),
            'code' => $this->reportedCode(),
            'anchor' => $this->context->anchor ?? $this->emitter->defaultAnchor(),
        ];
        // The next branch is free to report something else: this one is now accounted for.
        $this->context->reportTaken = true;

        return true;
    }

    /**
     * The reports an inlined error helper's branches add up to.
     *
     * One shape when every branch reports the same thing: a single guard that bails unless one of the
     * conditions holds, and the rule's own trailing report says what. Another when they differ: a report per
     * branch, and no trailing one. The first is the dominant shape in the corpus and its emitted output is
     * unchanged by this method existing.
     */
    private function emitHelperReports(): bool
    {
        if ($this->context->reportConditions === []) {
            return false;
        }

        $reports = [];
        foreach ($this->context->reportConditions as $branch) {
            $reports[$branch['message'] . '|' . $branch['code'] . '|' . $branch['anchor']] = true;
        }

        // Outside check mode the rule appends one report of its own, so the helper only has to say when to
        // reach it. In check mode there is no trailing report to reach: a guard that bailed would leave the
        // check silent, which is the failure this whole mode exists to avoid.
        if (count($reports) === 1 && ! $this->context->checkMode) {
            // The helper reports when any of them holds, so the rule bails when none does.
            $this->context->lines[] = new Stm('guard', [
                'condition' => '!((' . implode(' || ', array_column($this->context->reportConditions, 'condition')) . '))',
                'exit' => $this->context->backend->bail(),
            ], $this->context->indent);

            return true;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a helper reporting different findings per branch, which only the PHP target carries');
        }

        // Branches reporting the same finding collapse to one `if` over their disjunction, rather than the
        // same report written once per branch.
        $branches = count($reports) === 1
            ? [['condition' => implode(' || ', array_column($this->context->reportConditions, 'condition'))] + $this->context->reportConditions[0]]
            : $this->context->reportConditions;

        // Each of these branches `return`s in the original, so the fall-through below is only reached when
        // none of them held. Without the exit a name ending in `Trait` would report the trait finding here and
        // the interface finding after it — two findings where the rule gives one.
        $trailing = $this->context->helperTrailingReport;

        foreach ($branches as $branch) {
            $this->context->lines[] = new Stm('if-open', ['condition' => $branch['condition']], $this->context->indent);
            $this->context->indent += 4;
            $this->context->lines[] = new Stm('report', [
                'anchor' => $branch['anchor'],
                'message' => $branch['message'],
                'code' => $branch['code'],
            ], $this->context->indent);

            if ($trailing) {
                $this->context->lines[] = new Stm('bail', [], $this->context->indent);
            }

            $this->context->indent -= 4;
            $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
        }

        // The helper's own last statement reports too, after every condition above it. Dropping it left the
        // plugin silent exactly where the original reports: `processInterfaceSuffix()` guards the trait
        // message and falls through to the interface one.
        if ($trailing) {
            $this->context->lines[] = $this->reportNode();
        }

        $this->context->reportedInline = true;

        return true;
    }

    /**
     * Refuses a rule that asks a *second* independent check in one pass.
     *
     * Each check's guards become the rule's guards, so the first one's "not my case" exits the rule and every
     * later check is unreachable — the merged rule would report only its first sub-rule and look complete doing
     * it. `hihaho/phpstan-rules` merges three rules per node kind exactly like that, for performance.
     *
     * Counted where a check *reports*, not where a helper is inlined: a helper that forwards to another, or
     * hands back a value, is one check however many methods it spans.
     *
     * Reached only outside check mode, where each check gets its own method and the flattening cannot happen —
     * see {@see openCheck()}. It still stands for the targets that carry no such mode.
     */
    private function refuseASecondCheck(int $line): void
    {
        if ($this->context->inlineDepth === 0 && $this->context->checksReported >= 1) {
            throw new Refusal(
                'a rule that asks several independent checks in one pass: flattening them would let the first '
                . "one's guards exit the rule, leaving the rest unreachable",
                $line,
            );
        }
    }

    /**
     * The interface an `implementsInterface()` asks about, as text.
     *
     * A written literal or a constant standing for one is folded here, the same way a method name is
     * {@see methodNameArgument}: `implementsInterface(SymfonyClass::EVENT_SUBSCRIBER_INTERFACE)` names a
     * class through a class of constants, and the value is known at transpile time exactly as a literal
     * would be. Without this the argument went through generic resolution, which refuses a string literal by
     * node kind — so both spellings a rule can write were refused and only a name read off the node worked.
     */
    private function interfaceNameArgument(Expr $expr, int $line): string
    {
        if ($expr instanceof String_ || $expr instanceof ClassConstFetch || $expr instanceof Concat) {
            return $this->bytesValue($expr, $line);
        }

        return $this->nameText($this->resolve($expr, $line), $line);
    }

    /**
     * The written name behind a node's `name`, or null when it is computed.
     *
     * `$node->name` is `Identifier|Expr` on most of php-parser's nodes, and `(string) $node->name` reads as a
     * safe way to compare it. It is not: an `Identifier` has `__toString()` and an `Expr` does not, so a rule
     * written with a dynamic name kills the cast. `$node->{'value'}` in a numeric comparison is enough, and
     * what reached the terminal was
     *
     *     REFUSE  Object of class PhpParser\Node\Scalar\String_ could not be converted to string
     *
     * — a PHP type error where the refusal should have named the construct. Sixteen sites cast this way and
     * now ask instead; a computed name answers null, fails whatever comparison follows, and reaches the
     * refusal the vocabulary meant to raise.
     *
     * Only those sixteen. Nine more casts in this file sit where the name is already known to be an
     * `Identifier`, and converting them too made six call sites take a `?string` they cannot use — measured,
     * by doing it and reading the errors.
     */
    private function identifierName(mixed $name): ?string
    {
        return $name instanceof Identifier ? $name->toString() : null;
    }

    /**
     * A descriptor read as the string a name-taking `Support` helper expects.
     *
     * The name a rule hands `hasFunction()` is usually the call's own name *node*, and the helpers take the
     * text. Passing the node instead was a `TypeError` in the worker, which surfaces as an orchestrator
     * protocol error naming neither the rule nor the argument — so the reduction is done here, by kind.
     *
     * @param Descriptor $subject
     */
    private function nameText(array $subject, int $line): string
    {
        return match ($subject['kind']) {
            'bytes', 'class-name', 'config-bytes', 'resolved-name' => $this->operand($subject),
            'local-name', 'name-selector', 'name-expr' => $this->context->backend->call('text_of', [$this->operand($subject)]),
            // A written parameter type, read as the *resolved* name. `->toString()` on a php-parser `Name`
            // gives what PHPStan resolved it to, and `hintName()` answers the same way — which is what a rule
            // comparing a parameter type against a namespace fragment needs. `text_of` would give the name as
            // written, so an imported `Money` would miss a `#(ValueObject)#` match the original makes.
            'hint', 'hint-option' => 'Support::hintName($context, ' . $this->operand($subject) . ')',
            default => throw new Refusal("cannot read a {$subject['kind']} as a name", $line),
        };
    }

    /** A branch whose body is a guard chain ending in a built rule error, which is a check. */
    /**
     * `if ($node instanceof BinaryOpDiv) { $l = $node->left; $r = $node->right; }
     * elseif ($node instanceof AssignOpDiv) { $l = $node->var; $r = $node->expr; }
     * else { return []; }`
     *
     * The six arithmetic rules in `phpstan-strict-rules` open with this, and it reads as a branch that
     * *binds* — which no other `if` shape here does, since every one of them guards or reports. It is not.
     * `internal/probe-binary-operands.php` shows `Binary` and `Assignment` carrying identical children in
     * identical order, so `->left`/`->var` and `->right`/`->expr` are one navigation apiece and both arms
     * bind the same two things. What is left is a guard: the rule acts on these operators and declines
     * everything else, which is what the `else` says.
     *
     * **The identity is proved per rule, not assumed.** Each arm is translated with its own Mago kind in
     * scope, so `->left` resolves through `REFINEMENTS['Binary']` and `->var` through
     * `REFINEMENTS['Assignment']`, and the resulting descriptors are compared. Where they differ this
     * refuses and the rule keeps its old refusal, because collapsing arms that bind different things would
     * emit a rule that reads one operand and reports about the other — a plugin that loads and is wrong.
     */
    private function translatesAnOperatorDispatch(If_ $stmt): bool
    {
        $arms = $this->operatorDispatchArms($stmt);
        if ($arms === null) {
            return false;
        }

        $bindings = null;
        foreach ($arms as [$kind, $statements]) {
            $resolved = $this->dispatchArmBindings($kind, $statements);
            if ($resolved === null) {
                return false;
            }

            if ($bindings !== null && $resolved !== $bindings) {
                return false;
            }

            $bindings = $resolved;
        }

        if ($bindings === null || $bindings === []) {
            return false;
        }

        $tests = [];
        foreach ($arms as [, , $condition]) {
            $tests[] = $this->stripOuterParentheses($this->translateCondition($condition));
        }

        $this->context->lines[] = new Stm('guard', [
            'condition' => '!(' . implode(' || ', $tests) . ')',
            'exit' => $this->context->backend->bail(),
        ], $this->context->indent);

        // Arm one, with its kind in scope. Every arm was proved to bind the same descriptors above, so which
        // one is emitted cannot matter — and emitting through the ordinary statement path keeps the locals
        // registered the way every later read of them expects.
        [$kind, $statements] = $arms[0];
        $outer = $this->context->nodeKind;
        $this->context->nodeKind = $kind;

        try {
            foreach ($statements as $statement) {
                $this->translateStatement($statement);
            }
        } finally {
            $this->context->nodeKind = $outer;
        }

        return true;
    }

    /**
     * The dispatch's arms as `[mago kind, statements, condition]`, or null when this is not that shape.
     *
     * Requires the `else` to decline outright. An `else` doing anything else means the rule has a path this
     * would drop, and an arm testing anything but an operator class on the hook node is a different shape.
     *
     * @return list<array{string, list<Stmt>, Expr}>|null
     */
    private function operatorDispatchArms(If_ $stmt): ?array
    {
        if (! $stmt->else instanceof Else_ || count($stmt->else->stmts) !== 1) {
            return null;
        }

        $decline = $stmt->else->stmts[0];
        if (! $decline instanceof Return_ || ! $decline->expr instanceof Array_ || $decline->expr->items !== []) {
            return null;
        }

        $arms = [];
        // `array_values`, because `Stmt::$stmts` is an `array` and the arms are compared as lists: PHPStan
        // reads a non-empty-array where the shape declares a list, and a re-keyed body would compare unequal
        // to an identical one written elsewhere.
        foreach ([[$stmt->cond, array_values($stmt->stmts)], ...array_map(
            static fn (ElseIf_ $arm): array => [$arm->cond, array_values($arm->stmts)],
            $stmt->elseifs,
        )] as [$condition, $statements]) {
            $kind = $this->operatorArmKind($condition);
            if ($kind === null || $statements === []) {
                return null;
            }

            $arms[] = [$kind, $statements, $condition];
        }

        return count($arms) < 2 ? null : $arms;
    }

    /** The Mago kind an arm's `instanceof` narrows the hook node to, or null when it is not one. */
    private function operatorArmKind(Expr $condition): ?string
    {
        if (! $condition instanceof Instanceof_ || ! $condition->class instanceof Name) {
            return null;
        }

        if (! $condition->expr instanceof Variable || $condition->expr->name !== 'node') {
            return null;
        }

        $wanted = $this->resolveClassName($condition->class);

        return Vocabulary::OPERATOR_KINDS[$wanted][2] ?? null;
    }

    /**
     * What one arm binds, as `local name => emitted expression`, or null when it binds anything else.
     *
     * Resolved with the arm's kind in scope and *without* emitting, so the comparison in
     * {@see translatesAnOperatorDispatch()} happens before any line is written.
     *
     * @param list<Stmt> $statements
     *
     * @return array<string, string>|null
     */
    private function dispatchArmBindings(string $kind, array $statements): ?array
    {
        $outer = $this->context->nodeKind;
        $this->context->nodeKind = $kind;

        try {
            $bindings = [];
            foreach ($statements as $statement) {
                if (! $statement instanceof Expression
                    || ! $statement->expr instanceof Assign
                    || ! $statement->expr->var instanceof Variable
                    || ! is_string($statement->expr->var->name)
                ) {
                    return null;
                }

                $bindings[$statement->expr->var->name] = $this->operand(
                    $this->resolve($statement->expr->expr, $statement->getStartLine()),
                );
            }

            return $bindings;
        } catch (Refusal) {
            // A navigation this arm cannot express is not a reason to fail the rule here: returning null
            // hands it back to the ordinary path, which refuses with the message that names the real cause.
            return null;
        } finally {
            $this->context->nodeKind = $outer;
        }
    }

    public function isBranchCheck(If_ $statement): bool
    {
        if ($statement->elseifs !== [] || $statement->else instanceof Else_) {
            return false;
        }

        if ($this->delegatedCheck($statement) instanceof MethodCall) {
            return true;
        }

        if (count($statement->stmts) < 2) {
            return false;
        }

        $last = $statement->stmts[count($statement->stmts) - 1];
        if (! $last instanceof Return_ || ! $last->expr instanceof Array_ || count($last->expr->items) !== 1) {
            return false;
        }

        $returned = $last->expr->items[0]->value ?? null;

        // The error is built into a local first — `$ruleError = RuleErrorBuilder::..` — and returned wrapped.
        // Anything else returned from a branch is not a finding this can place.
        return $returned instanceof Variable
            && is_string($returned->name)
            && $this->buildsErrorInto($statement->stmts, $returned->name);
    }

    /**
     * The helper call a branch hands its whole case to, or null when the branch is not one.
     *
     * `if ($node instanceof Interface_) { return $this->processInterfaceSuffix($node->name); }` — the branch
     * says which case this is and the helper decides it. That is the same check as a branch that guards and
     * builds inline; the difference is only where the guards are written, and inlining puts them back.
     *
     * The helper has to build a rule error. A branch returning any other call is a value the rule does
     * something else with, and treating it as a check would report where the rule does not.
     */
    private function delegatedCheck(If_ $statement): ?MethodCall
    {
        if (count($statement->stmts) !== 1) {
            return null;
        }

        $only = $statement->stmts[0];
        if (! $only instanceof Return_
            || ! $only->expr instanceof MethodCall
            || ! $this->isOwnMethodCall($only->expr)
            || ! $only->expr->name instanceof Identifier
        ) {
            return null;
        }

        $declaring = $this->declaringOf($only->expr->name->toString());

        return $declaring !== null
            && $this->buildsRuleError($this->findMethod($declaring['class'], $only->expr->name->toString()))
            ? $only->expr
            : null;
    }

    /**
     * Whether one of these statements assigns a built rule error to that name.
     *
     * @param array<Stmt> $statements
     */
    private function buildsErrorInto(array $statements, string $name): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Expression
                && $statement->expr instanceof Assign
                && $statement->expr->var instanceof Variable
                && $statement->expr->var->name === $name
                && $this->isRuleErrorBuilder($statement->expr->expr)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A branch check, as its own method on the plugin.
     *
     * The branch's condition becomes the check's first guard, negated: it says which case this is, so anything
     * else declines. The statements after it are ordinary rule-body statements — guards, bindings, the built
     * error — and the report lands where {@see finishCheck} puts it.
     */
    private function translateBranchCheck(If_ $statement): void
    {
        // A branch that hands its whole case to a helper. The helper's own guards and its built error are what
        // this check is made of, so inlining it *is* the translation — {@see inlineErrorHelper} already turns
        // a helper's guards into the rule's guards and its returned error into the report, and it names the
        // check after the helper, which reads better than a branch number.
        $delegated = $this->delegatedCheck($statement);
        if ($delegated instanceof MethodCall && $delegated->name instanceof Identifier) {
            $this->inlineErrorHelper(
                $delegated->name->toString(),
                $delegated->getArgs(),
                $statement->getStartLine(),
                null,
                '!(' . $this->stripOuterParentheses($this->translateCondition($statement->cond)) . ')',
            );

            return;
        }

        $checkStart = count($this->context->lines);

        $this->context->lines[] = new Stm('guard', [
            'condition' => '!(' . $this->stripOuterParentheses($this->translateCondition($statement->cond)) . ')',
            'exit' => $this->context->backend->bail(),
        ], $this->context->indent);

        foreach ($statement->stmts as $inner) {
            $this->translateStatement($inner);
        }

        $this->context->lines[] = $this->reportNode();
        $this->closeCheck($checkStart, $this->branchCheckName($statement), $this->context->locals);
        $this->context->reportTaken = true;
    }

    /**
     * What to call a branch check, taken from the first node kind its condition names.
     *
     * A branch has no method name to borrow, and numbering them says nothing. The kind does: a reader of the
     * emitted plugin sees `checkClassConstantAccess` and knows which of the registered targets it handles.
     */
    private function branchCheckName(If_ $statement): string
    {
        foreach ((new NodeFinder())->findInstanceOf([$statement->cond], Instanceof_::class) as $test) {
            if (! $test->class instanceof Name) {
                continue;
            }

            $kind = Vocabulary::EXPRESSION_KINDS[$this->resolveClassName($test->class)] ?? null;
            if ($kind !== null) {
                return $kind;
            }
        }

        return 'branch' . (count($this->context->checks) + 1);
    }

    /**
     * Where this check's statements begin, or null when the rule is not emitted per check.
     *
     * In check mode each check gets its own method, so the flattening {@see refuseASecondCheck} guards against
     * cannot happen and the refusal does not apply. {@see closeCheck} moves the statements out once the helper
     * has reported; a helper that turns out to bind a value rather than report leaves the mark unused.
     */
    private function openCheck(int $line): ?int
    {
        if ($this->context->checkMode && $this->context->inlineDepth === 0) {
            return count($this->context->lines);
        }

        $this->refuseASecondCheck($line);

        return null;
    }

    /**
     * Emit whatever an inlined helper decided, and move it into its own method when in check mode.
     *
     * @param int|null                            $checkStart where this check's statements begin, or null outside check mode
     * @param array<string, array<string, mixed>> $available  the locals bound at the call site
     */
    private function finishCheck(?int $checkStart, string $method, array $available, ?string $resultInto = null): void
    {
        $reported = $this->emitHelperReports();
        if ($reported && $this->context->inlineDepth === 1) {
            // Depth 1 is the outermost inline: the check whose guards land in the rule body.
            ++$this->context->checksReported;
        }

        if ($checkStart === null) {
            return;
        }

        // A helper that took a message rather than collecting conditions reports once, after its guards.
        // Outside check mode the rule appends that report itself; here it belongs to the check, because the
        // check is what the guards above it decline.
        if (! $reported) {
            $this->context->lines[] = $this->reportNode();
        }

        $this->closeCheck($checkStart, $method, $available, $resultInto);
    }

    /**
     * Move the statements one check emitted out of the rule body and into a private method of the plugin.
     *
     * The point of the method is its `return`: a guard inside it declines *this* check, where the same guard
     * in the rule body would decline every check after it too. The statements are already rendered at the
     * body's indentation, which a method body shares, so they move across unchanged.
     *
     * The method takes whatever locals the rule had bound and the check's statements name — the prologue's
     * work, done once and passed in rather than repeated per check. The hook node is typed, because the SDK
     * declares `NodeAnalysisContext::$node` as `readonly Node` and every check receives that; the rest are
     * `mixed`, because the transpiler tracks a local's shape well enough to render it and not well enough to
     * name a PHP type for it, and a guessed type is a `TypeError` at analysis time rather than a refusal
     * here.
     *
     * @param array<string, array<string, mixed>> $available  the locals bound at the call site
     * @param string|null                         $resultInto a local to assign the check's answer to, for a
     *                                                        rule whose control flow depends on whether the
     *                                                        check reported
     */
    private function closeCheck(int $from, string $method, array $available, ?string $resultInto = null): void
    {
        $body = '';
        foreach (array_splice($this->context->lines, $from) as $statement) {
            $body .= $this->context->backend->render($statement);
        }

        $parameters = ['NodeAnalysisContext $context'];
        $arguments = ['$context'];
        foreach ($this->checkSubjects($available) as $variable) {
            if (preg_match('/(?<![\w$])' . preg_quote($variable, '/') . '\b/', $body) !== 1) {
                continue;
            }

            // The hook node is the one parameter whose type is known without inference: the SDK declares
            // `NodeAnalysisContext::$node` as `readonly Node`, so `$node = $context->node` is a `Node` and
            // the check that receives it can say so. Everything else here is a rule's own local, whose
            // descriptor kind does not map to one PHP type, and `mixed` is the honest declaration for it.
            //
            // Fully qualified rather than imported. The plugin's `use` block is fixed for every target file,
            // so adding a line to it would rewrite all 192 emitted plugins to serve the seven that have a
            // check method.
            //
            // Not cosmetic: `mixed $node` was 162 of the 174 `mixed-argument` rows `mago analyze` reports
            // over the emitted tree, because every `Support::` call in a check takes the node as argument #2.
            $parameters[] = ($variable === '$node' ? '\\Mago\\Sdk\\Syntax\\Node ' : 'mixed ') . $variable;
            $arguments[] = $variable;
        }

        // The name comes from the helper, and a rule may ask the same helper twice about different subjects.
        // `MockMethodCallRule` does: once about the receiver's type and once about the receiver's own
        // receiver. Two entries of one name render two methods of one name, which is a redeclaration -- so
        // the second and later get an index. Caught by `php -l` rather than silently, but only after the
        // file is written.
        $name = 'check' . ucfirst((string) preg_replace('/[^A-Za-z0-9]/', '', $method));
        $taken = array_column($this->context->checks, 'name');
        if (in_array($name, $taken, true)) {
            $suffix = 2;
            while (in_array($name . $suffix, $taken, true)) {
                ++$suffix;
            }

            $name .= $suffix;
        }

        // A check whose answer the rule reads becomes a predicate: it returns whether it reported, and the
        // rule's own `if ($error !== null) { .. continue; }` becomes a guard over that. The bails inside it
        // are already rendered, so they are rewritten here rather than created differently -- sound because
        // a generated check body holds no closure, which is asserted rather than assumed.
        $returns = 'void';
        if ($resultInto !== null) {
            if (str_contains($body, 'function (') || str_contains($body, 'fn (')) {
                throw new Refusal(
                    'a check whose answer the rule reads, whose body holds a closure, so the exits this '
                    . "would have to rewrite cannot be told from the closure's own",
                );
            }

            $returns = 'bool';
            $body = (string) preg_replace('/^(\s*)return;$/m', '$1return false;', $body);
            $body .= str_repeat(' ', 8) . "return true;\n";
        }

        $this->context->checks[] = [
            'name' => $name,
            'signature' => implode(', ', $parameters),
            'returns' => $returns,
            'body' => $body,
        ];

        $this->context->lines[] = new Stm('check-call', [
            'name' => $name,
            'arguments' => implode(', ', $arguments),
            'into' => $resultInto ?? '',
        ], $this->context->indent);

        // Every check reports for itself, so the rule has no trailing report to make.
        $this->context->reportedInline = true;
    }

    /**
     * The variables a check method can be handed, in the order they were bound.
     *
     * The hook node first, then the rule's own locals — but only those that are a plain variable. A local
     * bound to an expression is not something a parameter can carry, and one is not needed: the check's
     * statements name the variable or they do not.
     *
     * @param array<string, array<string, mixed>> $available
     *
     * @return list<string>
     */
    private function checkSubjects(array $available): array
    {
        $subjects = ['$node'];
        foreach ($available as $local) {
            // A descriptor carries a PHP rendering only where one was needed. Absent is the same answer as
            // "not a plain variable": there is nothing a parameter could carry.
            $php = $local['php'] ?? null;
            if (is_string($php) && preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $php) === 1) {
                $subjects[] = $php;
            }
        }

        return array_values(array_unique($subjects));
    }

    private function translateErrorHelperReturn(Return_ $stmt): void
    {
        // Wrapped or bare. A helper typed `list<IdentifierRuleError>` returns the one it built inside an
        // array, and reading only the bare spelling made that look like a helper returning something else.
        $built = $stmt->expr instanceof Expr ? $this->returnedRuleError($stmt->expr) : null;
        if ($built instanceof Expr) {
            $this->takeMessage($built);
            $this->context->helperTrailingReport = true;

            return;
        }

        // A record producer's terminal statement is the record itself, or a further producer it hands off to.
        if ($this->context->recordFields !== null && $stmt->expr instanceof Array_) {
            $this->bindRecordFields($stmt->expr);

            return;
        }

        if ($this->context->recordFields !== null
            && $stmt->expr instanceof MethodCall
            && $this->isOwnMethodCall($stmt->expr)
        ) {
            $this->context->recordFields = $this->inlineRecordProducer($stmt->expr, $stmt->getStartLine());

            return;
        }

        // A producer that hands back the accumulator it folded records into. The fields are already runtime
        // locals — that is what {@see foldRecordInLoop} materialised them for — so the record passes through
        // as itself rather than being resolved to one value.
        if ($this->context->recordFields !== null
            && $stmt->expr instanceof Variable
            && is_string($stmt->expr->name)
            && ($this->context->locals[$stmt->expr->name]['kind'] ?? null) === 'record'
        ) {
            $this->context->recordFields = $this->context->locals[$stmt->expr->name]['record'] ?? [];

            return;
        }

        // A producer of one value rather than a record — `lastBareFlagIndex()` hands back an index — binds
        // under the empty key, which {@see inlineValueProducer} unwraps. Same machinery either way: the guards
        // are the rule's guards and the terminal return is a transpile-time binding.
        if ($this->context->recordFields !== null && $stmt->expr instanceof Expr && ! $this->isNullConstant($stmt->expr)) {
            $this->context->recordFields = ['' => $this->recordField($this->resolve($stmt->expr, $stmt->getStartLine()))];

            return;
        }

        // A trailing `return null` is "no finding". When guards have already collected the conditions
        // under which the helper *does* report, it is the fall-through of those, and emitting a bail
        // here would put an unconditional exit in front of the report.
        //
        // `return []` says the same thing in a helper typed `list<IdentifierRuleError>`, which is the
        // spelling PHPStan's own signature forces. Reading only `null` made the empty list look like a
        // helper returning something else.
        if (! $this->isReturnNull([$stmt]) && ! $this->isReturnEmptyArray([$stmt])) {
            throw new Refusal('an error helper returns something other than null or a built rule error', $stmt->getStartLine());
        }

        // Inside a loop it is not a fall-through at all: a method's last statement cannot be in a loop body,
        // so a `return []` there is a real exit and the bail has to be emitted. `PhpUpgradeImplements-
        // MinPhpVersionInterfaceRule` is the shape — `foreach (..) { ..guards..; return []; }` means "one of
        // them matched, so there is nothing to report" — and without this the loop body ended up empty and
        // the rule reported every class the loop existed to let through.
        // Both clauses are about where the fall-through goes, and inside a check method it goes to the tail
        // {@see closeCheck()} writes -- `return false;` for a check that answers, nothing for one that does
        // not. So neither reason to bail applies there, and emitting one puts an unconditional exit in front
        // of the report the check appends. That is how both of `MockMethodCallRule`'s checks came to answer
        // "did not report" on every path: it emitted, it parsed, every helper existed, and only reading the
        // plugin showed it was silent forever.
        if ($this->context->inCheckBody) {
            return;
        }

        if ($this->context->reportConditions === [] || $this->context->loopDepth > 0) {
            $this->context->lines[] = new Stm('bail', [], $this->context->indent);
        }
    }

    /**
     * Hand one check to a whole-project pass, when its question is one no node hook can answer.
     *
     * The check is not translated: {@see Vocabulary::CROSS_FILE_CHECKS} names the pass that answers it, the
     * same way {@see Vocabulary::AGGREGATES} names the metric a collector contributes to. Everything the
     * rule's own source *can* supply still comes from it — the argument expressions are resolved by the
     * ordinary resolver, and the identifier is read out of the class that builds the finding.
     *
     * Only on the PHP target. The Rust targets have no equivalent pass, and falling through leaves them with
     * the refusal that names the real obstacle rather than a silently missing check.
     *
     * @param array<Arg> $args
     *
     * @return bool whether the check was taken, so the caller emits nothing for it
     */
    private function takeCrossFileCheck(string $method, array $args, int $line): bool
    {
        if (Transpiler::$target !== 'php' || ! $this->context->currentClass instanceof ClassLike) {
            return false;
        }

        $declaring = $this->declaringOf($method);
        if ($declaring === null) {
            return false;
        }

        $entry = Vocabulary::CROSS_FILE_CHECKS[$this->fullyQualified($declaring) . '::' . $method] ?? null;
        if ($entry === null) {
            return false;
        }

        $identifier = $this->reportedIdentifierIn($declaring['class'], $line);
        $arguments = ['$context'];
        foreach ($entry['arguments'] as $position) {
            $argument = $args[$position] ?? null;
            if (! $argument instanceof Arg) {
                throw new Refusal("{$method}() has no argument {$position} for its whole-project pass", $line);
            }

            $arguments[] = $this->operand($this->resolve($argument->value, $line));
        }

        $arguments[] = $this->context->backend->bytes($identifier);
        $this->context->afterChecks[] = $entry['pass'] . '(' . implode(', ', $arguments) . ')';
        $this->context->identifiers[] = $identifier;

        return true;
    }

    /**
     * Emit a collaborator call that reports for itself, where the rule hands it the whole decision.
     *
     * `Vocabulary::COLLABORATOR_CALLS` marks such an entry `reports`: the collaborator decides *and* builds
     * the findings, so there is no message to take and no question to turn into a guard. The call is emitted
     * where the rule made it, with every guard above it already translated from the rule's own source — which
     * is what keeps the rule's own reading of "whose docblock, and for which classes" rather than moving it
     * into the pass.
     *
     * The Rust targets fall through: `resolveCollaboratorCall()` answers null for them, so they keep the
     * refusal that names the real obstacle instead of quietly losing the check.
     *
     * @return bool whether the pass was emitted, so the caller stops here
     */
    private function takeReportingPass(MethodCall $call): bool
    {
        $pass = $this->resolveCollaboratorCall($call, $call->getStartLine());
        if (($pass['kind'] ?? null) !== 'reports' || ! is_string($pass['php'] ?? null)) {
            return false;
        }

        $this->context->lines[] = new Stm('pass-call', ['call' => $pass['php']], $this->context->indent);
        $this->context->reportedInline = true;
        $this->context->reportsThroughPass = true;

        return true;
    }

    /**
     * The fully qualified name of a class-like the hierarchy resolved a method to.
     *
     * This transpiler does not run php-parser's `NameResolver`, so a `ClassLike` node carries no
     * `namespacedName`; the namespace travels alongside it instead, read from the file that declared it. A
     * table keyed on the qualified name cannot be matched by a same-named class in another package, which a
     * short name plus a path check only made unlikely.
     *
     * @param Declaration $declaring
     */
    private function fullyQualified(array $declaring): string
    {
        $name = (string) $declaring['class']->name;
        $namespace = $declaring['namespace'];

        return $namespace === null ? $name : $namespace . '\\' . $name;
    }

    /**
     * `array_map(<a case fold>, <a name list>)`, or null when it is some other map.
     *
     * Only a case fold, and only over a list of names. `array_map()` in general is a value this has no
     * rendering for, and answering the general shape would mean carrying a closure into the plugin.
     *
     * @param array<Arg> $args
     * @return Descriptor|null
     */
    private function caseFoldedNameList(array $args, int $line): ?array
    {
        $callback = $args[0]->value;
        if (! $callback instanceof ArrowFunction || count($callback->params) !== 1) {
            return null;
        }

        $parameter = $callback->params[0]->var;
        $body = $callback->expr;
        if (! $parameter instanceof Variable
            || ! is_string($parameter->name)
            || ! $body instanceof FuncCall
            || ! $body->name instanceof Name
            || $body->name->toString() !== 'strtolower'
            || count($body->getArgs()) !== 1
        ) {
            return null;
        }

        $argument = $body->getArgs()[0]->value;
        if (! $argument instanceof Variable || $argument->name !== $parameter->name) {
            return null;
        }

        $of = $this->resolve($args[1]->value, $line);
        if (! in_array($of['kind'], ['list', 'class-names'], true)) {
            throw new Refusal("a case fold over a {$of['kind']}", $line);
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a case fold over a list, which only the PHP target carries', $line);
        }

        return [
            'rust' => self::PHP_ONLY,
            'kind' => $of['kind'],
            'php' => $this->context->backend->call('lowered_names', [$this->operand($of)]),
        ];
    }

    /**
     * The single identifier a class builds its findings under.
     *
     * Read rather than tabulated, so an upstream rename flows through instead of being carried in this
     * repository. More than one means the class reports several different things and nothing here says which
     * this check is, so it is refused rather than guessed.
     */
    private function reportedIdentifierIn(ClassLike $class, int $line): string
    {
        $found = $this->reportedIdentifiersIn($class);
        if (count($found) !== 1) {
            throw new Refusal(sprintf(
                'the class behind this check reports under %d identifiers, so which one it uses is not readable',
                count($found),
            ), $line);
        }

        return $found[0];
    }

    /**
     * A loop over a tag list whose whole body hands each tag to a pass, which the pass does for itself.
     *
     * The third way a `reports` collaborator is reached, after a bare `return` and an assignment. Here the
     * rule accumulates: `$errors = array_merge($errors, $this->helper->m($node, $tag, ..));` once per tag.
     * The pass reproduces the collaborator over *every* tag on the declaration, so the loop has nothing left
     * to iterate and collapses to one call — the same collapse
     * {@see translateForeach()} already performs for a collected-data outer loop.
     *
     * **Guarded to exactly that shape, because collapsing a loop is not translating one.** The body must be
     * one statement, that statement must be the accumulator merge, and the merge's second argument must be
     * the pass. Anything else in the body would be dropped silently, which is the failure this refuses
     * instead: a loop that also guarded, or counted, or reported something else would come out as a plugin
     * doing less than the rule with nothing to show it.
     *
     * The equivalence it rests on is that the pass sees the same tags the loop would. That cannot be read
     * off either source, so the example pair and the fires gate are what establish it.
     *
     * @return bool whether the loop was taken, so the caller stops
     */
    private function collapsesATagLoop(Foreach_ $stmt): bool
    {
        if (count($stmt->stmts) !== 1) {
            return false;
        }

        $only = $stmt->stmts[0];
        if (! $only instanceof Expression || ! $only->expr instanceof Assign) {
            return false;
        }

        $assign = $only->expr;
        $merge = $assign->expr;
        if (! $assign->var instanceof Variable
            || ! is_string($assign->var->name)
            || ! $merge instanceof FuncCall
            || ! $merge->name instanceof Name
            || $merge->name->toString() !== 'array_merge'
        ) {
            return false;
        }

        $into = $assign->var->name;
        $merged = $merge->getArgs();
        $accumulator = $merged[0]->value ?? null;
        $addition = $merged[1]->value ?? null;
        if (count($merged) !== 2
            || ! $accumulator instanceof Variable
            || $accumulator->name !== $into
            || ! $addition instanceof MethodCall
        ) {
            return false;
        }

        $pass = $this->resolveCollaboratorCall($addition, $stmt->getStartLine());
        if (($pass['kind'] ?? null) !== 'reports' || ! is_string($pass['php'] ?? null)) {
            return false;
        }

        // The loop variable has to be what the pass is handed, or the pass is reporting about something the
        // loop was not iterating.
        $iterated = $stmt->valueVar;
        if (! $iterated instanceof Variable || ! is_string($iterated->name)) {
            return false;
        }

        $handed = false;
        foreach ($addition->getArgs() as $argument) {
            if ($argument->value instanceof Variable && $argument->value->name === $iterated->name) {
                $handed = true;
            }
        }

        if (! $handed) {
            return false;
        }

        $this->context->lines[] = new Stm('pass-call', ['call' => $pass['php']], $this->context->indent);
        $this->context->passReported[$into] = true;
        $this->context->reportedInline = true;
        $this->context->reportsThroughPass = true;

        return true;
    }

    /**
     * `[$a, $b] = $this->helper->m($docblock);` where the helper answers one tag list per position.
     *
     * The tuple never materialises, and that is the point: modelled as a value it would need list locals,
     * `array_shift` and `count()` over them, none of which the vocabulary has. Each position binds to the
     * *question* instead — this declaration's values for one named tag — and every consumer of it then maps
     * to a runtime call. {@see Vocabulary::COLLABORATOR_CALLS} records mapping the question rather than the
     * collaborator as the choice to prefer, for the reason a table of collaborators drifts.
     *
     * The tag names come from {@see Vocabulary::TAG_PAIRS} and are asserted against the collaborator's own
     * source, in order: a helper that stopped reading `@coversDefaultClass`, or read a third tag, refuses
     * here rather than binding a position to a tag it no longer answers.
     *
     * @return bool whether the pair was bound, so the caller stops
     */
    private function bindsATagPair(Assign $assign, int $line): bool
    {
        $targets = $assign->var instanceof List_ ? $assign->var->items : null;
        if ($targets === null || ! $assign->expr instanceof MethodCall) {
            return false;
        }

        $method = $this->memberName($assign->expr->name, $line);
        $declaring = $this->collaboratorClass($assign->expr->var, $line)
            ?? ($this->isThis($assign->expr->var) ? $this->declaringOf($method) : null);
        if ($declaring === null) {
            return false;
        }

        $tags = Vocabulary::TAG_PAIRS[$this->fullyQualified($declaring) . '::' . $method] ?? null;
        if ($tags === null) {
            return false;
        }

        if (count($targets) !== count($tags)) {
            throw new Refusal(sprintf(
                '%s() answers %d tag lists and this destructures %d positions',
                $method,
                count($tags),
                count($targets),
            ), $line);
        }

        $this->assertTagsRead($declaring['class'], $tags, $method, $line);

        foreach ($tags as $position => $tag) {
            $target = $targets[$position];
            // A skipped position is legitimate -- `[, $second] = ..` -- and binds nothing.
            if ($target === null) {
                continue;
            }

            if (! $target->value instanceof Variable || ! is_string($target->value->name)) {
                throw new Refusal('a destructured position that is not a simple local', $line);
            }

            $this->context->locals[$target->value->name] = [
                'rust' => self::PHP_ONLY,
                'kind' => 'doc-tags',
                'tag' => $tag,
            ];
        }

        return true;
    }

    /**
     * That the collaborator really does read these tags, in this order.
     *
     * The drift guard the tag names need, in the same spirit as the identifier assertion below: a name in a
     * table is a claim about a package, and a claim about a package has to be checked on every run or it is
     * a figure that goes stale silently. Read from the source rather than trusted.
     *
     * @param list<string> $tags
     */
    private function assertTagsRead(ClassLike $class, array $tags, string $method, int $line): void
    {
        $read = [];
        foreach ((new NodeFinder())->findInstanceOf([$class], MethodCall::class) as $call) {
            if ($this->memberName($call->name, $call->getStartLine()) !== 'getTagsByName') {
                continue;
            }

            $argument = $call->getArgs()[0] ?? null;
            if ($argument instanceof Arg && $argument->value instanceof String_) {
                $read[] = ltrim($argument->value->value, '@');
            }
        }

        if ($read !== $tags) {
            throw new Refusal(sprintf(
                '%s() reads the tags [%s] and this expects [%s], so a destructured position would bind to a '
                . 'tag the collaborator does not answer',
                $method,
                implode(', ', $read),
                implode(', ', $tags),
            ), $line);
        }
    }

    /**
     * The identifiers a runtime class declares, asserted against what the collaborator's source says.
     *
     * The whole point of the `declared` form. A runtime reproduction chooses its identifier per finding, so
     * it has to hold the set — and holding it is exactly what {@see Vocabulary::COLLABORATOR_CALLS} says
     * drifts silently. So it is checked against the source on every run, and a mismatch refuses rather than
     * emitting: an identifier renamed upstream shows up as this refusal, not as a plugin nobody can
     * `ignoreErrors` by name.
     *
     * @return list<string>
     */
    private function declaredIdentifiersMatching(string $helper, ClassLike $class, int $line): array
    {
        $runtimeClass = 'Sandermuller\\PhpstanToMago\\Runtime\\' . explode('::', $helper)[0];
        /** @var list<string> $declared */
        $declared = defined($runtimeClass . '::IDENTIFIERS') ? constant($runtimeClass . '::IDENTIFIERS') : [];
        sort($declared);

        $read = $this->reportedIdentifiersIn($class);
        if ($declared !== $read) {
            throw new Refusal(sprintf(
                '%s declares [%s] and the collaborator reports under [%s], so the pass would report under a '
                . 'name the package does not use',
                $runtimeClass,
                implode(', ', $declared),
                implode(', ', $read),
            ), $line);
        }

        return $declared;
    }

    /**
     * Every identifier a class can build a finding under, derived from its source.
     *
     * Reading rather than tabulating is the point, and the reason is beside {@see Vocabulary::COLLABORATOR_CALLS}:
     * the message and the identifier are the two things a reader checks a port against, so a table holding
     * either drifts from the package silently.
     *
     * **A `sprintf` wrapper is not a provenance.** `sprintf('phpunit.covers%s', $isMethod ? 'Method' : '')`
     * has a literal format and two literal arms, so both identifiers it can produce are in the source and
     * this expands them. Reading the call and stopping at the wrapper is the mistake this method exists to
     * avoid, and it was made here first: a whole port was written up as blocked on that one line.
     *
     * A peer session's census of phpstan-src puts the shape's constituency at 88% of 844 `->identifier()`
     * sites literal and 10.2% computed from source-visible material, of which a format string plus a ternary
     * on a local boolean is the plurality — `ContinueBreakInLoopRule`, `ConstantLooseComparisonRule` and the
     * six `*ConstantConditionRule`s among them. So this is a mechanism with a measured ceiling rather than a
     * principle with one exception, and 1.3% of those sites take the identifier from a third-party extension
     * at analysis time, which no reading and no table could reach.
     *
     * @return list<string> sorted, unique
     */
    private function reportedIdentifiersIn(ClassLike $class): array
    {
        $found = [];
        foreach ((new NodeFinder())->findInstanceOf([$class], MethodCall::class) as $call) {
            if ($this->memberName($call->name, $call->getStartLine()) !== 'identifier') {
                continue;
            }

            $argument = $call->getArgs()[0] ?? null;
            if (! $argument instanceof Arg) {
                continue;
            }

            $found = [...$found, ...$this->literalIdentifiersOf($argument->value)];
        }

        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }

    /**
     * The identifiers one `->identifier(..)` argument can evaluate to, where every part of it is a literal.
     *
     * A bare string is itself. A `sprintf` is expanded across its arguments, and a ternary contributes both
     * arms — so a format with two ternaries yields four. Anything whose material is not in the source
     * contributes nothing, which leaves the caller's count wrong rather than guessing: a site reading
     * `$restrictedUsage->identifier` takes its value from an extension the corpus does not contain.
     *
     * @return list<string>
     */
    private function literalIdentifiersOf(Expr $value): array
    {
        if ($value instanceof String_) {
            return [$value->value];
        }

        if ($value instanceof Ternary) {
            return [
                ...($value->if instanceof Expr ? $this->literalIdentifiersOf($value->if) : []),
                ...$this->literalIdentifiersOf($value->else),
            ];
        }

        if (! $value instanceof FuncCall
            || ! $value->name instanceof Name
            || $value->name->toString() !== 'sprintf'
        ) {
            return [];
        }

        $arguments = $value->getArgs();
        $format = $arguments[0]->value ?? null;
        if (! $format instanceof String_) {
            return [];
        }

        $expanded = [$format->value];
        foreach (array_slice($arguments, 1) as $argument) {
            $candidates = $this->literalIdentifiersOf($argument->value);
            if ($candidates === []) {
                return [];
            }

            $next = [];
            foreach ($expanded as $partial) {
                foreach ($candidates as $candidate) {
                    // One placeholder at a time, so a format with two of them consumes its arguments in
                    // order rather than filling both from the first.
                    $next[] = preg_replace('/%s/', str_replace('$', '\\$', $candidate), $partial, 1) ?? $partial;
                }
            }

            $expanded = $next;
        }

        return $expanded;
    }

    /**
     * Inline a helper whose return value *is* the finding, in statement position.
     *
     * The dominant shape in a real rule package. The rule is a shim:
     *
     *     $error = $this->funcDebugError($node->name->name, $scope);
     *     return $error instanceof IdentifierRuleError ? [$error] : [];
     *
     * and the helper decides *and* builds the message, returning `?RuleError`. This differs from
     * {@see inlineOwnHelper} in what it produces: that one yields a single expression for use inside a
     * condition, which cannot express a helper that reports. Here the helper's guards become the rule's
     * guards and its returned error becomes the rule's message, which is the emitted shape already — a
     * chain of guards followed by one report.
     *
     * The forwarding `return $error instanceof ... ? [$error] : []` needs no translation: by the time it
     * is reached every guard has been emitted and the message taken.
     *
     * @param array<Arg> $args
     */
    private function inlineErrorHelper(string $method, array $args, int $line, ?Expr $target = null, ?string $branchGuard = null): void
    {
        // A check whose answer the rule *acts on* is a predicate, not bookkeeping. `MockMethodCallRule` asks
        // its check once per constant string and writes `if ($error !== null) { $errors[] = $error;
        // continue; }` -- the `continue` skips the rule's second check for that string, and dropping it
        // would let the port report twice where PHPStan reports once. So the check returns whether it
        // reported and the rule's own test becomes a guard over that, which is the original's cardinality by
        // construction rather than by an argument about when the two checks can both fire.
        //
        // Only in check mode: outside it there is no method to return from, and only for an assignment,
        // which is what leaves every check the corpus emits today in statement position and unchanged.
        $resultInto = null;
        if ($this->context->checkMode
            && $this->context->inlineDepth === 0
            && $target instanceof Variable
            && is_string($target->name)
            && isset($this->context->checksWhoseAnswerIsRead[$target->name])
        ) {
            $resultInto = '$' . Emitter::snake($target->name) . '_reported';
        }

        // Remembered so the bookkeeping the original does with the returned error can be dropped: by the time
        // this returns, whatever the helper decided has already been reported. Not for a check carrying its
        // answer back -- there the name is a value the rule reads, and dropping its reads drops the control
        // flow with them.
        if ($resultInto === null && $target instanceof Variable && is_string($target->name)) {
            $this->context->reportedErrors[$target->name] = true;
        }

        if ($this->takeCrossFileCheck($method, $args, $line)) {
            if ($branchGuard !== null) {
                throw new Refusal(
                    "{$method}() is a cross-file check reached from a branch, so the branch's own condition "
                    . 'would have nowhere to go: a cross-file check runs after every file and the condition '
                    . 'names the node this one fired for',
                    $line,
                );
            }

            return;
        }

        $checkStart = $this->openCheck($line);
        $savedInCheckBody = $this->context->inCheckBody;
        $this->context->inCheckBody = $checkStart !== null;

        // A branch delegating its whole case: the condition that says which case this is becomes the check's
        // first guard. Pushed after `openCheck` so it lands inside the check method rather than in the rule
        // body, which is what makes `return []` in the helper decline this branch rather than the whole node.
        if ($branchGuard !== null) {
            $this->context->lines[] = new Stm('guard', [
                'condition' => $branchGuard,
                'exit' => $this->context->backend->bail(),
            ], $this->context->indent);
        }

        $declaring = $this->context->currentClass instanceof ClassLike
            ? $this->declaringOf($method)
            : null;

        if ($declaring === null) {
            throw new Refusal("no method {$method}() on the rule, its traits or its parents", $line);
        }

        $helper = $this->findMethod($declaring['class'], $method);

        // Snapshotted before the two steps below, not after. Both bind names into the caller's scope so the
        // inner call's arguments can resolve — a shim's parameters, a consumer's record — and taking the copy
        // afterwards would restore the polluted scope, leaving `$reflectionProvider` and `$site` visible to
        // whatever the rule does next.
        $savedLocals = $this->context->locals;
        $savedLiterals = $this->context->literals;
        $savedCaches = $this->context->caches;

        // A shim forwards and nothing else: `return $this->other(..);`. Following it is what lets the check
        // below see the builder two levels down instead of refusing the shim for not being one. Followed one
        // step at a time and bounded by the same depth limit as any other inlining, so a cycle cannot run
        // away.
        $forwarded = $this->forwardedHelper($helper, $method, $args, $line);
        if ($forwarded !== null) {
            [$method, $args, $declaring, $helper] = $forwarded;
        }

        // A consumer that reads a field out of a produced record is followed the same way a shim is, so the
        // producer's guards land in the rule and the builder it reaches is what gets inlined below.
        $consumed = $this->recordConsumer($helper, $args, $line);
        if ($consumed !== null) {
            [$method, $args, $declaring, $helper] = $consumed;
        }

        if (! $this->buildsRuleError($helper)) {
            // Not every assigned helper builds a finding. A classifier hands back *which* case matched, and
            // the rule then puts that string in its message and its report code. That is a value, not a
            // report, so it binds a local instead of emitting guards.
            // Where the emitted statements stood before any attempt below. `inlineValueProducer` inlines the
            // producer to find out whether it hands back one value, and a producer that does not leaves its
            // statements behind — harmless while the next step was a refusal, and a duplicated loop now that
            // it is a second inline.
            $emittedBefore = count($this->context->lines);

            $classified = $target instanceof Variable && is_string($target->name)
                ? $this->classifierExpression($helper, $args, $method, $declaring, $line)
                : null;

            // A helper that guards and then hands back one value — an index, not a case name — binds the same
            // way, except that its guards land in the rule rather than folding into one expression.
            if ($classified === null && $target instanceof Variable && is_string($target->name)) {
                $produced = $this->inlineValueProducer($helper, $declaring, $method, $args, $line);
                if ($produced !== null) {
                    // The caller's scope, plus the one binding this produced. Anything a shim or a consumer
                    // bound on the way in has served its purpose and must not outlive the inline.
                    $this->context->locals = $savedLocals;
                    $this->context->literals = $savedLiterals;
                    $this->context->caches = $savedCaches;
                    $this->context->locals[$target->name] = $produced;

                    return;
                }
            }

            if ($classified !== null && $target instanceof Variable && is_string($target->name)) {
                // Bound as a nullable string. The rule's own `=== null` guard then bails, and the value goes
                // into the message and the report code, which is what the original does with it.
                $local = Emitter::snake($target->name);
                $this->declareLocal($local, $classified, $line);
                $this->context->locals = $savedLocals;
                $this->context->literals = $savedLiterals;
                $this->context->caches = $savedCaches;
                $this->context->locals[$target->name] = [
                    'rust' => $local,
                    'kind' => 'bytes',
                    'php' => '$' . $local,
                ];

                return;
            }

            // A record producer assigned inside a loop is the accumulator fold, and it is not a gap in this
            // path — it is the same escape `$anchorNeedsLoop` guards. A record's fields are expressions over
            // the item the emitted `foreach` binds, so a fold that assigns one to a name declared before the
            // loop and reads it after would name a variable that is out of scope there.
            //
            // `hihaho/phpstan-rules` v3.15.2 introduced the shape in `agreedFlagSite()`, and the refusal used
            // to read "is assigned but does not build a rule error", which describes this path's expectations
            // rather than the rule's obstacle.
            if ($this->context->inLoop && $target instanceof Variable && is_string($target->name)) {
                // Materialised into runtime locals rather than folded, which is what lets it leave the loop.
                array_splice($this->context->lines, $emittedBefore);
                $folded = $this->foldRecordInLoop($helper, $declaring, $method, $args, $target->name, $line);
                if ($folded !== null) {
                    $this->context->locals = $savedLocals;
                    $this->context->literals = $savedLiterals;
                    $this->context->caches = $savedCaches;
                    $this->context->locals[$target->name] = $folded;

                    return;
                }

                throw new Refusal(
                    "{$method}() is assigned inside a loop and hands back a record this cannot materialise, "
                    . 'whose fields are expressions over the item the emitted foreach binds, so folding it '
                    . 'into a name declared before the loop would read that item after it is out of scope',
                    $line,
                );
            }

            // A record producer assigned outside a loop binds the record and emits its guards, the same way
            // a consumer reached through `recordConsumer()` does. The difference is only that the rule named
            // the record rather than passing it straight into the builder.
            if ($target instanceof Variable && is_string($target->name)) {
                array_splice($this->context->lines, $emittedBefore);
                $fields = $this->inlineProducer($helper, $declaring, $method, $args, $line);
                if ($fields !== [] && ! array_key_exists('', $fields)) {
                    $this->context->locals = $savedLocals;
                    $this->context->literals = $savedLiterals;
                    $this->context->caches = $savedCaches;
                    $this->context->locals[$target->name] = [
                        'rust' => self::PHP_ONLY,
                        'kind' => 'record',
                        'record' => $fields,
                    ];

                    return;
                }
            }

            throw new Refusal("{$method}() is assigned but does not build a rule error", $line);
        }

        $savedConstants = $this->context->constants;
        $savedInts = $this->context->intConstants;
        $savedArrayConstants = $this->context->arrayConstants;
        $savedClass = $this->context->currentClass;
        $savedUses = $this->context->useMap;
        $savedInHelper = $this->context->inErrorHelper;
        $savedMethod = $this->context->currentMethod;
        $savedConditions = $this->context->reportConditions;
        $savedTrailing = $this->context->helperTrailingReport;

        $this->context->locals = $this->bindParameters($helper, $args, $method, $line);
        $this->context->constants = [];
        $this->context->intConstants = [];
        $this->context->arrayConstants = [];
        $this->context->currentClass = $declaring['class'];
        $this->context->useMap = $declaring['uses'];
        $this->context->inErrorHelper = true;
        $this->context->currentMethod = $helper;
        $this->context->reportConditions = [];
        $this->context->helperTrailingReport = false;
        $this->collectConstants($declaring['class']);
        $this->enterInline($method, 'inlining', $line);

        try {
            $statements = array_values($helper->stmts ?? []);
            foreach ($statements as $index => $statement) {
                // Everything after this statement is "no finding", so this statement is the helper's answer.
                $rest = array_slice($statements, $index + 1);
                $this->context->atHelperTail = ($rest !== [] || $index === count($statements) - 1) && array_all($rest, fn (Stmt $later): bool => $this->isReturnNull([$later]) || $this->isReturnEmptyArray([$later]));
                $this->translateStatement($statement);
            }

            $this->context->atHelperTail = false;

            // The caller's locals, not the helper's: the parameters a check method needs are the ones the
            // rule had bound before it asked, and `$this->context->locals` here is the helper's own scope.
            $this->finishCheck($checkStart, $method, $savedLocals, $resultInto);

            // Whatever this helper took has now been emitted, or handed to the rule's trailing report. A rule
            // that asks several helpers in one pass is free to take a different message from the next one.
            $this->context->reportTaken = true;
        } finally {
            $this->leaveInline();
            $this->context->reportConditions = $savedConditions;
            $this->context->helperTrailingReport = $savedTrailing;
            $this->context->inErrorHelper = $savedInHelper;
            $this->context->currentMethod = $savedMethod;
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
            $this->context->constants = $savedConstants;
            $this->context->intConstants = $savedInts;
            $this->context->arrayConstants = $savedArrayConstants;
            $this->context->currentClass = $savedClass;
            $this->context->useMap = $savedUses;
            $this->context->inCheckBody = $savedInCheckBody;
        }

        // Bound after the scope is restored, because this name belongs to the *rule* rather than to the
        // helper that was just inlined. `check-result` is a boolean the emitted check handed back, and the
        // only questions the vocabulary answers about it are the ones the rule asks: whether the check
        // reported, and whether it did not.
        if ($resultInto !== null && $target instanceof Variable && is_string($target->name)) {
            $this->context->locals[$target->name] = [
                'rust' => self::PHP_ONLY,
                'kind' => 'check-result',
                'php' => $resultInto,
                'local' => true,
            ];
        }
    }

    /**
     * A consumer that reads one field out of a produced record, or null when the helper is not one.
     *
     * The shape `hihaho/phpstan-rules` factors its detection into, so that one implementation drives both an
     * error rule and a manifest collector:
     *
     * ```php
     * return $this->flagErrorFromSite($this->flagSiteForNew($node, $scope, ...));
     * // and
     * private function flagErrorFromSite(?array $site): ?IdentifierRuleError
     * {
     *     return $site === null ? null : $this->flagError($site['paramName']);
     * }
     * ```
     *
     * Nothing here is a runtime array. `$site === null` means "some guard in the producer failed", which is
     * exactly the bail the producer's own `return null` statements already emit, and the consumer reads one
     * key. So the producer is inlined for its guards, its record becomes transpile-time bindings, and what
     * comes back is the *builder* call to carry on with — `flagError($site['paramName'])`, whose argument now
     * resolves to a binding.
     *
     * @param array<Arg> $args
     *
     * @return array{string, array<Arg>, Declaration, ClassMethod}|null
     */
    private function recordConsumer(ClassMethod $helper, array $args, int $line): ?array
    {
        $args = array_values($args);
        if (count($helper->params) !== 1 || count($args) !== 1) {
            return null;
        }

        $parameter = $helper->params[0]->var;
        $producer = $args[0]->value;
        if (! $parameter instanceof Variable
            || ! is_string($parameter->name)
            || ! $producer instanceof MethodCall
            || ! $this->isOwnMethodCall($producer)
        ) {
            return null;
        }

        $statements = $helper->stmts ?? [];
        if (count($statements) !== 1) {
            return null;
        }

        $only = $statements[0];
        if (! $only instanceof Return_ || ! $only->expr instanceof Ternary) {
            return null;
        }

        $builderCall = $this->nullGuardedBranch($only->expr, $parameter->name);
        if (! $builderCall instanceof MethodCall || ! $this->isOwnMethodCall($builderCall)) {
            return null;
        }

        $builder = $this->memberName($builderCall->name, $line);
        $declaring = $this->context->currentClass instanceof ClassLike
            ? $this->declaringOf($builder)
            : null;
        if ($declaring === null) {
            return null;
        }

        $fields = $this->inlineRecordProducer($producer, $line);
        $this->context->locals[$parameter->name] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'record',
            'record' => $fields,
        ];

        // `$site === null ? null : $this->build($site['x'])` drops its null branch when the record is a map
        // of expressions: those navigate to something wherever they are read, so the branch cannot be taken.
        // A materialised record is the other case. Its locals are declared null before the loop that fills
        // them, so a receiver whose classes none declare the method leaves every field null — and dropping
        // the branch there would report with a null field where the original reports nothing.
        if ($this->isMaterialisedRecord($fields)) {
            $this->context->lines[] = new Stm('guard', [
                'condition' => $this->materialisedWitness($fields, $line) . ' === null',
                'exit' => $this->context->backend->bail(),
            ], $this->context->indent);
        }

        return [$builder, $builderCall->getArgs(), $declaring, $this->findMethod($declaring['class'], $builder)];
    }

    /**
     * The non-null branch of `<param> === null ? null : <call>`, or null when the ternary is not that.
     *
     * Written either way round in real code, so both are read: `=== null ? null : <call>` and
     * `!== null ? <call> : null`. Anything else is not a null guard and is refused by returning null, which
     * leaves the caller to name the construct.
     */
    private function nullGuardedBranch(Ternary $ternary, string $parameter): ?MethodCall
    {
        $condition = $ternary->cond;
        if ((! $condition instanceof Identical && ! $condition instanceof NotIdentical) || ! $ternary->if instanceof Expr) {
            return null;
        }

        $reads = ($condition->left instanceof Variable && $condition->left->name === $parameter && $this->isNullConstant($condition->right))
            || ($condition->right instanceof Variable && $condition->right->name === $parameter && $this->isNullConstant($condition->left));
        if (! $reads) {
            return null;
        }

        // `=== null` puts the bail first; `!== null` puts the build first.
        [$bail, $build] = $condition instanceof Identical
            ? [$ternary->if, $ternary->else]
            : [$ternary->else, $ternary->if];

        if (! $this->isNullConstant($bail) || ! $build instanceof MethodCall) {
            return null;
        }

        return $build;
    }

    private function isNullConstant(?Expr $expr): bool
    {
        return $expr instanceof ConstFetch && strtolower($expr->name->toString()) === 'null';
    }

    /**
     * Inlines a producer for its guards and returns the record it hands back, as transpile-time bindings.
     *
     * Everything the producer does before its record is a guard the rule needs — resolve the written class
     * name, ask whether it is known, ask whether the position is a parameter at all — and every `return null`
     * inside it is the same bail a rule's `return []` is. So the body translates with the ordinary error-helper
     * machinery, and only the terminal `return [...]` is new: each key binds to whatever its value resolves to.
     *
     * A producer that hands off to a further producer is followed, which is what `flagSiteForNew` does with
     * `flagRecord`.
     *
     * @return RecordFields
     */
    private function inlineRecordProducer(MethodCall $call, int $line): array
    {
        $name = $this->memberName($call->name, $line);
        $declaring = $this->context->currentClass instanceof ClassLike
            ? $this->declaringOf($name)
            : null;
        if ($declaring === null) {
            throw new Refusal("no method {$name}() on the rule, its traits or its parents", $line);
        }

        return $this->inlineProducer($this->findMethod($declaring['class'], $name), $declaring, $name, $call->getArgs(), $line);
    }

    /**
     * A helper that guards and then hands back one value, as a descriptor, or null when it is not one.
     *
     * `lastBareFlagIndex()` is the shape: three guards, then `return count($args) - 1`. It builds no finding,
     * so the error-helper path refuses it, and it returns an index rather than a case name, so the classifier
     * path does not fit either. What it *is* is a producer of one value — the same thing a record producer is,
     * with one field instead of several — so it shares the machinery and unwraps the reserved empty key.
     *
     * @param array<Arg> $args
     * @param Declaration $declaring
     *
     * @return RecordField|null
     */
    private function inlineValueProducer(ClassMethod $helper, array $declaring, string $name, array $args, int $line): ?array
    {
        if ($this->buildsRuleError($helper)) {
            return null;
        }

        // The last segment of a qualified name, which rule packages write out by hand rather than reach for a
        // helper. Recognised as a whole: `strrpos`/`substr` in general are not in the vocabulary, and this shape
        // is the only use the corpus makes of them.
        $segment = $this->lastNameSegmentHelper($helper, $args, $line);
        if ($segment !== null) {
            return $segment;
        }

        // A `while` walking a receiver chain for a named call, which a runtime primitive answers directly.
        $chained = $this->receiverChainSearchHelper($helper, $args, $line);
        if ($chained !== null) {
            return $chained;
        }

        // The values a list holds more than once, which rule packages count out by hand.
        $repeated = $this->repeatedValuesHelper($helper, $args, $line);
        if ($repeated !== null) {
            return $repeated;
        }

        // A helper that only picks between written words folds to an expression, with no statements emitted.
        // Tried before the statement-walking path because that path translates a `return 'public';` as a
        // rule-body guard and refuses; this shape is recognisable up front, so there is nothing to undo.
        $chosen = $this->translateMethodAsChoice($helper, $args, $name, $line);
        if ($chosen !== null) {
            return $chosen;
        }

        $produced = $this->inlineProducer($helper, $declaring, $name, $args, $line);

        return $produced[''] ?? null;
    }

    /**
     * @param array<Arg> $args
     * @param Declaration $declaring
     *
     * @return RecordFields
     */
    private function inlineProducer(
        ClassMethod $helper,
        array $declaring,
        string $name,
        array $args,
        int $line,
        bool $declineOnNull = false,
    ): array {
        $savedLocals = $this->context->locals;

        $savedLiterals = $this->context->literals;

        $savedCaches = $this->context->caches;
        $savedConstants = $this->context->constants;
        $savedInts = $this->context->intConstants;
        $savedArrayConstants = $this->context->arrayConstants;
        $savedClass = $this->context->currentClass;
        $savedUses = $this->context->useMap;
        $savedInHelper = $this->context->inErrorHelper;
        $savedFields = $this->context->recordFields;
        $savedMethod = $this->context->currentMethod;
        $savedFloor = $this->context->helperLoopFloor;
        // Any loop already open belongs to the caller, so a `return null` inside this helper ends the caller's
        // iteration. A loop the helper opens raises the depth past this floor, and leaving that one has to
        // leave the helper instead.
        // Below every depth when the caller turns a null record into a decline, so the producer's own
        // `return null` renders as the rule's bail rather than as the end of the caller's iteration. See
        // {@see nullRecordDeclines} for why that is read from the caller rather than assumed.
        $this->context->helperLoopFloor = $declineOnNull ? -1 : $this->context->loopDepth;

        $this->context->locals = $this->bindParameters($helper, $args, $name, $line);
        $this->context->constants = [];
        $this->context->intConstants = [];
        $this->context->arrayConstants = [];
        $this->context->currentClass = $declaring['class'];
        $this->context->useMap = $declaring['uses'];
        $this->context->inErrorHelper = true;
        $this->context->recordFields = [];
        // The body being walked, so a lookahead inside it asks about this helper rather than about whatever
        // called it. `inlineErrorHelper` already scopes this the same way.
        $this->context->currentMethod = $helper;
        $this->collectConstants($declaring['class']);
        $this->enterInline($name, 'inlining the producer', $line);

        try {
            // A cache around a pure question is invisible to the answer, and the declaration that opens one is
            // not a statement this can translate. Recognised before the walk rather than skipped inside it,
            // because `static $cache` on its own says nothing about whether dropping the cache is sound.
            $memoised = $this->memoisedExpression($helper);
            if ($memoised instanceof Expr) {
                $fields = ['' => $this->recordField($this->resolve($memoised, $line))];
            } else {
                foreach ($helper->stmts ?? [] as $statement) {
                    $this->translateStatement($statement);
                }

                $fields = $this->context->recordFields ?? [];
            }
        } finally {
            $this->leaveInline();
            $this->context->helperLoopFloor = $savedFloor;
            $this->context->recordFields = $savedFields;
            $this->context->currentMethod = $savedMethod;
            $this->context->inErrorHelper = $savedInHelper;
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
            $this->context->constants = $savedConstants;
            $this->context->intConstants = $savedInts;
            $this->context->arrayConstants = $savedArrayConstants;
            $this->context->currentClass = $savedClass;
            $this->context->useMap = $savedUses;
        }

        if ($fields === []) {
            throw new Refusal("{$name}() is read as a producer but hands back nothing", $line);
        }

        return $fields;
    }

    /**
     * Materialises a record produced inside a loop into runtime locals, or null when it cannot be.
     *
     * An ordinary record is a compile-time map of field to expression, folded into whatever consumes it.
     * That is exact and shorter, and it cannot cross a loop boundary: every expression reads the item the
     * emitted `foreach` binds, so a name declared before the loop and read after it would name an item that
     * is out of scope there. The counter faced the same wall and answered it the same way — stop folding,
     * emit a real variable.
     *
     * One local per field. The assignments go here, inside the loop, where the producer's own guards are
     * emitted too; the declarations are spliced in ahead of the `foreach`, because by the time a producer is
     * reached that statement is already on the list.
     *
     * PHP only. The two Rust targets render a descriptor through `rust`, and a materialised field has no
     * Rust rendering — returning null here refuses them by the same path as any other unsupported shape,
     * which is what keeps their emission unchanged.
     *
     * @param array<Arg>  $args
     * @param Declaration $declaring
     *
     * @return array{rust: string, kind: string, record: RecordFields}|null
     */
    private function foldRecordInLoop(
        ClassMethod $helper,
        array $declaring,
        string $method,
        array $args,
        string $targetName,
        int $line,
    ): ?array {
        if (Transpiler::$target !== 'php' || $this->context->loopOpenIndex === []) {
            return null;
        }

        // What the caller does with a null record decides what the producer's own `return null` has to emit.
        // Folded here it is `return null` from the accumulator, which declines the whole rule, so the
        // producer's guards bail rather than ending the iteration. A caller that instead skipped the item
        // would need `continue`, and the two are not interchangeable: on a receiver with two classes where
        // the first produces nothing, bailing reports nothing and continuing goes on to the second.
        if (! $this->nullRecordDeclines($targetName)) {
            return null;
        }

        $fields = $this->inlineProducer($helper, $declaring, $method, $args, $line, declineOnNull: true);

        // A single unnamed field is a value producer, not a record, and `inlineValueProducer` already had
        // its chance at it above. Nothing to materialise field by field.
        if ($fields === [] || array_key_exists('', $fields)) {
            return null;
        }

        $open = $this->context->loopOpenIndex[array_key_last($this->context->loopOpenIndex)];
        $outerIndent = $this->context->lines[$open]->indent;

        $declares = [];
        $record = [];
        $locals = [];

        foreach ($fields as $key => $descriptor) {
            // A field the producer could not resolve is carried as a reason rather than a value, and a
            // reason cannot be assigned. Carried through unmaterialised, exactly as the non-loop path
            // carries it: `flagRecord` resolves `paramName` and holds `method` and `value` only for the
            // manifest collector, which is refused for writing a file. A consumer that does read one still
            // refuses, at the read, naming the field.
            if (! isset($descriptor['php'])) {
                $record[$key] = $descriptor;

                continue;
            }

            $local = Emitter::snake($targetName . '_' . $key);
            $locals[$key] = $local;

            // Null before the loop, so the record reads as absent when the loop body never runs — which is
            // what `$site = null` meant in the original.
            $declares[] = new Stm('declare', ['target' => $local, 'value' => 'null'], $outerIndent);

            $this->context->lines[] = new Stm('assign', [
                'target' => $local,
                'value' => $descriptor['php'],
            ], $this->context->indent);

            $record[$key] = [
                'rust' => self::PHP_ONLY,
                'kind' => $descriptor['kind'],
                'php' => '$' . $local,
                // Marks the field as a runtime variable rather than a folded expression. A consumer reads it
                // to know whether the record can be absent at the point it is read: a folded expression is
                // whatever it navigates to, but a local declared null before a loop is null when the loop
                // assigned nothing, and the original's `=== null` branch is then live.
                'local' => true,
            ];
            if (isset($descriptor['as'])) {
                $record[$key]['as'] = $descriptor['as'];
            }
        }

        // Nothing resolved is not a record that crossed the loop, it is a record that did not.
        if ($locals === []) {
            return null;
        }

        array_splice($this->context->lines, $open, 0, $declares);

        // The open moved by exactly what was inserted ahead of it. A second record folded in the same loop
        // reads this index, and a stale one would splice its declarations between the first record's and the
        // `foreach`, which still runs but no longer says what it means.
        array_pop($this->context->loopOpenIndex);
        $this->context->loopOpenIndex[] = $open + count($declares);

        $this->context->foldedRecords[$targetName] = $locals;

        return ['rust' => self::PHP_ONLY, 'kind' => 'record', 'record' => $record];
    }

    /**
     * One materialised field of a folded record, to ask a whole-record question of.
     *
     * Every materialised field is declared null before the loop and assigned in the same iteration, so any
     * one of them answers "is this record set" for all of them. The first in declaration order is taken so
     * the emitted question is stable across runs rather than depending on map order.
     *
     * @param RecordFields $fields
     */
    private function materialisedWitness(array $fields, int $line): string
    {
        foreach ($fields as $field) {
            if (($field['local'] ?? false) === true && isset($field['php'])) {
                return $field['php'];
            }
        }

        throw new Refusal('a record with no materialised field to test for null', $line);
    }

    /**
     * Whether the loop that assigns `$name` answers a null record by declining, rather than by skipping it.
     *
     * The fold's own step is `$record = $this->produce(..); if ($record === null) { return null; }`, and that
     * `return null` leaves the accumulator, which leaves the rule. Read from the caller's source rather than
     * assumed, because the other shape is legal and means the opposite: a `continue` there skips this class
     * and goes on to the next, and a receiver with two classes tells the two apart.
     */
    private function nullRecordDeclines(string $name): bool
    {
        $method = $this->context->currentMethod;
        if (! $method instanceof ClassMethod) {
            return false;
        }

        foreach ((new NodeFinder())->findInstanceOf([$method], Foreach_::class) as $loop) {
            $statements = array_values($loop->stmts);
            foreach ($statements as $index => $statement) {
                if (! $statement instanceof Expression
                    || ! $statement->expr instanceof Assign
                    || ! $statement->expr->var instanceof Variable
                    || $statement->expr->var->name !== $name
                ) {
                    continue;
                }

                $next = $statements[$index + 1] ?? null;

                return $next instanceof If_ && $this->isReturnNull($next->stmts);
            }
        }

        return false;
    }

    /**
     * Whether a record's fields are runtime locals rather than folded expressions.
     *
     * @param RecordFields $fields
     */
    private function isMaterialisedRecord(array $fields): bool
    {
        foreach ($fields as $field) {
            if (($field['local'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copies one materialised record's fields into another's locals, field by field.
     *
     * Both names already hold locals — the accumulator's were declared before the loop, the producer's are
     * assigned inside it — so the copy is assignments between variables and nothing is rebound. That is what
     * keeps the two distinguishable at the agreement check, which is the only reason the fold has two names
     * rather than one.
     */
    private function copyRecord(string $target, string $source, int $line): void
    {
        $into = $this->context->locals[$target]['record'] ?? [];
        $from = $this->context->locals[$source]['record'] ?? [];

        $copied = 0;
        foreach ($into as $field => $descriptor) {
            $value = $from[$field]['php'] ?? null;
            $local = $descriptor['php'] ?? null;
            if (! is_string($value) || ! is_string($local)) {
                continue;
            }

            $this->context->lines[] = new Stm('assign', [
                'target' => ltrim($local, '$'),
                'value' => $value,
            ], $this->context->indent);
            ++$copied;
        }

        if ($copied === 0) {
            throw new Refusal(
                'a record copied into an accumulator that shares no materialised field with it',
                $line,
            );
        }
    }

    /**
     * A resolved value reduced to what a record carries.
     *
     * Only the rendering and the kind survive: a record is read once, by a consumer that puts the value in a
     * message, so the narrowing bindings and refinements that came with it have no meaning on the other side.
     *
     * @param Descriptor $resolved
     *
     * @return array{rust: string, kind: string, php?: string, reason?: string, as?: string}
     */
    private function recordField(array $resolved): array
    {
        $field = ['rust' => $resolved['rust'], 'kind' => $resolved['kind']];
        if (isset($resolved['php'])) {
            $field['php'] = $resolved['php'];
        }

        // What a list holds survives too. It decides whether a later comparison against one of its items folds
        // case, and dropping it here made a producer's list indistinguishable from one the rule filled by hand.
        if (isset($resolved['as'])) {
            $field['as'] = $resolved['as'];
        }

        return $field;
    }

    /** Binds each key of a returned record to what its value resolves to, for the consumer to read. */
    private function bindRecordFields(Array_ $record): void
    {
        $fields = [];
        foreach ($record->items as $item) {
            if ($item === null || ! $item->key instanceof Expr) {
                throw new Refusal('a record with a key that is not written out', $record->getStartLine());
            }

            $key = $this->rawStringLiteral($item->key, $record->getStartLine());

            // A field the consumer never reads costs nothing to skip and would otherwise refuse the whole
            // record for a construct no emitted rule depends on. `flagRecord` carries `method` and `value`
            // only for the manifest collector, which is refused for writing a file rather than reporting.
            try {
                $fields[$key] = $this->recordField($this->resolve($item->value, $record->getStartLine()));
            } catch (Refusal $refusal) {
                $fields[$key] = ['rust' => self::PHP_ONLY, 'kind' => 'unresolved', 'reason' => $refusal->getMessage()];
            }
        }

        $this->context->recordFields = $fields;
    }

    /**
     * The helper a shim forwards to, or null when the helper is not a shim.
     *
     * `positionalFlagErrorForNew()` is exactly `return $this->flagErrorFromSite($this->flagSiteForNew(..));`
     * — it decides nothing itself. Following the outermost call means the shim's own name stops being the
     * thing that refuses, and whatever the chain really needs is what gets named instead.
     *
     * @param array<Arg> $args
     *
     * @return array{string, array<Arg>, Declaration, ClassMethod}|null
     */
    private function forwardedHelper(ClassMethod $helper, string $method, array $args, int $line): ?array
    {
        $statements = $helper->stmts ?? [];
        if (count($statements) !== 1) {
            return null;
        }

        $only = $statements[0];
        if (! $only instanceof Return_) {
            return null;
        }

        $call = $only->expr;
        if (! $call instanceof MethodCall || ! $this->isOwnMethodCall($call)) {
            return null;
        }

        $forwarded = $call->name instanceof Identifier ? $call->name->toString() : null;
        if ($forwarded === $method) {
            return null;
        }

        $declaresForwarded = $this->context->currentClass instanceof ClassLike
            ? $this->declaringOf($forwarded)
            : null;
        if ($declaresForwarded === null) {
            return null;
        }

        // The shim's own parameters are what the forwarded call passes on — `flagSiteForNew($node, $scope,
        // $reflectionProvider, $firstPartyNamespaces)` names all four. Bound before handing the inner
        // arguments back, or they resolve against the rule's scope, where those names do not exist.
        $this->context->locals = $this->bindParameters($helper, $args, $method, $line) + $this->context->locals;

        return [
            $forwarded,
            $call->getArgs(),
            $declaresForwarded,
            $this->findMethod($declaresForwarded['class'], $forwarded),
        ];
    }

    /**
     * `return $this->helper($subject);` where the helper is a first-match walk over an ancestor table.
     *
     *     foreach ($this->parentClasses as $parentClass) {
     *         if (! $subject->is($parentClass)) { continue; }
     *         $suffix = $this->resolver->resolveFromClass($parentClass);
     *         if (str_ends_with($subject->getName(), $suffix)) { return []; }
     *         $message = sprintf(self::ERROR_MESSAGE, $suffix);
     *         return [RuleErrorBuilder::message($message)->identifier(..)->build()];
     *     }
     *
     *     return [];
     *
     * The whole walk is `Support::missingAncestorSuffix()` over a table derived here, because every input the
     * walk needs is known at transpile time: the ancestor list is a class constant and the suffix column comes
     * from calling the resolver itself ({@see Vocabulary::PURE_STRING_RESOLVERS} carries why running it is
     * sounder than re-implementing it).
     *
     * Only the first three statements are replaced. The message and the report are translated normally, so the
     * message template, the identifier and the anchor all come from the rule rather than from here — the
     * difference between porting a rule and hand-writing one. `takeReportingPass()` was the other candidate
     * and it would have been the second thing: this helper *is* the rule's whole decision, so standing a
     * runtime pass in for it books an emit for a rule this transpiler never read.
     */
    private function takeAncestorSuffixFold(MethodCall $call): bool
    {
        $line = $call->getStartLine();
        $method = $this->memberName($call->name, $line);
        $declaring = $this->declaringOf($method);
        if ($declaring === null || count($call->getArgs()) !== 1) {
            return false;
        }

        $helper = null;
        foreach ($declaring['class']->getMethods() as $candidate) {
            if ((string) $candidate->name === $method) {
                $helper = $candidate;
            }
        }

        if (! $helper instanceof ClassMethod) {
            return false;
        }

        $statements = $helper->stmts ?? [];
        if (count($statements) !== 2
            || ! $statements[0] instanceof Foreach_
            || ! $this->isReturnEmptyArray([$statements[1]])
        ) {
            return false;
        }

        $loop = $statements[0];
        $body = $loop->stmts;
        if (count($body) !== 5 || ! $loop->valueVar instanceof Variable || ! is_string($loop->valueVar->name)) {
            return false;
        }

        $entry = $loop->valueVar->name;
        $ancestors = $this->foldedAncestorList($loop->expr, $line);
        if ($ancestors === null) {
            return false;
        }

        // `if (! $subject->is($entry)) { continue; }` — the ancestry test, which the table now carries.
        if (! $this->skipsUnlessAncestorOf($body[0], $entry)) {
            return false;
        }

        // `$suffix = $this->resolver->resolveFromClass($entry);`
        $suffix = $this->boundSuffixName($body[1], $entry);
        if ($suffix === null) {
            return false;
        }

        // `if (str_ends_with($subject->getName(), $suffix)) { return []; }` — satisfied, so stop quietly.
        if (! $this->stopsWhenSuffixAlreadyHeld($body[2], $suffix)) {
            return false;
        }

        $resolver = $this->pureResolverBehind($body[1], $line);
        if ($resolver === null) {
            return false;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal(
                'an ancestor-suffix table, which only the PHP target carries',
                $line,
            );
        }

        $table = [];
        foreach ($ancestors as $ancestor) {
            $table[$ancestor] = $resolver($ancestor);
        }

        // The table is the *unconfigured* one, and saying so in the file is the difference between a plugin a
        // reader can trust and one they have to re-derive. `PackageConfiguration` reads only the neons a
        // package auto-includes, so a rule a consumer opts into through some other neon may be wired there
        // with extra entries -- which the constructor merges *ahead* of these, so they would match first.
        $this->context->lines[] = new Stm('comment', [
            'text' => sprintf(
                'The %d ancestors this rule declares as its own defaults. A neon that wires more passes them '
                . 'ahead of these, so add them at the front rather than the back.',
                count($table),
            ),
        ], $this->context->indent);
        $this->context->lines[] = new Stm('assign', [
            'target' => $suffix,
            'value' => 'Support::missingAncestorSuffix($context, $node, ' . $this->renderedTable($table) . ')',
        ], $this->context->indent);
        // The name as written, not snaked: `PhpBackend::name()` renders an assign target verbatim, so a
        // snaked guard reads a variable the assign never bound -- which is null, so the rule returns early
        // every time and reports nothing. It emitted and did nothing, which is what the fires gate is for.
        $this->context->lines[] = new Stm('guard', [
            'condition' => '$' . $suffix . ' === null',
            'exit' => $this->context->backend->bail(),
        ], $this->context->indent);

        $this->context->locals[$suffix] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'bytes',
            'php' => '$' . $suffix,
        ];

        // The message and the report, from the rule.
        $this->translateStatement($body[3]);
        $this->translateStatement($body[4]);

        return true;
    }

    /**
     * The ancestor list a `$this->property` iterated by such a helper resolves to.
     *
     * `$this->parentClasses = array_merge($parentClasses, self::DEFAULT_PARENT_CLASSES);` in the constructor,
     * where the first operand is a parameter defaulting to `[]`. That default is what makes the fold sound
     * without reading a neon: the emitted table is the *unconfigured* configuration, and a parameter with no
     * default, or one wired to something, is refused rather than assumed empty.
     *
     * @return list<string>|null
     */
    private function foldedAncestorList(Expr $iterable, int $line): ?array
    {
        if (! $iterable instanceof PropertyFetch
            || ! $iterable->var instanceof Variable
            || $iterable->var->name !== 'this'
        ) {
            return null;
        }

        $property = $this->identifierName($iterable->name);
        $constructor = $this->context->ruleClass?->getMethod('__construct');
        if ($property === null || ! $constructor instanceof ClassMethod) {
            return null;
        }

        foreach ($constructor->stmts ?? [] as $statement) {
            if (! $statement instanceof Expression
                || ! $statement->expr instanceof Assign
                || ! $statement->expr->var instanceof PropertyFetch
                || $this->identifierName($statement->expr->var->name) !== $property
            ) {
                continue;
            }

            return $this->mergedWithAnEmptyParameter($statement->expr->expr, $constructor, $line);
        }

        return null;
    }

    /**
     * `array_merge($emptyParameter, self::CONSTANT)` folded to the constant's own strings.
     *
     * @return list<string>|null
     */
    private function mergedWithAnEmptyParameter(Expr $value, ClassMethod $constructor, int $line): ?array
    {
        if (! $value instanceof FuncCall
            || ! $value->name instanceof Name
            || $value->name->toString() !== 'array_merge'
            || count($value->getArgs()) !== 2
        ) {
            return null;
        }

        $configured = $value->getArgs()[0]->value;
        if (! $configured instanceof Variable || ! is_string($configured->name)) {
            return null;
        }

        $defaultsToEmpty = false;
        foreach ($constructor->params as $parameter) {
            if ($parameter->var instanceof Variable
                && $parameter->var->name === $configured->name
                && $parameter->default instanceof Array_
                && $parameter->default->items === []
            ) {
                $defaultsToEmpty = true;
            }
        }

        if (! $defaultsToEmpty) {
            return null;
        }

        return $this->stringList($value->getArgs()[1]->value, $line);
    }

    /** `if (! $subject->is($entry)) { continue; }` */
    private function skipsUnlessAncestorOf(Stmt $statement, string $entry): bool
    {
        if (! $statement instanceof If_
            || count($statement->stmts) !== 1
            || ! $statement->stmts[0] instanceof Continue_
            || ! $statement->cond instanceof BooleanNot
            || ! $statement->cond->expr instanceof MethodCall
        ) {
            return false;
        }

        $test = $statement->cond->expr;

        return $this->identifierName($test->name) === 'is'
            && count($test->getArgs()) === 1
            && $test->getArgs()[0]->value instanceof Variable
            && $test->getArgs()[0]->value->name === $entry;
    }

    /** `$suffix = $this->resolver->resolveFromClass($entry);` — the name it binds. */
    private function boundSuffixName(Stmt $statement, string $entry): ?string
    {
        if (! $statement instanceof Expression
            || ! $statement->expr instanceof Assign
            || ! $statement->expr->var instanceof Variable
            || ! is_string($statement->expr->var->name)
            || ! $statement->expr->expr instanceof MethodCall
        ) {
            return null;
        }

        $call = $statement->expr->expr;
        $argument = $call->getArgs()[0]->value ?? null;

        return count($call->getArgs()) === 1
            && $argument instanceof Variable
            && $argument->name === $entry
            ? $statement->expr->var->name
            : null;
    }

    /** `if (str_ends_with($subject->getName(), $suffix)) { return []; }` */
    private function stopsWhenSuffixAlreadyHeld(Stmt $statement, string $suffix): bool
    {
        if (! $statement instanceof If_
            || ! $this->isReturnEmptyArray($statement->stmts)
            || ! $statement->cond instanceof FuncCall
            || ! $statement->cond->name instanceof Name
            || $statement->cond->name->toString() !== 'str_ends_with'
            || count($statement->cond->getArgs()) !== 2
        ) {
            return false;
        }

        $held = $statement->cond->getArgs()[1]->value;

        return $held instanceof Variable && $held->name === $suffix;
    }

    /**
     * The pure resolver a `$this->resolver->method($entry)` call names, as a callable over one string.
     *
     * Resolved through the constructor's declared type and the rule's own `use` map, so the entry in
     * {@see Vocabulary::PURE_STRING_RESOLVERS} is matched on a fully qualified name rather than on a property
     * name a rule chose.
     *
     * @return callable(string): string|null
     */
    private function pureResolverBehind(Stmt $statement, int $line): ?callable
    {
        if (! $statement instanceof Expression
            || ! $statement->expr instanceof Assign
            || ! $statement->expr->expr instanceof MethodCall
        ) {
            return null;
        }

        $call = $statement->expr->expr;
        $method = $this->identifierName($call->name);
        if (! $call->var instanceof PropertyFetch
            || ! $call->var->var instanceof Variable
            || $call->var->var->name !== 'this'
            || $method === null
        ) {
            return null;
        }

        $property = $this->identifierName($call->var->name);
        $class = $property === null ? null : $this->constructorParameterType($property);
        if ($class === null || ! isset(Vocabulary::PURE_STRING_RESOLVERS[$class . '::' . $method])) {
            return null;
        }

        if (! class_exists($class) || ! method_exists($class, $method)) {
            throw new Refusal(
                sprintf('%s::%s() is listed as a pure resolver but is not installed', $class, $method),
                $line,
            );
        }

        $instance = new $class();
        $callable = [$instance, $method];
        if (! is_callable($callable)) {
            throw new Refusal(sprintf('%s::%s() is listed as a pure resolver but is not callable', $class, $method), $line);
        }

        return static function (string $ancestor) use ($callable, $class, $method, $line): string {
            $suffix = $callable($ancestor);
            if (! is_string($suffix)) {
                throw new Refusal(sprintf(
                    '%s::%s() is listed as a pure resolver but answered %s rather than a string',
                    $class,
                    $method,
                    get_debug_type($suffix),
                ), $line);
            }

            return $suffix;
        };
    }

    /** The fully qualified type of the constructor parameter promoted to, or assigned to, a property. */
    private function constructorParameterType(string $property): ?string
    {
        $constructor = $this->context->ruleClass instanceof ClassLike
            ? $this->context->ruleClass->getMethod('__construct')
            : null;

        foreach ($constructor->params ?? [] as $parameter) {
            if (! $parameter->var instanceof Variable
                || $parameter->var->name !== $property
                || ! $parameter->type instanceof Name
            ) {
                continue;
            }

            $written = $parameter->type->toString();

            return $this->context->ruleUses[$written] ?? $written;
        }

        return null;
    }

    /**
     * `['Ancestor\Name' => 'Suffix', ...]` as PHP source, order preserved.
     *
     * @param array<string, string> $table
     */
    private function renderedTable(array $table): string
    {
        $pairs = [];
        foreach ($table as $ancestor => $suffix) {
            $pairs[] = $this->quoted($ancestor) . ' => ' . $this->quoted($suffix);
        }

        return '[' . implode(', ', $pairs) . ']';
    }

    /** A single-quoted PHP string literal, with the backslashes a class name carries escaped. */
    private function quoted(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * `strrpos` then `substr` — a helper handing back the last segment of a qualified name.
     *
     * ```php
     * $position = strrpos($className, '\\');
     *
     * return $position === false ? $className : substr($className, $position + 1);
     * ```
     *
     * Matched whole rather than translated statement by statement. Neither function is in the vocabulary, and
     * putting them there to serve this one shape would let any string arithmetic through; `Support` already has
     * the question this asks.
     *
     * @param array<Arg> $args
     *
     * @return array{rust: string, kind: string, php?: string, reason?: string, as?: string}|null
     */
    private function lastNameSegmentHelper(ClassMethod $helper, array $args, int $line): ?array
    {
        $statements = $helper->stmts ?? [];
        if (count($statements) !== 2
            || ! $statements[0] instanceof Expression
            || ! $statements[0]->expr instanceof Assign
            || ! $statements[0]->expr->var instanceof Variable
            || ! is_string($statements[0]->expr->var->name)
            || ! $statements[1] instanceof Return_
            || ! $statements[1]->expr instanceof Ternary
            || count($args) !== 1
        ) {
            return null;
        }

        $position = $statements[0]->expr->var->name;
        $subject = $this->parameterName($helper);
        if ($subject === null || ! $this->findsLastSeparator($statements[0]->expr->expr, $subject)) {
            return null;
        }

        if (! $this->takesTheTail($statements[1]->expr, $position, $subject)) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal("{$helper->name->toString()}() reads a name's last segment, which only the PHP target carries", $line);
        }

        $of = $this->resolve($args[0]->value, $line);

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'bytes',
            'php' => $this->context->backend->call('last_name_segment', [$this->nameText($of, $line)]),
        ];
    }

    /**
     * `array_count_values` then a loop keeping the keys counted more than once — the duplicates of a list.
     *
     * ```php
     * $counts = array_count_values($values);
     * $duplicates = [];
     * foreach ($counts as $value => $count) {
     *     if ($count <= 1) { continue; }
     *     $duplicates[] = $value;
     * }
     *
     * return $duplicates;
     * ```
     *
     * Matched whole, for the same reason the last-segment helper is: `array_count_values` and a keyed loop are
     * not in the vocabulary, and admitting them to serve this one shape would let arbitrary list arithmetic
     * through. `Support::repeatedValues()` is the question this asks, and it is built on the same function so
     * the key coercion cannot differ.
     *
     * @param array<Arg> $args
     *
     * @return array{rust: string, kind: string, php?: string, reason?: string, as?: string}|null
     */
    private function repeatedValuesHelper(ClassMethod $helper, array $args, int $line): ?array
    {
        $statements = $helper->stmts ?? [];
        if (count($statements) !== 4 || count($args) !== 1) {
            return null;
        }

        $parameter = $this->parameterName($helper);
        $counts = $this->countsValuesOf($statements[0], $parameter);
        $built = $this->emptyListName($statements[1]);
        if ($parameter === null || $counts === null || $built === null) {
            return null;
        }

        if (! $statements[2] instanceof Foreach_
            || ! $statements[3] instanceof Return_
            || ! $statements[3]->expr instanceof Variable
            || $statements[3]->expr->name !== $built
            || ! $this->keepsRepeatedKeys($statements[2], $counts, $built)
        ) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal("{$helper->name->toString()}() reads a list's duplicates, which only the PHP target carries", $line);
        }

        $of = $this->resolve($args[0]->value, $line);
        if (! in_array($of['kind'], ['list', 'class-names'], true)) {
            throw new Refusal("the duplicates of a {$of['kind']}", $line);
        }

        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'list',
            'php' => $this->context->backend->call('repeated_values', [$this->operand($of)]),
        ];
    }

    /** `$counts = array_count_values($param);` — the name it binds, or null when that is not the statement. */
    private function countsValuesOf(Stmt $statement, ?string $parameter): ?string
    {
        if ($parameter === null
            || ! $statement instanceof Expression
            || ! $statement->expr instanceof Assign
            || ! $statement->expr->var instanceof Variable
            || ! is_string($statement->expr->var->name)
            || ! $statement->expr->expr instanceof FuncCall
            || ! $statement->expr->expr->name instanceof Name
            || $statement->expr->expr->name->toString() !== 'array_count_values'
            || count($statement->expr->expr->getArgs()) !== 1
        ) {
            return null;
        }

        $over = $statement->expr->expr->getArgs()[0]->value;

        return $over instanceof Variable && $over->name === $parameter ? $statement->expr->var->name : null;
    }

    /** `$out = [];` — the name it binds, or null when that is not the statement. */
    private function emptyListName(Stmt $statement): ?string
    {
        if (! $statement instanceof Expression
            || ! $statement->expr instanceof Assign
            || ! $statement->expr->var instanceof Variable
            || ! is_string($statement->expr->var->name)
            || ! $statement->expr->expr instanceof Array_
            || $statement->expr->expr->items !== []
        ) {
            return null;
        }

        return $statement->expr->var->name;
    }

    /**
     * `foreach ($counts as $value => $count) { if ($count <= 1) { continue; } $out[] = $value; }`
     *
     * The `<= 1` is matched exactly. A different bound asks a different question, and reading it as "more than
     * once" would answer that one instead.
     */
    private function keepsRepeatedKeys(Foreach_ $loop, string $counts, string $built): bool
    {
        if (! $loop->expr instanceof Variable
            || $loop->expr->name !== $counts
            || ! $loop->keyVar instanceof Variable
            || ! is_string($loop->keyVar->name)
            || ! $loop->valueVar instanceof Variable
            || ! is_string($loop->valueVar->name)
            || count($loop->stmts) !== 2
        ) {
            return false;
        }

        [$guard, $append] = $loop->stmts;
        if (! $guard instanceof If_
            || ! $guard->cond instanceof SmallerOrEqual
            || ! $guard->cond->left instanceof Variable
            || $guard->cond->left->name !== $loop->valueVar->name
            || ! $guard->cond->right instanceof Int_
            || $guard->cond->right->value !== 1
            || count($guard->stmts) !== 1
            || ! $guard->stmts[0] instanceof Continue_
        ) {
            return false;
        }

        return $append instanceof Expression
            && $append->expr instanceof Assign
            && $append->expr->var instanceof ArrayDimFetch
            && $append->expr->var->var instanceof Variable
            && $append->expr->var->var->name === $built
            && ! $append->expr->var->dim instanceof Expr
            && $append->expr->expr instanceof Variable
            && $append->expr->expr->name === $loop->keyVar->name;
    }

    /** The sole parameter's name, or null when the helper does not take exactly one simple parameter. */
    private function parameterName(ClassMethod $helper): ?string
    {
        if (count($helper->params) !== 1 || ! $helper->params[0]->var instanceof Variable) {
            return null;
        }

        $name = $helper->params[0]->var->name;

        return is_string($name) ? $name : null;
    }

    /** `strrpos($subject, '\\')` — where the last namespace separator is. */
    private function findsLastSeparator(Expr $expr, string $subject): bool
    {
        return $expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'strrpos'
            && count($expr->getArgs()) === 2
            && $expr->getArgs()[0]->value instanceof Variable
            && $expr->getArgs()[0]->value->name === $subject
            && $expr->getArgs()[1]->value instanceof String_
            && $expr->getArgs()[1]->value->value === '\\';
    }

    /** `$position === false ? $subject : substr($subject, $position + 1)` — the whole name, or what follows. */
    private function takesTheTail(Ternary $ternary, string $position, string $subject): bool
    {
        if (! $ternary->cond instanceof Identical
            || ! $ternary->cond->left instanceof Variable
            || $ternary->cond->left->name !== $position
            || $this->isBooleanLiteral($ternary->cond->right) !== 'false'
            || ! $ternary->if instanceof Variable
            || $ternary->if->name !== $subject
            || ! $ternary->else instanceof FuncCall
            || ! $ternary->else->name instanceof Name
            || $ternary->else->name->toString() !== 'substr'
            || count($ternary->else->getArgs()) !== 2
        ) {
            return false;
        }

        $from = $ternary->else->getArgs()[1]->value;

        return $ternary->else->getArgs()[0]->value instanceof Variable
            && $ternary->else->getArgs()[0]->value->name === $subject
            && $from instanceof Plus
            && $from->left instanceof Variable
            && $from->left->name === $position
            && $from->right instanceof Int_
            && $from->right->value === 1;
    }

    /**
     * A classifier helper as one nullable-string expression, or null when the helper is not one.
     *
     * The shape, which `BaseNoDebugRule::matchDebugNamespace()` is exactly:
     *
     * ```php
     * if ($this->namespaceStartsWith($scope, 'App')) {
     *     return 'App';
     * }
     *
     * if ($this->namespaceStartsWith($scope, 'Tests')) {
     *     return 'Tests';
     * }
     *
     * return null;
     * ```
     *
     * Translated to a nested conditional rather than expanded into one report per case. Both would work —
     * `report()` takes its code per call — but a chain of conditionals keeps one report site and one message,
     * which is what the original has, and it stays readable against the rule it came from.
     *
     * @param array<Arg> $args
     * @param Declaration $declaring
     */
    private function classifierExpression(ClassMethod $helper, array $args, string $method, array $declaring, int $line): ?string
    {
        $cases = [];
        $statements = $helper->stmts ?? [];
        foreach ($statements as $index => $statement) {
            if ($statement instanceof Return_) {
                // Only a trailing `return null` closes a classifier; a bare string return would make every
                // case after it unreachable, which is not a shape worth guessing at.
                if ($index !== count($statements) - 1 || ! $this->isNullReturn($statement)) {
                    return null;
                }

                continue;
            }

            if (! $statement instanceof If_ || $statement->elseifs !== [] || $statement->else instanceof Else_) {
                return null;
            }

            $returned = $this->soleReturn($statement->stmts);
            if (! $returned instanceof String_) {
                return null;
            }

            $cases[] = [$statement->cond, $returned->value];
        }

        if ($cases === []) {
            return null;
        }

        return $this->renderClassifier($cases, $helper, $args, $method, $declaring, $line);
    }

    /**
     * @param list<array{Expr, string}> $cases
     * @param array<Arg> $args
     * @param Declaration $declaring
     */
    private function renderClassifier(array $cases, ClassMethod $helper, array $args, string $method, array $declaring, int $line): string
    {
        $savedLocals = $this->context->locals;
        $savedLiterals = $this->context->literals;
        $savedCaches = $this->context->caches;
        $savedConstants = $this->context->constants;
        $savedInts = $this->context->intConstants;
        $savedArrayConstants = $this->context->arrayConstants;
        $savedConstantKeys = $this->context->constantKeys;
        $savedClass = $this->context->currentClass;
        $savedUses = $this->context->useMap;

        $this->context->locals = $this->bindParameters($helper, $args, $method, $line);
        $this->context->constants = [];
        $this->context->intConstants = [];
        $this->context->arrayConstants = [];
        $this->context->constantKeys = [];
        $this->context->currentClass = $declaring['class'];
        $this->context->useMap = $declaring['uses'];
        $this->collectConstants($declaring['class']);
        $this->enterInline($method, 'inlining the classifier', $line);

        try {
            $expression = Transpiler::$target === 'php' ? 'null' : 'None';
            foreach (array_reverse($cases) as [$condition, $value]) {
                $expression = $this->context->backend->conditional(
                    $this->stripOuterParentheses($this->translateCondition($condition)),
                    $this->context->backend->bytes($value),
                    $expression,
                );
            }

            return $expression;
        } finally {
            $this->leaveInline();
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
            $this->context->constants = $savedConstants;
            $this->context->intConstants = $savedInts;
            $this->context->arrayConstants = $savedArrayConstants;
            $this->context->constantKeys = $savedConstantKeys;
            $this->context->currentClass = $savedClass;
            $this->context->useMap = $savedUses;
        }
    }

    /**
     * The single `return` of a guard body, or null when the body is anything else.
     *
     * @param array<Stmt> $statements
     */
    private function soleReturn(array $statements): ?Expr
    {
        if (count($statements) !== 1) {
            return null;
        }

        $only = $statements[0];

        return $only instanceof Return_ ? $only->expr : null;
    }

    private function isNullReturn(Return_ $statement): bool
    {
        return $statement->expr instanceof ConstFetch
            && strtolower($statement->expr->name->toString()) === 'null';
    }

    /**
     * Whether any return in this method hands back a built rule error.
     *
     * Searched at any depth, because the shape that matters is a run of guards with the build inside one
     * of them and a trailing `return null`. Only checking top-level returns missed every real helper.
     */
    public function buildsRuleError(ClassMethod $method): bool
    {
        foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Return_::class) as $return) {
            if ($return->expr instanceof Expr && $this->returnedRuleError($return->expr) instanceof Expr) {
                return true;
            }
        }

        return false;
    }

    /**
     * A helper reached through `$this`.
     *
     * It is usually not declared on the rule itself: rule packages keep the logic in a trait or an abstract
     * base and leave the rule as a shim, so the declaration has to be found across the hierarchy first.
     *
     * @param array<Arg> $args
     */
    private function inlineOwnHelper(string $method, array $args, int $line): string
    {
        $declaring = $this->declaringOf($method);

        if ($declaring === null) {
            throw new Refusal("no method {$method}() on the rule, its traits or its parents", $line);
        }

        // A predicate about PHPStan's analysis model rather than about PHP, whose answer is fixed because the
        // state it asks about cannot arise here. Asked before inlining, because the body is unportable by
        // construction -- it reads reflection this engine has no equivalent of, and porting it would be
        // answering a question nothing asks. {@see Vocabulary::MODEL_UNSATISFIABLE_PREDICATES} carries what
        // was measured on both sides for every row.
        if (isset(Vocabulary::MODEL_UNSATISFIABLE_PREDICATES[$this->fullyQualified($declaring) . '::' . $method])) {
            return 'false';
        }

        return $this->inlineMethod($declaring['class'], $method, array_values($args), $line, $declaring['uses']);
    }

    /**
     * Where a `$this->method()` call is declared, looking at the rule itself when the inlined file has no it.
     *
     * @return Declaration|null
     */
    public function declaringOf(string $method): ?array
    {
        $found = $this->context->currentClass instanceof ClassLike
            ? $this->hierarchy()->declaring($this->context->currentClass, $method, $this->context->useMap, $this->context->ruleNamespace)
            : null;

        if ($found !== null || ! $this->context->ruleClass instanceof ClassLike || $this->context->ruleClass === $this->context->currentClass) {
            return $found;
        }

        return $this->hierarchy()->declaring($this->context->ruleClass, $method, $this->context->ruleUses, $this->context->ruleNamespace);
    }

    public function hierarchy(): Hierarchy
    {
        return new Hierarchy(fn (string $shortName): ?array => $this->findClassByName($shortName));
    }

    /**
     * The verbosity a `describe()` call names, or `unknown` when it is not a `VerbosityLevel::x()` call.
     *
     * Named rather than assumed: the levels render differently, and translating one as another would be right
     * on most types and wrong on literals — the shape of mistake this vocabulary refuses by default.
     */
    private function verbosityLevel(MethodCall $expr): string
    {
        $argument = $expr->getArgs()[0]->value ?? null;

        return $argument instanceof StaticCall
            && $argument->class instanceof Name
            && $argument->class->getLast() === 'VerbosityLevel'
                ? $this->memberName($argument->name, $argument->getStartLine())
                : 'unknown';
    }

    /** A `self::CONST` / `static::CONST` string constant declared by this rule. */
    private function selfConstant(ClassConstFetch $expr): string
    {
        $class = $expr->class instanceof Name ? $expr->class->toString() : '';
        $name = $this->memberName($expr->name, $expr->getStartLine());
        if (in_array($class, ['self', 'static'], true) && isset($this->context->constants[$name])) {
            return $this->context->constants[$name];
        }

        // A constant from elsewhere: resolvable the same way argument literals are.
        return $this->rawStringLiteral($expr, $expr->getStartLine());
    }

    /**
     * A Rust array of `&[u8]`.
     *
     * Each literal needs `.as_slice()`: `b"ab"` is `[u8; 2]`, so a list of different-length literals
     * has no common element type on its own.
     *
     * @param list<string> $options
     */
    private function byteSliceList(array $options): string
    {
        if (Transpiler::$target === 'php') {
            return '[' . implode(', ', array_map(
                fn (string $option): string => $this->context->backend->bytes(str_replace('\\', '\\\\', $option)),
                $options,
            )) . ']';
        }

        return '[' . implode(', ', array_map(
            static fn (string $option): string => 'b"' . str_replace('\\', '\\\\', $option) . '".as_slice()',
            $options,
        )) . ']';
    }

    /** A Rust `&[u8]` expression: a literal, a resolvable constant, or a bound loop variable. */
    private function bytesValue(Expr $expr, int $line): string
    {
        if ($expr instanceof Variable && is_string($expr->name)
            && ($this->context->locals[$expr->name]['kind'] ?? null) === 'bytes'
        ) {
            return $this->operand($this->context->locals[$expr->name]);
        }

        try {
            return $this->context->backend->bytes(str_replace('\\', '\\\\', $this->rawStringLiteral($expr, $line)));
        } catch (Refusal $refusal) {
            // Not a literal. It may still be a string the plugin can build while it runs, which is what a
            // normalised configured value is. Refused with the original reason when it is neither.
            $built = $this->resolve($expr, $line);
            if (in_array($built['kind'], ['bytes', 'class-name', 'config-bytes', 'resolved-name'], true)) {
                return $this->operand($built);
            }

            throw $refusal;
        }
    }

    /**
     * `count($variants) === 1 ? $variants[0] : ParametersAcceptorSelector::selectFromArgs(..)`, as the one
     * variant Mago has — or null when the ternary is not that shape.
     *
     * Mago's `FunctionLikeMetadata` carries a single `parameters` list, so the condition holds by construction
     * and the selector branch has nothing to select from. Recognised as a whole rather than translated branch
     * by branch, because the false branch has no equivalent and translating it is what would have to be
     * refused.
     *
     * @return Descriptor|null
     */
    private function singleVariant(Ternary $ternary, int $line): ?array
    {
        $condition = $ternary->cond;
        if (! $condition instanceof Identical
            || ! $condition->left instanceof FuncCall
            || ! $condition->left->name instanceof Name
            || $condition->left->name->toString() !== 'count'
            || count($condition->left->getArgs()) !== 1
        ) {
            return null;
        }

        try {
            $counted = $this->resolve($condition->left->getArgs()[0]->value, $line);
        } catch (Refusal) {
            return null;
        }

        if ($counted['kind'] !== 'variants' || $this->intLiteral($condition->right, $line) !== 1) {
            return null;
        }

        return $counted;
    }

    /**
     * A question about the parameter a descriptor points at, as a PHP call.
     *
     * Every one takes the same three things — the declaring class, the method name and the position — because
     * Mago has no parameter object to hold them: `getDeclaringMethod($class, $method)->parameters[$i]`.
     *
     * @param Descriptor $subject
     */
    private function parameterQuestion(string $helper, array $subject, int $line): string
    {
        return $this->context->backend->call($helper, [
            '$context',
            $this->handlePart($subject, 'classPhp', $line),
            $this->handlePart($subject, 'methodPhp', $line),
            $this->handlePart($subject, 'indexPhp', $line),
        ]);
    }

    /**
     * One half of a handle a descriptor carries, refused by name when it is missing.
     *
     * A method handle always carries its class and its method, and a parameter handle its position too — but
     * the descriptor shape is shared with every other kind, so the keys are optional there. Reading through
     * here means a mistake in building one refuses instead of emitting a call with a hole in it.
     *
     * @param Descriptor $subject
     */
    private function handlePart(array $subject, string $part, int $line): string
    {
        $half = $subject[$part] ?? null;

        return is_string($half) ? $half : throw new Refusal("a handle with no {$part} behind it", $line);
    }

    private function numericOperator(BinaryOp $expr): string
    {
        return match (true) {
            $expr instanceof GreaterOrEqual => '>=',
            $expr instanceof Greater => '>',
            $expr instanceof SmallerOrEqual => '<=',
            default => '<',
        };
    }

    /**
     * `count(<something>)` as a number, for the lists whose length a rule compares.
     *
     * Only a list this vocabulary produces: counting something else would be counting an expression nobody has
     * established is a list, and the answer would look right whatever it was.
     */
    private function countable(FuncCall $count, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a list length compared numerically, which only the PHP target carries', $line);
        }

        $subject = $this->resolve($count->getArgs()[0]->value, $line);

        // An argument list is not a PHP array on the other side — it is a node whose `Argument` children are
        // the arguments — so it counts through the helper that already answers `count($args) === 0` on the
        // equality path. Reaching here at all was the gap: the same expression compared with `<` refused
        // where compared with `===` it emitted, which reads as the vocabulary not covering argument counts.
        if ($subject['kind'] === 'args') {
            return $this->context->backend->call('arg_count', [$this->operand($subject)]);
        }

        // A tag list is a question rather than a value, so its length is a question too: the helper counts
        // the tag's occurrences on the declaration without a list ever existing for `count()` to take.
        if ($subject['kind'] === 'doc-tags' && is_string($subject['tag'] ?? null)) {
            $this->context->runtimeHelpers['DocblockTags'] = true;

            return 'DocblockTags::count($context, $node, ' . var_export($subject['tag'], true) . ')';
        }

        if (! in_array($subject['kind'], ['found-nodes', 'method-members', 'param-decls', 'property-members', 'config-list', 'list', 'constant-strings'], true)) {
            throw new Refusal("count() of a {$subject['kind']} compared numerically", $line);
        }

        return 'count(' . $this->operand($subject) . ')';
    }

    /**
     * What a subtree search searches, as a PHP expression.
     *
     * A rule passes either the statements a node holds or the node itself, sometimes through a `(array)` cast
     * that says nothing here. Anything else — a list a rule built, a node from somewhere unrelated — is refused,
     * because a search over the wrong subtree is a wrong answer that looks like a right one.
     */
    private function subtreeArgument(Expr $expr, int $line): string
    {
        if ($expr instanceof Expr\Cast\Array_) {
            return $this->subtreeArgument($expr->expr, $line);
        }

        $subject = $this->resolve($expr, $line);
        if (! in_array($subject['kind'], ['subtree', 'hook-node', 'method-decl', 'maybe-method-decl', 'expr'], true)) {
            throw new Refusal("a subtree search over a {$subject['kind']}", $line);
        }

        return $this->operand($subject);
    }

    /**
     * One side of a string built at analysis time, as a PHP expression.
     *
     * A literal folds to its bytes; anything else has to resolve to something string-shaped. Kept separate so
     * the concatenation reads as one line and the refusal names the part that is not a string.
     */
    private function stringOperand(Expr $expr, int $line): string
    {
        try {
            return $this->context->backend->bytes($this->rawStringLiteral($expr, $line));
        } catch (Refusal) {
            $resolved = $this->resolve($expr, $line);
            if (! in_array($resolved['kind'], ['bytes', 'class-name', 'config-bytes', 'resolved-name'], true)) {
                throw new Refusal("a {$resolved['kind']} used as part of a string", $line);
            }

            return $this->operand($resolved);
        }
    }

    /** A Rust expression producing the string PHP would interpolate for this argument. */
    private function stringValue(Expr $expr, int $line): string
    {
        if ($expr instanceof Expr\Cast\String_) {
            return $this->stringValue($expr->expr, $line);
        }

        if ($expr instanceof String_) {
            return Transpiler::$target === 'php'
                ? $this->context->backend->bytes($expr->value)
                : '"' . addcslashes($expr->value, '"\\') . '"';
        }

        if ($expr instanceof ClassConstFetch) {
            $raw = $this->rawStringLiteral($expr, $line);

            return Transpiler::$target === 'php' ? $this->context->backend->bytes($raw) : '"' . addcslashes($raw, '"\\') . '"';
        }

        // `sprintf('.. line %s', $node->getStartLine())` — a line number interpolated into the message.
        //
        // Rust only, and it has to say so here. A `Span` carries byte offsets, `SourceFile` exposes no
        // line lookup, and `Support::anchor()` positions a finding rather than rendering a number — so the
        // PHP target has nothing to put in the string. Without this guard it emitted the Rust call into a
        // `.php` file, which *parses*: `support::line_text(..)` reads as a static call on an undefined
        // class and `node.span()` as a concatenation. A file that parses while still containing Rust is
        // the outcome this repository rates worse than one that does not, because it loads and misbehaves.
        if ($expr instanceof MethodCall
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['getLine', 'getStartLine'], true)
            && $expr->var instanceof Variable
            && $expr->var->name === 'node'
        ) {
            if (Transpiler::$target === 'php') {
                throw new Refusal(
                    'a line number interpolated into the message, which the PHP target cannot render: a '
                    . 'Span carries byte offsets and the SDK exposes no line lookup',
                    $line,
                );
            }

            return 'support::line_text(context, node.span())';
        }

        // A `$this->m()` whose whole body returns a literal, which is how an abstract rule lets each
        // subclass name one word of a message it builds for all four of them. Rendered as the literal in
        // argument position rather than folded into the format: the runtime string is the same either way,
        // and leaving the format and the argument count alone is what keeps every other rule's `sprintf`
        // byte-identical.
        $returned = $this->literalReturnedBy($expr);
        if ($returned !== null) {
            return Transpiler::$target === 'php'
                ? $this->context->backend->bytes($returned)
                : '"' . addcslashes($returned, '"\\') . '"';
        }

        $subject = $this->resolve($expr, $line);

        if (Transpiler::$target === 'php') {
            // PHP has no byte-slice-to-string step, so a value that Rust must convert is already a
            // string here; what differs is which helper produces it.
            return match ($subject['kind']) {
                'hint-option', 'hint' => $this->context->backend->call('hint_name', ['$context', $this->operand($subject)]),
                'collected-value', 'bytes', 'class-name' => $this->operand($subject),
                'local-name', 'name-selector', 'name-expr' => $this->context->backend->call('text_of', [$this->operand($subject)]),
                'extends' => $this->context->backend->call('extends_text', ['$context', '$node']),
                // A number a rule counted, put in the message with `%d`. Already a PHP int, so `sprintf` formats
                // it without help — and a configured threshold is the same thing, which a rule quotes back
                // beside the number that crossed it.
                'int', 'config-number' => $this->operand($subject),
                default => throw new Refusal("cannot render a {$subject['kind']} as a message argument", $line),
            };
        }

        return match ($subject['kind']) {
            'hint-option', 'hint' => "support::hint_text(context, {$subject['rust']})",
            'collected-value' => $subject['rust'],
            'local-name' => "String::from_utf8_lossy(support::local_name_text({$subject['rust']}))",
            'bytes', 'class-name' => "String::from_utf8_lossy({$subject['rust']})",
            'name-selector' => "support::selector_text({$subject['rust']})",
            'name-expr' => "support::name_text({$subject['rust']})",
            'extends' => 'support::extends_text(context, node)',
            default => throw new Refusal("cannot render a {$subject['kind']} as a message argument", $line),
        };
    }

    public function translateStatement(Stmt $stmt): void
    {
        if ($stmt instanceof If_) {
            $this->translateIf($stmt);

            return;
        }

        // foreach (<iterable> as $item) { ... }
        if ($stmt instanceof Foreach_) {
            $this->translateForeach($stmt);

            return;
        }

        // `continue;` inside a loop
        if ($stmt instanceof Continue_) {
            if (! $this->context->inLoop) {
                throw new Refusal('continue outside a loop', $stmt->getStartLine());
            }

            $this->context->lines[] = new Stm('continue', [], $this->context->indent);

            return;
        }

        // A collector's terminal statement hands back the datum to record.
        if ($this->context->isCollector && $stmt instanceof Return_) {
            $this->translateCollect($stmt);

            return;
        }

        // Inside an error helper the return value is the finding itself, not a list holding it.
        if ($this->context->inErrorHelper && $stmt instanceof Return_) {
            $this->translateErrorHelperReturn($stmt);

            return;
        }

        // Terminal: return [ ...error... ];  or  $x = RuleErrorBuilder...; return [$x];
        if ($stmt instanceof Return_) {
            // `return [$error];` inside the loop that built it: report here and stop, which is what the original
            // does. Emitted at the return rather than at the assignment, because only the return distinguishes
            // "report the first one and stop" from "collect them all".
            if (($this->context->inLoop || $this->context->inConditionalReport)
                && $this->context->pendingReport !== null
                && $stmt->expr instanceof Array_
                && count($stmt->expr->items) === 1
                && ($only = $stmt->expr->items[0]) !== null
                && $only->value instanceof Variable
                && $only->value->name === $this->context->pendingReport
            ) {
                $this->context->lines[] = $this->reportNode();
                $this->context->lines[] = new Stm('bail', [], $this->context->indent);
                $this->context->reportedInline = true;
                $this->context->pendingReport = null;

                return;
            }

            if ($this->takesTheReturnedErrors($stmt)) {
                return;
            }

            // `return $this->decide(..);` — the rule hands its whole decision to a helper that returns the
            // findings. Nothing above looks at that, so it used to fall through to the bare return below and be
            // *dropped*: the guards translated, the helper's work did not, and the only reason a narrower rule
            // was not emitted is that no message was found either — surfacing much later as "could not find the
            // reported message", which names this transpiler's state and not the cause.
            //
            // Refused where it happens instead. A rule whose message *is* found elsewhere would otherwise emit
            // a plugin missing whatever the helper decides, which is the silent-narrowing shape.
            // Unless a runtime pass stands in for that helper.
            if ($stmt->expr instanceof MethodCall && $this->takeReportingPass($stmt->expr)) {
                return;
            }

            // Unless the helper is a first-match walk over a table this transpiler can derive, in which case
            // the guards are in the table rather than in the body.
            if ($stmt->expr instanceof MethodCall
                && $this->isOwnMethodCall($stmt->expr)
                && $this->takeAncestorSuffixFold($stmt->expr)
            ) {
                return;
            }

            if ($stmt->expr instanceof MethodCall && $this->isOwnMethodCall($stmt->expr)) {
                throw new Refusal(sprintf(
                    'the rule returns whatever %s() decides, and that helper builds the findings rather than '
                    . 'answering a question — so there is nothing here to translate into guards',
                    $this->memberLabel($stmt->expr->name),
                ), $stmt->getStartLine());
            }

            // `return [];` inside a loop is not the trailing fall-through this falls through to. A method's
            // last statement cannot sit in a loop body, so it is a real exit: "one of them matched, stop".
            // `PhpUpgradeImplementsMinPhpVersionInterfaceRule` writes exactly that, and without the bail the
            // loop body came out empty and the rule reported every class the loop existed to let through.
            if ($this->context->loopDepth > 0 && $this->isReturnEmptyArray([$stmt])) {
                $this->context->lines[] = new Stm('bail', [], $this->context->indent);

                return;
            }

            return; // the emitted rule reports once all guards pass
        }

        if ($stmt instanceof Expression && $stmt->expr instanceof Assign) {
            $value = $stmt->expr->expr;

            // $name = $this->something(...);  where a runtime helper answers it. Before the inlining path
            // below, which walks the method's own statements — and a helper stands in for exactly the methods
            // whose statements do not translate, so inlining first refuses inside the method being replaced.
            if ($value instanceof MethodCall
                && $stmt->expr->var instanceof Variable
                && is_string($stmt->expr->var->name)
            ) {
                $answered = $this->resolveCollaboratorCall($value, $stmt->getStartLine());
                if ($answered !== null) {
                    // A helper that *reports* is emitted here rather than bound. Binding it would leave the
                    // call in a local nothing reads  the rule assigns the finding only to collect it, and
                    // collecting is what the original hands back rather than anything a plugin does. The name
                    // is recorded so {@see isReportedErrorBookkeeping()} knows what the collecting refers to.
                    if ($answered['kind'] === 'reports' && is_string($answered['php'] ?? null)) {
                        $this->context->lines[] = new Stm('pass-call', ['call' => $answered['php']], $this->context->indent);
                        $this->context->passReported[$stmt->expr->var->name] = true;
                        $this->context->reportedInline = true;
                        $this->context->reportsThroughPass = true;

                        return;
                    }

                    $this->context->locals[$stmt->expr->var->name] = $answered;

                    return;
                }
            }

            // $error = $this->somethingError(...);  where the helper builds the finding itself.
            if ($this->isOwnMethodCall($value)) {
                $this->inlineErrorHelper($value->name->toString(), $value->getArgs(), $stmt->getStartLine(), $stmt->expr->var);

                return;
            }

            // $messages[] = $m;  where `$m` holds what a reporter already reported. Inert for the same reason
            // the conditional form is: the plugin reported at the call, and the array is what the *original*
            // hands back. Dropping it is not losing a finding  the finding was made where the reporter ran.
            if ($stmt->expr->var instanceof ArrayDimFetch
                && ! $stmt->expr->var->dim instanceof Expr
                && $value instanceof Variable
                && is_string($value->name)
                && isset($this->context->passReported[$value->name])
            ) {
                return;
            }

            // $ruleErrors[] = RuleErrorBuilder::...  — report here and keep looping
            if ($stmt->expr->var instanceof ArrayDimFetch
                && ! $stmt->expr->var->dim instanceof Expr
                && $this->isRuleErrorBuilder($value)
            ) {
                $this->takeMessage($value);
                $this->context->lines[] = $this->reportNode();
                $this->context->reportedInline = true;
                $this->context->reportTaken = true;

                return;
            }

            if ($this->takesThePendingReport($stmt->expr->var, $value)) {
                return;
            }

            // $someList[] = <a node>  — an accumulator being filled with what the loop kept, rather than
            // with findings. Only a count is read from it today, and `countable()` is what allows that.
            if ($stmt->expr->var instanceof ArrayDimFetch
                && ! $stmt->expr->var->dim instanceof Expr
                && $stmt->expr->var->var instanceof Variable
                && is_string($stmt->expr->var->var->name)
                && (($this->context->locals[$stmt->expr->var->var->name]['kind'] ?? null) === 'accumulator'
                    || isset($this->context->listAccumulators[$stmt->expr->var->var->name]))
            ) {
                $this->appendToList($stmt->expr->var->var->name, $value, $stmt->getStartLine());

                return;
            }

            if ($this->isRuleErrorBuilder($value)) {
                $this->takeMessage($value);

                // Inside a loop the trailing report is not where this belongs. The loop's guards exit with
                // `continue`, so a report emitted after the loop runs whichever way those guards went — which is
                // every method, including the ones the rule filtered out. Remembered here and emitted at the
                // `return` that follows, because that return is what says whether the rule stops at the first
                // finding or keeps going.
                if ($this->context->inLoop && $stmt->expr->var instanceof Variable && is_string($stmt->expr->var->name)) {
                    $this->context->pendingReport = $stmt->expr->var->name;

                    return;
                }

                // Outside a loop the trailing report *is* where this belongs, and the emitter writes it from
                // the message just taken. Saying so matters only once something has already reported inline:
                // {@see TranslationContext::owesATrailingReport()}.
                //
                // Only in the rule's own body. A branch check and an inlined helper each report inside their
                // own method and the rule around them may end `return [];` — `NoDynamicNameRule` does, and
                // marking its branches' builders as the tail gave the plugin an unconditional report on every
                // expression it saw. Measured: without this test its emission gains one, which is how the
                // condition was found rather than argued.
                $this->markTheTrailingReport();

                return;
            }

            $this->bindLocal($stmt->expr, $stmt->getStartLine());

            return;
        }

        // `preg_match($pattern, $subject, $matches);` — a match bound through its third argument rather than
        // returned, which is why it arrives as a bare statement. Nothing is emitted: the binding remembers the
        // pattern and the subject, and each read of a group runs the match where it is read. The match is pure,
        // so running it twice costs a little and cannot answer differently.
        if ($stmt instanceof Expression
            && $stmt->expr instanceof FuncCall
            && $stmt->expr->name instanceof Name
            && $stmt->expr->name->toString() === 'preg_match'
        ) {
            $this->bindCaptures($stmt->expr, $stmt->getStartLine());

            return;
        }

        // `++$n;` on a counter. The loop it sits in is already emitted around it, so this is the increment
        // and nothing else — the declaration went in where the counter was bound and the threshold test
        // reads it after the loop closes.
        if ($stmt instanceof Expression
            && ($stmt->expr instanceof PreInc || $stmt->expr instanceof PostInc)
            && $stmt->expr->var instanceof Variable
            && is_string($stmt->expr->var->name)
            && ($this->context->locals[$stmt->expr->var->name]['kind'] ?? null) === 'int'
        ) {
            // Only a counter this transpiler declared, which is the one shape that carries a `php` rendering
            // naming a variable. An integer local folded to its literal has none, and incrementing a literal
            // is not something to emit — it is a rule doing arithmetic this vocabulary does not carry.
            $rendered = $this->context->locals[$stmt->expr->var->name]['php'] ?? null;
            if (! is_string($rendered) || ! str_starts_with($rendered, '$')) {
                throw new Refusal('an increment of something other than a counter', $stmt->getStartLine());
            }

            $this->context->lines[] = new Stm('assign', [
                'target' => substr($rendered, 1),
                'value' => $rendered . ' + 1',
            ], $this->context->indent);

            return;
        }

        // `static $cache = [];` part-way through a helper. Nothing is emitted: a cache is invisible to the
        // answer, and what it stands for is settled by its fill and read back at each use.
        if ($stmt instanceof Static_ && $this->takesACacheStatement($stmt)) {
            return;
        }

        // `try { $x = <a lookup>; } catch (NotFound) { return []; }` — a lookup that throws where it finds
        // nothing, and a rule that declines when it does. {@see bindsThroughACatch()} says why the catch
        // becomes a guard rather than being dropped.
        if ($stmt instanceof TryCatch && $this->bindsThroughACatch($stmt)) {
            return;
        }

        throw new Refusal('statement outside the vocabulary: ' . $this->describe($stmt), $stmt->getStartLine());
    }

    /**
     * A guard either refines a local (emitting a binding) or tests it (emitting an `if ... return`).
     */
    private function translateGuard(Expr $cond, ?string $exit = null): void
    {
        // Refining an instanceof guard into a narrowing binding is only sound when the guard's exit
        // is the plain bail; a `continue` inside a loop must stay a guard. Compare against the
        // backend's bail rather than null, because callers pass it explicitly.
        $exit ??= $this->context->backend->bail();
        if ($exit === $this->context->backend->bail() && $this->tryRefine($cond)) {
            return;
        }

        $this->context->unreachableGuard = null;

        // What the guard's condition established while translating survives it only in the classic shape:
        // `if (! $x instanceof K) { exit; }` exits where the test fails, so the code after it does see a `K`.
        // A compound condition establishes no single kind — `! A && ! B` leaves "A or B" — and the record is
        // rolled back to what stood before it. {@see keepNarrowingsOf()} is the same rule inside a condition.
        $narrowings = $this->context->narrowedKinds;
        $bail = $this->stripOuterParentheses($this->translateCondition($cond));
        if (! $this->narrowsWhenFalse($cond)) {
            $this->context->narrowedKinds = $narrowings;
        }

        if ($bail === 'false') {
            // Dropping a guard widens the rule, so it is only allowed where the guard is *provably*
            // unreachable and the translation said which proof applies. Without one, refuse: a silently
            // widened rule reports what the original filtered out, and nothing downstream can see it.
            if ($this->context->unreachableGuard === null) {
                throw new Refusal('guard translates to a constant with no reason it cannot hold', $cond->getStartLine());
            }

            $this->context->lines[] = new Stm('comment', ['text' => 'guard dropped: ' . $this->context->unreachableGuard], $this->context->indent);
            $this->context->unreachableGuard = null;

            return;
        }

        if ($bail === 'true') {
            // The other direction of the same fold, and never right: a guard that always exits means the rule can
            // never report anything, so emitting it would produce a plugin that loads and does nothing.
            throw new Refusal(
                'a guard that always exits, so the rule could never report: ' . ($this->context->unreachableGuard ?? 'no reason recorded'),
                $cond->getStartLine(),
            );
        }

        // An identical guard immediately before this one has already decided the same question, so emitting it
        // again is dead weight in the contract. It happens when a helper forwards to the one that decides and
        // both check their argument: `ForwardingHelperRule` emitted
        // `Support::isName(Support::nthExpression($context, $node, 0))` twice in a row, and analysing the
        // generated plugins is what surfaced it — PHPStan proved the second redundant.
        //
        // Only an *adjacent* duplicate, and only at the same indent and exit. Every condition the vocabulary
        // emits is a pure `Support::` predicate over the node, so between two adjacent tests of the same text
        // nothing can have changed; with a statement in between, something could have.
        $previous = $this->context->lines === [] ? null : $this->context->lines[count($this->context->lines) - 1];
        if ($previous instanceof Stm && $previous->kind === 'guard'
            && $previous->indent === $this->context->indent
            && ($previous->args['exit'] ?? null) === $exit
        ) {
            $already = $this->unwrap($previous->args['condition'] ?? '');
            $here = $this->unwrap($bail);

            if ($already === $here) {
                return;
            }

            // And the same question as the *left* half of this one. A guard's condition is the *negated* test —
            // `!(A)` exits unless A holds — so a chain of helpers each re-checking their argument emits `!(A)`
            // and then `!(A && B)`. Past the first, A is true, so the second is `!(B)`; PHPStan reads the
            // untouched form as a conjunct that cannot be false.
            $establishedTest = $this->negatedTest($already);
            $hereTest = $this->negatedTest($here);
            if ($establishedTest !== null && $hereTest !== null
                && str_starts_with($hereTest, $establishedTest . ' && ')
            ) {
                $bail = '!(' . substr($hereTest, strlen($establishedTest . ' && ')) . ')';
            }
        }

        $this->context->lines[] = new Stm('guard', ['condition' => $bail, 'exit' => $exit], $this->context->indent);
    }

    /**
     * The test inside a guard's `!( .. )`, unwrapped, or null when the condition is not that shape.
     *
     * A guard exits when its condition holds, so the condition a rule's `if (! $x) { return []; }` becomes is
     * the negation of what the rule is asking. Comparing two guards means comparing what they *ask*.
     */
    private function negatedTest(string $condition): ?string
    {
        $condition = trim($condition);
        if (! str_starts_with($condition, '!(') || ! str_ends_with($condition, ')')) {
            return null;
        }

        return $this->unwrap(substr($condition, 1));
    }

    /**
     * A condition with every fully-wrapping parenthesis removed, for comparing one guard against another.
     *
     * `stripOuterParentheses()` is deliberately conservative about what it rewrites; this only ever feeds a
     * comparison, so it can take them all off. Inlining leaves six layers on a chained predicate, and two
     * conditions that differ only in those are the same question.
     */
    private function unwrap(string $condition): string
    {
        $condition = trim($condition);
        while (str_starts_with($condition, '(') && str_ends_with($condition, ')')) {
            $depth = 0;
            $wraps = true;
            foreach (str_split(substr($condition, 0, -1)) as $character) {
                $depth += $character === '(' ? 1 : ($character === ')' ? -1 : 0);
                if ($depth === 0) {
                    $wraps = false;

                    break;
                }
            }

            if (! $wraps) {
                break;
            }

            $condition = trim(substr($condition, 1, -1));
        }

        return $condition;
    }

    /**
     * `! $x instanceof K { return []; }` -> a narrowing let-binding, when K has a refinement.
     *
     * @phpstan-impure declares the binding it refines into
     */
    private function tryRefine(Expr $cond): bool
    {
        if (! $cond instanceof BooleanNot || ! $cond->expr instanceof Instanceof_) {
            return false;
        }

        $instanceof = $cond->expr;
        if (! $instanceof->class instanceof Name) {
            return false;
        }

        $wanted = $this->resolveClassName($instanceof->class);
        if (! isset(Vocabulary::REFINEMENTS[$wanted])) {
            return false;
        }

        $refinement = Vocabulary::REFINEMENTS[$wanted];

        $subject = $this->resolve($instanceof->expr, $instanceof->getStartLine());
        if ($subject['kind'] !== 'expr') {
            return false;
        }

        $bind = $this->freshName($instanceof->expr, $wanted);
        $adapter = $refinement['adapter'];
        // The bail, not {@see bindingExit()}: a refinement is only reached where the guard it replaces
        // exits with one, so what the original does when the narrowing fails is already known here.
        $this->context->lines[] = new Stm('bind-adapter', [
            'bind' => $bind,
            'adapter' => $adapter,
            'subject' => $this->operand($subject),
            'exit' => $this->context->backend->bail(),
        ], $this->context->indent);

        if (isset($refinement['field'])) {
            // The binding *is* the field, so record it under the property the rule will read.
            $this->rememberRefined($instanceof->expr, [$refinement['field'] => [$bind, 'expr', '$' . $bind]]);

            return true;
        }

        $fields = [];
        foreach ($refinement['fields'] as $property => $spec) {
            [$template, $kind] = $spec;
            // Three elements, unconditionally. The guard here used to be `isset($spec[2])`, and PHPStan
            // answered both ways when it was rewritten: the offset "might not exist" against the declared
            // `2?: string`, then "always exists" against the constant's real contents. The second is the
            // measurement — `REFINEMENTS` has one `fields` row and both of its specs carry the selector.
            $entry = [
                str_replace('{bind}', $bind, $template),
                $kind,
                str_replace('{bind}', '$' . $bind, $spec[2]),
            ];

            $fields[$property] = $entry;
        }

        $this->rememberRefined($instanceof->expr, $fields);

        return true;
    }

    /**
     * Records that the given PHP expression has been narrowed, so later reads of its properties
     * resolve to the binding. Keyed by the PHP source shape, so both `$node->var` and the local
     * that aliases it see the refinement.
     * @param array<string, array{0: string, 1: string, 2?: string}> $fields
     */
    private function rememberRefined(Expr $subject, array $fields): void
    {
        $key = $this->exprKey($subject);
        $this->context->refinements[$key] = $fields;

        // A local that aliases this expression inherits the refinement.
        foreach ($this->context->locals as $name => $descriptor) {
            if (($descriptor['key'] ?? null) === $key) {
                $this->context->locals[$name]['fields'] = $fields;
            }
        }
    }

    private function exprKey(Expr $expr): string
    {
        if ($expr instanceof Variable && is_string($expr->name)) {
            $local = $this->context->locals[$expr->name] ?? null;

            return $local['key'] ?? ('$' . $expr->name);
        }

        if ($expr instanceof PropertyFetch && $expr->var instanceof Variable) {
            return $this->exprKey($expr->var) . '->' . $this->memberName($expr->name, $expr->getStartLine());
        }

        return 'object#' . spl_object_id($expr);
    }

    /**
     * The given name, or the next free variant of it, so a second binding cannot shadow the first.
     *
     * An argument binding is named from the argument's *index*, which is a fact about the argument and not
     * about where it was read — so a rule reading `getArgs()[0]->value` twice bound `$arg_value` twice, the
     * second shadowing the first, and every later read of either answered the second.
     * `NoSetClassServiceDuplicationRule` compares two such reads for inequality: the emitted plugin compared
     * `$arg_value` with itself, which is constantly true, so the guard requiring a match never fired and the
     * rule reported on every pair it saw.
     *
     * A rename rather than a refusal, and that is safe here for a reason the shape gives: the binding's name
     * is recorded on the local's descriptor, so later reads render from the descriptor rather than from the
     * name. The key is the binding too, so two bindings cannot share a refinement either.
     */
    private function unusedBindName(string $preferred): string
    {
        $taken = [];
        foreach ($this->context->lines as $statement) {
            $bind = $statement->args['bind'] ?? $statement->args['target'] ?? null;
            if (is_string($bind)) {
                $taken[$bind] = true;
            }
        }

        if (! isset($taken[$preferred])) {
            return $preferred;
        }

        $suffix = 2;
        while (isset($taken[$preferred . $suffix])) {
            ++$suffix;
        }

        return $preferred . $suffix;
    }

    /**
     * Emits `$local = <value>;` and refuses a name this rule's emission already declares.
     *
     * A value helper inlined twice re-derives its locals from the same expression shapes, so the second
     * declaration shadows the first and every later read answers the second value.
     * `NoSetClassServiceDuplicationRule` calls one helper on two receivers and compares the results: the
     * emitted plugin compared the *same* local with itself, which is constantly true, so the guard that
     * exists to require a match never fired and the rule reported on every pair it saw.
     *
     * That is the failure this repository rates worst — it parses, it runs, and it is confidently wrong —
     * and nothing downstream sees it: the census records an emission, no snapshot exists yet, and a
     * differential only diverges on inputs nobody has written.
     *
     * A refusal rather than a rename, because renaming is a guess about which later read meant which value.
     */
    private function declareLocal(string $local, string $value, int $line): void
    {
        foreach ($this->context->lines as $statement) {
            if ($statement->kind === 'declare' && ($statement->args['target'] ?? null) === $local) {
                throw new Refusal(
                    "a second local named \${$local}, which would shadow the first: an inlined helper called "
                    . 'twice cannot share one name, and later reads would all answer the last value',
                    $line,
                );
            }
        }

        $this->context->lines[] = new Stm('declare', ['target' => $local, 'value' => $value], $this->context->indent);
    }

    private function freshName(Expr $subject, string $kind): string
    {
        // `'value'` for a computed name, which is what the `Variable` arm beside it already does for the
        // same reason: this is the name of a generated local, so it has to be *a* name rather than the
        // node's own.
        $base = $subject instanceof PropertyFetch ? ($this->identifierName($subject->name) ?? 'value')
            : ($subject instanceof Variable && is_string($subject->name) ? $subject->name : 'value');

        $short = substr($kind, (int) strrpos('\\' . $kind, '\\'));
        ++$this->context->bindCounter;

        return Emitter::snake($base) . '_' . Emitter::snake($short) . ($this->context->bindCounter > 1 ? (string) $this->context->bindCounter : '');
    }

    /** A collector skips a node by returning null, where a rule returns an empty array.
     * @param Stmt[] $stmts */
    private function isReturnNull(array $stmts): bool
    {
        if (count($stmts) !== 1) {
            return false;
        }

        $only = $stmts[0];

        return $only instanceof Return_
            && $only->expr instanceof ConstFetch
            && strtolower($only->expr->name->toString()) === 'null';
    }

    /**
     * @param Stmt[] $stmts
     */
    private function isReturnEmptyArray(array $stmts): bool
    {
        if (count($stmts) !== 1) {
            return false;
        }

        $only = $stmts[0];

        return $only instanceof Return_
            && $only->expr instanceof Array_
            && $only->expr->items === [];
    }

    /**
     * `if (COND) { $x = A; } else { $x = B; }` bound as one name, or false when it is not that shape.
     *
     * A ternary written long, and three corpus rules write it: a static call's receiver is a resolved name
     * when the class is written and a rendered type when it is not, and the message quotes whichever it was.
     * Nothing is emitted — the name is bound to a conditional expression, the same way every other local is
     * bound to whatever it stands for.
     *
     * Both branches have to assign the *same* name, and both values have to be text. A name bound to two
     * different kinds would be a descriptor whose kind depends on a runtime branch, which is not a thing the
     * rest of the translation can read.
     */
    private function bindConditionalValue(If_ $stmt): bool
    {
        $else = $stmt->else;
        if ($stmt->elseifs !== [] || ! $else instanceof Else_ || count($stmt->stmts) !== 1 || count($else->stmts) !== 1) {
            return false;
        }

        $then = $this->assignedName($stmt->stmts[0]);
        $otherwise = $this->assignedName($else->stmts[0]);
        if ($then === null || $then !== $otherwise) {
            return false;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a value bound by a branch, which only the PHP target carries', $stmt->getStartLine());
        }

        $line = $stmt->getStartLine();
        /** @var Expression $thenStatement */
        $thenStatement = $stmt->stmts[0];
        /** @var Expression $elseStatement */
        $elseStatement = $else->stmts[0];
        /** @var Assign $thenAssign */
        $thenAssign = $thenStatement->expr;
        /** @var Assign $elseAssign */
        $elseAssign = $elseStatement->expr;

        // Both sides read as text, through the same reduction a name-taking helper argument goes through: a
        // written name and a rendered type are both strings by the time the message quotes one.
        //
        // **`--from-config` does not lift this, tested.** A consumer's container holds a concrete value for
        // `%treatPhpDocTypesAsCertain%`, so the natural thought is that the branch folds for that consumer
        // and `UselessCastRule` emits. It does not: run with `--from-config=.` the rule refuses here
        // unchanged, because a configured value is carried as a *constructor parameter* rather than a
        // transpile-time constant. That is the right design -- folding would bake one project's value into a
        // plugin that also advertises the parameter -- so the route arrives back at the same question it was
        // trying to avoid: whether a plugin may decline to carry a rule's non-default configuration.
        //
        // **Text is the whole of what this binding carries, and a refusal here has to say so.** An arm that
        // does not reduce refused with `cannot read a <kind> as a name`, which names the reader rather than
        // the shape: `UselessCastRule` binds `$expressionType` from a branch on `treatPhpDocTypesAsCertain`
        // and then asks `isSuperTypeOf($expressionType)` of it, so even an arm that *did* render would be
        // bound as text and answer a type question wrongly. The first obstacle read as a missing renderer
        // and is a limit of the binding, which is a different thing to build.
        try {
            $first = $this->nameText($this->resolve($thenAssign->expr, $line), $line);
            $second = $this->nameText($this->resolve($elseAssign->expr, $line), $line);
        } catch (Refusal $refusal) {
            throw new Refusal(sprintf(
                'a value bound by a branch, which this carries as text only: %s. A local bound here is a '
                . 'string, so a rule that also asks a type question of it needs the branch translated rather '
                . 'than folded',
                $refusal->getMessage(),
            ), $line);
        }

        $this->context->locals[$then] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'bytes',
            'php' => '(' . $this->translateCondition($stmt->cond) . ' ? ' . $first . ' : ' . $second . ')',
        ];

        return true;
    }

    /**
     * `if (str_contains($x, SEP)) { $x = <the part after the last SEP>; }` — a name cut down to its last
     * segment.
     *
     * The same question {@see lastNameSegmentHelper()} answers for a helper written to ask it, in the
     * spelling a rule uses when it asks inline. `NoServiceSameNameSetClassRule` writes it to turn
     * `App\Some\Service` into `Service` for its message.
     *
     * The condition is redundant once the answer is `last_name_segment()`, which returns the whole string
     * where there is no separator — so the fold drops it rather than rendering a ternary. Sound only because
     * the two agree on that case, which is why the separator has to be the same literal on both sides and
     * the subject the same variable in all three places.
     */
    private function takesTheLastSegment(If_ $stmt): bool
    {
        if ($stmt->elseifs !== [] || $stmt->else instanceof Else_ || count($stmt->stmts) !== 1) {
            return false;
        }

        $name = $this->assignedName($stmt->stmts[0]);
        $condition = $stmt->cond;
        if ($name === null
            || ! $condition instanceof FuncCall
            || ! $condition->name instanceof Name
            || $condition->name->toString() !== 'str_contains'
            || count($condition->getArgs()) !== 2
            || ! $this->isNamedVariable($condition->getArgs()[0]->value, $name)
        ) {
            return false;
        }

        /** @var Expression $statement */
        $statement = $stmt->stmts[0];
        /** @var Assign $assign */
        $assign = $statement->expr;
        $line = $stmt->getStartLine();
        $separator = $this->rawStringLiteral($condition->getArgs()[1]->value, $line);
        if ($separator !== '\\' || ! $this->takesTheTailAfterTheLast($assign->expr, $name, $separator, $line)) {
            return false;
        }

        $current = $this->context->locals[$name] ?? null;
        if ($current === null) {
            return false;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal("a name's last segment, which only the PHP target carries", $line);
        }

        $this->context->locals[$name] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'bytes',
            'php' => $this->context->backend->call('last_name_segment', [$this->nameText($current, $line)]),
        ];

        return true;
    }

    /** Whether an expression is `Strings::after($<name>, <separator>, -1)`, Nette's "after the last". */
    private function takesTheTailAfterTheLast(Expr $expr, string $name, string $separator, int $line): bool
    {
        if (! $expr instanceof StaticCall
            || ! $expr->class instanceof Name
            || $expr->class->getLast() !== 'Strings'
            || $this->memberName($expr->name, $line) !== 'after'
            || count($expr->getArgs()) !== 3
            || ! $this->isNamedVariable($expr->getArgs()[0]->value, $name)
        ) {
            return false;
        }

        try {
            $written = $this->rawStringLiteral($expr->getArgs()[1]->value, $line);
        } catch (Refusal) {
            return false;
        }

        $offset = $expr->getArgs()[2]->value;

        return $written === $separator
            && $offset instanceof UnaryMinus
            && $offset->expr instanceof Int_
            && $offset->expr->value === 1;
    }

    /** Whether an expression is exactly this local, read by name. */
    private function isNamedVariable(Expr $expr, string $name): bool
    {
        return $expr instanceof Variable && $expr->name === $name;
    }

    /**
     * What a binding does when the navigation it depends on answers nothing.
     *
     * Inside a loop that is `continue`, and it has to be: the original's guard on the produced value is
     * `continue` too — `AvoidFeatureSetAttributeInRectorRule` writes `if (! is_string($attributeName))
     * continue;` — so a `return` there abandons every later call in the same class where the original moves
     * to the next one. That shipped: a `setAttribute()` written with no arguments made the emitted plugin
     * stop looking, and the snapshot carried the `return` for as long as no example held one.
     *
     * Outside a loop the bail is right, because there the original's guard leaves the rule as well.
     */
    private function bindingExit(): string
    {
        return $this->context->inLoop ? 'continue;' : $this->context->backend->bail();
    }

    /**
     * A subtree search whose filter is a closure, emitted as the loop that filter describes.
     *
     * The closure itself cannot be carried — an emitted plugin holds no php-parser callbacks — but its
     * *body* is a guard chain, which is the shape {@see predicateFromStatements()} already folds for an
     * inlined helper. So the first guard is read for the kind to search, the parameter is bound to the found
     * node, and the rest of the body becomes the loop's condition:
     *
     * ```php
     * $found_x = null;
     * foreach (Support::findKind($context, <within>, ['StaticMethodCall']) as $candidate_x) {
     *     if (<the rest of the closure>) {
     *         $found_x = $candidate_x;
     *         break;
     *     }
     * }
     * ```
     *
     * The first guard has to be the narrowing one, because that is what says which kinds to search. Anything
     * else refuses by name — a closure that captures by reference, takes no parameter, or opens with a
     * question rather than a narrowing is a different feature and says so.
     *
     * @return Descriptor
     */
    private function searchFilteredByAClosure(Expr $closure, string $within, int $line, bool $every = false): array
    {
        if (! $closure instanceof Closure || count($closure->params) !== 1 || $closure->uses !== []) {
            throw new Refusal('a search filter that is not a plain one-parameter closure', $line);
        }

        $parameter = $closure->params[0]->var;
        if (! $parameter instanceof Variable || ! is_string($parameter->name)) {
            throw new Refusal('a search filter whose parameter is not a simple variable', $line);
        }

        $statements = $closure->stmts;
        $narrowing = $statements[0] ?? null;
        if (! $narrowing instanceof If_
            || ! $narrowing->cond instanceof BooleanNot
            || ! $narrowing->cond->expr instanceof Instanceof_
            || ! $narrowing->cond->expr->class instanceof Name
            || ! $this->returnsFalse($narrowing->stmts)
        ) {
            throw new Refusal(
                'a search filter that does not open by narrowing to one node class, which is what says '
                . 'which kinds to search for',
                $line,
            );
        }

        $searched = $this->resolveClassName($narrowing->cond->expr->class);
        $kinds = Vocabulary::SEARCHABLE[$searched]
            ?? throw new Refusal("no searchable node kind mapped for {$searched}", $line);

        // Numbered, and the counter never goes back: two searches in one rule are two loops, and reusing a
        // name across them hides a leak rather than saving one. A filter may hold a search of its own too.
        $slot = 'found_' . $this->context->searchDepth;
        $candidate = 'candidate_' . $this->context->searchDepth;
        ++$this->context->searchDepth;

        $saved = $this->context->locals[$parameter->name] ?? null;
        $this->context->locals[$parameter->name] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'found-node',
            'key' => '$' . $candidate,
            'php' => '$' . $candidate,
            ...(count($kinds) === 1 ? ['as' => $kinds[0]] : []),
        ];

        // A filter has to fold to one expression, and this is where that is checked. Its statements cannot
        // simply be moved into the loop: `NoServiceAutowireDuplicateRule`'s second filter reads
        // `$node->getArgs()[0]` *after* an earlier guard has already answered `true` for a call with no
        // arguments, so the binding's own null exit would answer for that call first — the port went silent
        // on `autowire()` with no arguments, which is the common case. Moving them inside the loop was
        // written, run, and read before this replaced it.
        $before = count($this->context->lines);

        try {
            $condition = $this->predicateFromStatements(
                array_slice($statements, 1),
                'a search filter',
                $line,
            );
        } finally {
            if ($saved === null) {
                unset($this->context->locals[$parameter->name]);
            } else {
                $this->context->locals[$parameter->name] = $saved;
            }
        }

        foreach (array_slice($this->context->lines, $before) as $statement) {
            if ($statement instanceof Stm) {
                throw new Refusal(sprintf(
                    'a search filter that needs a %s statement, whose position decides the answer: it would '
                    . 'run before the guards written above it',
                    $statement->kind,
                ), $line);
            }
        }

        $found = 'Support::findKind($context, ' . $within . ", ['" . implode("', '", $kinds) . "'])";
        $this->context->lines[] = new Stm($every ? 'declare-list' : 'declare-null', ['target' => $slot], $this->context->indent);
        $this->context->lines[] = new Stm('foreach-open', ['iterable' => $found, 'variable' => $candidate], $this->context->indent);
        $this->context->indent += 4;

        // `if (<condition>) { .. }` rather than the inverted guard, because a guard is a statement that
        // *exits* — {@see refuseAHoistedExit()} reads the kind, and a loop hoisted into a predicate position
        // would have refused on its own filter. The rendering is the same shape either way.
        $this->context->lines[] = new Stm('if-open', ['condition' => $condition], $this->context->indent);
        $this->context->indent += 4;
        $this->context->lines[] = new Stm($every ? 'append' : 'assign', ['target' => $slot, 'value' => '$' . $candidate], $this->context->indent);
        if (! $every) {
            $this->context->lines[] = new Stm('break', [], $this->context->indent);
        }

        $this->context->indent -= 4;
        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
        $this->context->indent -= 4;
        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);

        $descriptor = [
            'rust' => self::PHP_ONLY,
            'kind' => $every ? 'found-nodes' : 'found-node',
            'key' => '$' . $slot,
            'php' => '$' . $slot,
        ];

        if (count($kinds) === 1 && ! $every) {
            $descriptor['as'] = $kinds[0];
        }

        return $descriptor;
    }

    /**
     * Whether a branch's whole body is `return false;`, which is a search filter declining a node.
     *
     * @param array<Stmt> $statements
     */
    /**
     * `array_any(<a node list>, fn ($x) => <predicate>)`, or null when the first argument is not one.
     *
     * The same combinator the string form emits, with the parameter bound to the item kind
     * {@see Vocabulary::ITERABLES} names for that list rather than to `bytes`. PHP target only: the Rust arm
     * renders `.iter().copied()`, a byte-slice idiom rather than a node one.
     *
     * @param array<Arg> $args
     */
    private function nodeListCombinator(string $name, array $args, int $line): ?string
    {
        $closure = $args[1]->value;
        if (! $closure instanceof ArrowFunction
            || count($closure->params) !== 1
            || ! $closure->params[0]->var instanceof Variable
            || ! is_string($closure->params[0]->var->name)
        ) {
            return null;
        }

        try {
            $list = $this->resolve($args[0]->value, $line);
        } catch (Refusal) {
            return null;
        }

        $iterable = Vocabulary::ITERABLES[$list['kind']] ?? null;
        if ($iterable === null || ! isset($iterable['phpIter'])) {
            return null;
        }

        $phpIter = $iterable['phpIter'];
        $item = $iterable['item'];

        if (Transpiler::$target !== 'php') {
            throw new Refusal("{$name}() over a node list, which only the PHP target carries", $line);
        }

        $parameter = $closure->params[0]->var->name;
        $saved = $this->context->locals;
        $savedLiterals = $this->context->literals;
        unset($this->context->literals[$parameter]);

        try {
            // `$element`, not `$item`: {@see foreachAsAny()} names its own bound variable `item` at depth 0,
            // and a nested combinator inside this one would shadow it. Its depth counter is a parameter it
            // threads itself, so it cannot see a combinator that started here.
            $this->context->locals[$parameter] = [
                'rust' => self::PHP_ONLY,
                'kind' => $item,
                'key' => '$element',
                'php' => '$element',
            ];
            $predicate = $this->translateCondition($closure->expr);
        } finally {
            $this->context->locals = $saved;
            $this->context->literals = $savedLiterals;
        }

        return $this->context->backend->call($name === 'array_any' ? 'any_of' : 'all_of', [
            str_replace('{rust}', $this->operand($list), $phpIter),
            "static fn (\$element): bool => {$predicate}",
        ]);
    }

    /**
     * `?T helper($call, $scope)` that walks a receiver chain for a call named X, then reads that call.
     *
     *     $current = $call;
     *     while ($current instanceof MethodCall) {
     *         if (NamingHelper::isName($current->name, 'set')) { return $this->readIt($current, $scope); }
     *         $current = $current->var;
     *     }
     *
     *     return null;
     *
     * The walk is `Support::chainedCallNamed()`, so what remains is the *read* -- the `return` inside the
     * loop, translated with the loop variable bound to the found call.
     *
     * The binding carries `as`, and that is the whole difference between this working and not. The `while`
     * condition *is* a narrowing: every node the body sees is a method call. Bound without it the inner
     * helper reads `->getArgs()` of a bare `expr`, the field lookup falls back to the hook node, and the
     * refusal reads "no argument list on a Closure node" -- naming the hook rather than the loss. Found by
     * probing `bindParameters()` on a rule that already works, which binds `as=MethodCall` for exactly this
     * reason.
     *
     * @param array<Arg> $args
     *
     * @return RecordField|null
     */
    private function receiverChainSearchHelper(ClassMethod $helper, array $args, int $line): ?array
    {
        $statements = $helper->stmts ?? [];
        if (count($statements) !== 3
            || count($args) < 1
            || ! $statements[0] instanceof Expression
            || ! $statements[0]->expr instanceof Assign
            || ! $statements[0]->expr->var instanceof Variable
            || ! is_string($statements[0]->expr->var->name)
            || ! $statements[1] instanceof While_
            || ! $this->isReturnNull([$statements[2]])
        ) {
            return null;
        }

        $cursor = $statements[0]->expr->var->name;
        $parameter = $this->parameterNameAt($helper, 0);
        if ($parameter === null
            || ! $statements[0]->expr->expr instanceof Variable
            || $statements[0]->expr->expr->name !== $parameter
        ) {
            return null;
        }

        $loop = $statements[1];
        if (! $this->walksWhileMethodCall($loop->cond, $cursor) || count($loop->stmts) !== 2) {
            return null;
        }

        $sought = $this->chainSearchName($loop->stmts[0], $cursor);
        if ($sought === null || ! $this->stepsToTheReceiver($loop->stmts[1], $cursor)) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a receiver-chain search, which only the PHP target carries', $line);
        }

        $subject = $this->resolve($args[0]->value, $line);
        $found = 'chain_' . $this->context->searchDepth;
        ++$this->context->searchDepth;

        $this->context->lines[] = new Stm('assign', [
            'target' => $found,
            'value' => 'Support::chainedCallNamed($context, ' . $this->operand($subject) . ', '
                . $this->context->backend->bytes($sought) . ')',
        ], $this->context->indent);

        $saved = $this->context->locals[$cursor] ?? null;
        $this->context->locals[$cursor] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'expr',
            'key' => '$' . $found,
            'php' => '$' . $found,
            'as' => 'MethodCall',
        ];

        $guard = $loop->stmts[0];
        $returned = $guard instanceof If_ ? ($guard->stmts[0] ?? null) : null;
        if (! $returned instanceof Return_ || ! $returned->expr instanceof Expr) {
            return null;
        }

        try {
            $descriptor = $this->resolve($returned->expr, $line);

            // Narrowed to the keys this producer's return shape allows. `resolve()` answers the wider
            // descriptor every reader uses, and `key` in particular is a caching handle rather than part of
            // the value -- carrying it here makes the shape unsealed for no benefit.
            return ['rust' => $descriptor['rust'], 'kind' => $descriptor['kind']]
                + (isset($descriptor['php']) ? ['php' => $descriptor['php']] : [])
                + (isset($descriptor['as']) ? ['as' => $descriptor['as']] : []);
        } finally {
            if ($saved === null) {
                unset($this->context->locals[$cursor]);
            } else {
                $this->context->locals[$cursor] = $saved;
            }
        }
    }

    /** `while ($cursor instanceof MethodCall)` */
    private function walksWhileMethodCall(Expr $condition, string $cursor): bool
    {
        return $condition instanceof Instanceof_
            && $condition->expr instanceof Variable
            && $condition->expr->name === $cursor
            && $condition->class instanceof Name
            && $this->resolveClassName($condition->class) === MethodCall::class;
    }

    /** `if (<isName>($cursor->name, 'x')) { return ..; }` — the name the walk is looking for. */
    private function chainSearchName(Stmt $statement, string $cursor): ?string
    {
        if (! $statement instanceof If_
            || count($statement->stmts) !== 1
            || ! $statement->stmts[0] instanceof Return_
            || ! $statement->stmts[0]->expr instanceof Expr
        ) {
            return null;
        }

        $test = $statement->cond;
        $arguments = $test instanceof StaticCall || $test instanceof MethodCall ? $test->getArgs() : [];
        if (count($arguments) !== 2
            || ! $arguments[0]->value instanceof PropertyFetch
            || ! $arguments[0]->value->var instanceof Variable
            || $arguments[0]->value->var->name !== $cursor
            || $this->identifierName($arguments[0]->value->name) !== 'name'
        ) {
            return null;
        }

        try {
            return $this->rawStringLiteral($arguments[1]->value, $statement->getStartLine());
        } catch (Refusal) {
            return null;
        }
    }

    /** `$cursor = $cursor->var;` — one step outwards along the chain. */
    private function stepsToTheReceiver(Stmt $statement, string $cursor): bool
    {
        return $statement instanceof Expression
            && $statement->expr instanceof Assign
            && $statement->expr->var instanceof Variable
            && $statement->expr->var->name === $cursor
            && $statement->expr->expr instanceof PropertyFetch
            && $statement->expr->expr->var instanceof Variable
            && $statement->expr->expr->var->name === $cursor
            && $this->identifierName($statement->expr->expr->name) === 'var';
    }

    /** The name of the helper's parameter at this position, or null when it has none there. */
    private function parameterNameAt(ClassMethod $helper, int $index): ?string
    {
        $variable = $helper->params[$index]->var ?? null;

        return $variable instanceof Variable && is_string($variable->name) ? $variable->name : null;
    }

    /**
     * `->name` on a call or a name node, compared against a literal.
     *
     * A *namespaced* literal cannot match a name as written unless the file imported it, so that case follows
     * the imports the way PHPStan's own name resolution does. `use function Symfony\...\param;` then
     * `param(..)` is written `param`, and the port matched only the fully qualified spelling until this.
     *
     * A bare literal keeps comparing as written, which is what every other site does: of the 21 `nameEquals`
     * calls in the emitted corpus, two compare against a namespaced literal — both `Livewire\invade` — and
     * their pairs still agree with PHPStan after the change.
     *
     * @param Descriptor $subject
     */
    private function nameExprEquals(array $subject, string $literal): string
    {
        if (str_contains($literal, '\\') && Transpiler::$target === 'php') {
            return $this->context->backend->call('resolved_name_equals', [
                '$context',
                $this->operand($subject),
                $this->context->backend->bytes($literal),
            ]);
        }

        return $this->context->backend->call('name_equals', [
            $this->operand($subject),
            $this->context->backend->bytes($literal),
        ]);
    }

    /**
     * Whether a branch's whole body is `return false;`, which is a search filter declining a node.
     *
     * @param array<Stmt> $statements
     */
    private function returnsFalse(array $statements): bool
    {
        return count($statements) === 1
            && $statements[0] instanceof Return_
            && $statements[0]->expr instanceof ConstFetch
            && strtolower($statements[0]->expr->name->toString()) === 'false';
    }

    /** The variable a statement assigns, when it is a plain assignment to a simple name. */
    private function assignedName(Stmt $stmt): ?string
    {
        return $stmt instanceof Expression
            && $stmt->expr instanceof Assign
            && $stmt->expr->var instanceof Variable
            && is_string($stmt->expr->var->name)
                ? $stmt->expr->var->name
                : null;
    }

    private function isFlagAssignment(Stmt $stmt): bool
    {
        return $stmt instanceof Expression
            && $stmt->expr instanceof Assign
            && $stmt->expr->var instanceof Variable
            && is_string($stmt->expr->var->name)
            && ($this->context->locals[$stmt->expr->var->name]['kind'] ?? null) === 'bool'
            && $this->isBooleanLiteral($stmt->expr->expr) !== null;
    }

    /**
     * `if (COND) { ..; continue; }` where the block's every path ends the iteration.
     *
     * `NoStringInGetSubscribedEventsRule` writes six statements whose net effect is `continue`:
     *
     * ```php
     * if ($arrayItem->key instanceof ClassConstFetch) {
     *     $classConstFetch = $arrayItem->key;
     *     if ($classConstFetch->class instanceof Expr) { continue; }
     *     if ($classConstFetch->class->toString() === SymfonyClass::FORM_EVENTS) { continue; }
     *     if ($classConstFetch->name instanceof Expr) { continue; }
     *     if ($classConstFetch->name->toString() === 'class') { continue; }
     *     continue;
     * }
     * ```
     *
     * The trailing bare `continue` is unconditional, so the four guards above it decide nothing: every path
     * through the block ends the iteration whatever they answer. That is an upstream quirk rather than a
     * shape worth translating — the rule skips *every* class-constant key, and the four tests read as though
     * it skipped only some.
     *
     * This is an exact simplification, not an approximation, and the proof is local: the block ends in an
     * unconditional `continue`, and every statement before it either binds a local nothing outside the block
     * reads or is itself a guard whose only body is `continue`. A statement that could report, assign
     * outside, or exit the rule is not accepted, so the fold cannot swallow one.
     */
    private function alwaysEndsTheIteration(If_ $stmt): bool
    {
        if ($stmt->elseifs !== [] || $stmt->else instanceof Else_ || count($stmt->stmts) < 2) {
            return false;
        }

        $last = $stmt->stmts[count($stmt->stmts) - 1];
        if (! $last instanceof Continue_ || $last->num instanceof Expr) {
            return false;
        }

        foreach (array_slice($stmt->stmts, 0, -1) as $statement) {
            $binds = $statement instanceof Expression && $statement->expr instanceof Assign;
            $guards = $statement instanceof If_
                && $statement->elseifs === []
                && ! $statement->else instanceof Else_
                && count($statement->stmts) === 1
                && $statement->stmts[0] instanceof Continue_
                && ! $statement->stmts[0]->num instanceof Expr;

            if (! $binds && ! $guards) {
                return false;
            }
        }

        if (! $this->context->inLoop) {
            throw new Refusal('a block ending in continue outside a loop', $stmt->getStartLine());
        }

        $this->translateGuard($stmt->cond, 'continue;');

        return true;
    }

    /**
     * `if (COND) { $flag = <literal>; continue; }` — a flag the loop carries, and the item it was set on.
     *
     * The flag machinery already takes `if (COND) { $flag = ..; }`; the `continue` is what makes this a
     * different statement rather than the same one, because the rest of the body must not run for that item.
     * Both halves are emitted as written — a boolean local and a `continue` are ordinary PHP, and the loop
     * carrying state across iterations needs nothing from this transpiler beyond not refusing it.
     *
     * Only a bare `continue`, and only in a loop: {@see translateIf()} refuses one outside a loop where it
     * would leave the hook, and this borrows that check by asking the same question first.
     */
    private function setsAFlagAndEndsTheIteration(If_ $stmt): bool
    {
        if ($stmt->elseifs !== [] || $stmt->else instanceof Else_ || count($stmt->stmts) !== 2) {
            return false;
        }

        [$assignment, $ending] = $stmt->stmts;
        if (! $this->isFlagAssignment($assignment)
            || ! $ending instanceof Continue_
            || $ending->num instanceof Expr
        ) {
            return false;
        }

        if (! $this->context->inLoop) {
            throw new Refusal('a flag set and a continue outside a loop', $stmt->getStartLine());
        }

        $this->context->lines[] = new Stm('if-open', ['condition' => $this->translateCondition($stmt->cond)], $this->context->indent);
        $this->context->indent += 4;
        $this->translateStatement($assignment);
        $this->context->lines[] = new Stm('continue', [], $this->context->indent);
        $this->context->indent -= 4;
        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);

        return true;
    }

    /** `if (COND) { $flag = ..; } else { $other = ..; }` — a branch, not a guard. */
    private function translateFlagBranch(If_ $stmt): void
    {
        if ($stmt->else instanceof Else_
            && (count($stmt->else->stmts) !== 1 || ! $this->isFlagAssignment($stmt->else->stmts[0]))
        ) {
            throw new Refusal('else branch that does more than set a flag', $stmt->getStartLine());
        }

        $condition = $this->translateCondition($stmt->cond);

        $this->context->lines[] = new Stm('if-open', ['condition' => $condition], $this->context->indent);
        $this->context->indent += 4;
        $this->translateStatement($stmt->stmts[0]);
        $this->context->indent -= 4;

        if ($stmt->else instanceof Else_) {
            $this->context->lines[] = new Stm('else', [], $this->context->indent);
            $this->context->indent += 4;
            $this->translateStatement($stmt->else->stmts[0]);
            $this->context->indent -= 4;
        }

        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
    }

    /**
     * Lowers `foreach` to a Rust `for`.
     *
     * Only iterables with a known element kind are accepted: the loop variable's descriptor is what
     * makes the body translatable, so iterating something unmodelled would produce guesses.
     */
    private function translateForeach(Foreach_ $stmt): void
    {
        if ($stmt->byRef) {
            throw new Refusal('foreach by reference', $stmt->getStartLine());
        }

        if ($stmt->keyVar instanceof Expr && ! $this->isCollectedSubject($stmt->expr)) {
            $mapped = $this->translateMapForeach($stmt);
            if ($mapped) {
                return;
            }

            // The key is the shallowest thing wrong with the loop, and often not what stops the rule. So the
            // iterable is resolved first and its own refusal is allowed to surface: `DataProviderDeclarationRule`
            // loops over a collaborator's keyed map, and "foreach with a key" sent a reader to the loop's shape
            // when the obstacle was the helper being looped over. Nothing is kept from the resolution — the
            // rule is refused either way, and this only decides which sentence it is refused with.
            $this->resolve($stmt->expr, $stmt->getStartLine());

            // Otherwise the only keyed iteration modelled is over collected data, whose key is the file path.
            throw new Refusal('foreach with a key', $stmt->getStartLine());
        }

        if ($stmt->valueVar instanceof Array_ || $stmt->valueVar instanceof List_) {
            $this->translateDestructuringForeach($stmt);

            return;
        }

        if (! $stmt->valueVar instanceof Variable || ! is_string($stmt->valueVar->name)) {
            throw new Refusal('foreach into something other than a simple variable', $stmt->getStartLine());
        }

        $subject = $this->resolve($stmt->expr, $stmt->getStartLine());

        // PHPStan hands collected data back as file => list-of-data, so rules walk it with two nested
        // loops. Mago's store is flat and each datum carries its own position, so the outer loop has
        // nothing to iterate: it collapses, and only the inner one is emitted.
        if ($subject['kind'] === 'collected' && $stmt->keyVar instanceof Expr) {
            $savedLocals = $this->context->locals;
            $savedLiterals = $this->context->literals;
            $savedCaches = $this->context->caches;
            $this->context->locals[$stmt->valueVar->name] = ['rust' => $subject['rust'], 'kind' => 'collected'];
            try {
                foreach ($stmt->stmts as $inner) {
                    $this->translateStatement($inner);
                }
            } finally {
                $this->context->locals = $savedLocals;
                $this->context->literals = $savedLiterals;
                $this->context->caches = $savedCaches;
            }

            return;
        }

        if ($subject['kind'] === 'doc-tags' && $this->collapsesATagLoop($stmt)) {
            return;
        }

        // A rule looping the classes a type names iterates the list, not the single-class reduction.
        if ($subject['kind'] === 'sole-class' && Transpiler::$target === 'php') {
            $subject = [
                'rust' => self::PHP_ONLY,
                'kind' => 'class-names',
                'php' => $this->handlePart($subject, 'listPhp', $stmt->getStartLine()),
            ];
        }

        if (! isset(Vocabulary::ITERABLES[$subject['kind']])) {
            throw new Refusal($this->noIterationRefusal($stmt->expr, $subject['kind']), $stmt->getStartLine());
        }

        $iterable = Vocabulary::ITERABLES[$subject['kind']];
        $variable = Emitter::snake($stmt->valueVar->name);

        $savedLocals = $this->context->locals;

        $savedLiterals = $this->context->literals;

        $savedCaches = $this->context->caches;
        $savedLoop = $this->context->inLoop;
        $this->context->locals[$stmt->valueVar->name] = $this->loopItem($variable, $iterable, $subject);

        if (Transpiler::$target === 'php') {
            $this->context->locals[$stmt->valueVar->name]['php'] = '$' . $variable;
        }

        $this->context->inLoop = true;
        ++$this->context->loopDepth;

        // Remembered before the open is pushed, so a record folded inside this loop can splice its
        // declarations in front of it. See {@see TranslationContext::$loopOpenIndex}.
        $this->context->loopOpenIndex[] = count($this->context->lines);

        $this->context->lines[] = new Stm('foreach-open', [
            'variable' => $variable,
            // Rust iterates with `.iter()`; PHP's `foreach` takes the list directly, so a descriptor
            // kind may carry a second template for this target.
            'iterable' => Transpiler::$target === 'php'
                ? str_replace('{rust}', $this->operand($subject), $iterable['phpIter'] ?? '{rust}')
                : str_replace('{rust}', $subject['rust'], $iterable['iter']),
        ], $this->context->indent);
        $this->context->indent += 4;

        try {
            foreach ($stmt->stmts as $inner) {
                $this->translateStatement($inner);
            }
        } finally {
            $this->context->indent -= 4;
            $this->context->inLoop = $savedLoop;
            --$this->context->loopDepth;
            array_pop($this->context->loopOpenIndex);
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
        }

        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
    }

    private function isCollectedSubject(Expr $expr): bool
    {
        try {
            return $this->resolve($expr, $expr->getStartLine())['kind'] === 'collected';
        } catch (Refusal) {
            return false;
        }
    }

    /** `foreach ($collected as [$a, $b, $c])` — the datum's values, by position. */
    private function translateDestructuringForeach(Foreach_ $stmt): void
    {
        $subject = $this->resolve($stmt->expr, $stmt->getStartLine());
        if ($subject['kind'] !== 'collected') {
            throw new Refusal('destructuring foreach over something other than collected data', $stmt->getStartLine());
        }

        $savedLocals = $this->context->locals;

        $savedLiterals = $this->context->literals;

        $savedCaches = $this->context->caches;
        $savedLoop = $this->context->inLoop;
        $this->context->inLoop = true;
        ++$this->context->loopDepth;
        $this->context->lines[] = new Stm('for-open', ['subject' => $subject['rust']], $this->context->indent);
        $this->context->indent += 4;

        $bindings = [];
        if (! $stmt->valueVar instanceof Array_) {
            throw new Refusal('destructuring foreach over something other than a list', $stmt->getStartLine());
        }

        foreach ($stmt->valueVar->items as $index => $item) {
            if ($item === null || ! $item->value instanceof Variable || ! is_string($item->value->name)) {
                throw new Refusal('destructuring into something other than simple variables', $stmt->getStartLine());
            }

            $name = Emitter::snake($item->value->name);
            $bindings[count($this->context->lines)] = $name;
            $this->context->lines[] = new Stm('collected-value', ['name' => $name, 'index' => (string) $index], $this->context->indent);
            $this->context->locals[$item->value->name] = ['rust' => $name, 'kind' => 'collected-value'];
        }

        $this->context->lines[] = new Stm('blank');
        $bodyStart = count($this->context->lines);

        $savedSpan = $this->context->reportSpan;
        $this->context->reportSpan = 'item.span';

        try {
            foreach ($stmt->stmts as $inner) {
                $this->translateStatement($inner);
            }
        } finally {
            $this->context->indent -= 4;
            $this->context->inLoop = $savedLoop;
            --$this->context->loopDepth;
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
            $this->context->reportSpan = $savedSpan;
        }

        // A datum the body never reads still has to be destructured to keep the positions lined up
        // with the collector's tuple, but Rust warns about it unless the name says so.
        $body = $this->emitter->renderRange($bodyStart);
        foreach ($bindings as $index => $name) {
            if (! str_contains($body, $name)) {
                $this->context->lines[$index]->unused = true;
            }
        }

        // A `Stm`, not the string it renders to. `$lines` is `list<Stm>` and `Backend::render()` takes one,
        // so a raw string here is a `TypeError` waiting for anything that renders this range again — the
        // renderRange above happens to run first, which is why nothing has hit it. `block-close` renders
        // `"{$pad}}\n\n"` in both backends, at this indent, so the bytes are the same ones.
        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);
    }

    /** `return [$a, $b];` in a collector becomes a push into the cross-file store. */
    private function translateCollect(Return_ $stmt): void
    {
        if (! $stmt->expr instanceof Array_) {
            throw new Refusal('collector returns something other than a list of values', $stmt->getStartLine());
        }

        $values = [];
        foreach ($stmt->expr->items as $item) {
            if ($item === null) {
                throw new Refusal('collector returns a list with a hole', $stmt->getStartLine());
            }

            $values[] = $this->stringValue($item->value, $stmt->getStartLine()) . '.to_string()';
        }

        $pad = str_repeat(' ', $this->context->indent);
        $this->context->lines[] = new Stm('raw', ['text' => $pad . "support::collect(\"{$this->context->collectorName}\", context, node.span(), vec![\n"
            . $pad . '    ' . implode(",\n{$pad}    ", $values) . ",\n"
            . $pad . "]);\n"]);
        $this->context->collected = true;
    }

    /**
     * A resolved expression descriptor, rendered for the current target.
     *
     * Descriptors carry Rust in `rust` and, where the mapping is known, PHP in `php`. The PHP SDK's
     * `Node` exposes only id, kind, span and parent, so a Rust field access like `node.class` has no
     * PHP counterpart and must become a navigation helper; a descriptor without a `php` key means
     * that recipe has not been written, and refusing is the only honest answer.
     *
     * @param Descriptor $descriptor
     */
    private function operand(array $descriptor): string
    {
        if (Transpiler::$target !== 'php') {
            return $descriptor['rust'];
        }

        if (! isset($descriptor['php'])) {
            throw new Refusal(sprintf(
                'no PHP navigation for %s (kind %s) on a %s node',
                $descriptor['rust'],
                $descriptor['kind'],
                $this->context->nodeKind === '' ? 'unknown' : $this->context->nodeKind,
            ));
        }

        return $descriptor['php'];
    }

    /** The message a report carries, quoted when the rule wrote a literal and bare when it computed one. */
    private function reportedMessage(): string
    {
        $message = $this->context->message ?? throw new Refusal('reporting before the message is known');
        $literal = str_starts_with($message, '"') && str_ends_with($message, '"');

        return $literal ? $this->context->backend->bytes(substr($message, 1, -1)) : $message;
    }

    private function reportNode(): Stm
    {
        if (Transpiler::$target !== 'php') {
            return new Stm('raw', ['text' => $this->emitter->reportStatement()]);
        }

        if ($this->context->message === null) {
            throw new Refusal('reporting before the message is known');
        }

        if ($this->context->anchorNeedsLoop && ! $this->context->inLoop) {
            throw new Refusal(
                'a report anchored on a loop item but emitted outside the loop, where the item is no longer bound',
            );
        }

        return new Stm('report', [
            'anchor' => $this->context->anchor ?? $this->emitter->defaultAnchor(),
            'message' => $this->reportedMessage(),
            // PHPStan's own identifier is the code, so a finding is labelled the same by both tools. Written
            // as PHP here rather than in the backend: a rule that classifies what it found computes its code,
            // and only this side knows whether the code is a literal to quote or an expression to keep.
            'code' => $this->reportedCode(),
        ], $this->context->indent);
    }

    /**
     * The span `->line(<expr>)` names, as a PHP expression, refusing anything that is not a node's own line.
     *
     * `getLine()` and `getStartLine()` are the same question of a declaration. A computed line number is not:
     * a report points at a node here, not at an integer, so there is nothing to translate it to.
     */
    private function reportAnchor(Expr $expr, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a report moved off the hook node, which only the PHP target carries', $line);
        }

        if (! $expr instanceof MethodCall
            || ! in_array($this->memberName($expr->name, $line), ['getLine', 'getStartLine'], true)
        ) {
            throw new Refusal("a report line that is not a node's own", $line);
        }

        $subject = $this->resolve($expr->var, $line);

        return 'Support::anchor($context, ' . $this->operand($subject) . ')';
    }

    /**
     * An identifier interpolating a classified value, as a target expression, or null when it is a literal.
     *
     * `->identifier("hihaho.debug.noDebugIn{$namespace}")` reports under a code decided at analysis time, and
     * `LifecycleContext::report()` takes its code per call, so a computed one is as valid as a literal. The
     * transpiler used to refuse a second identifier in one rule; the shape here is one identifier
     * *expression*, which is a different thing.
     *
     * Marked so it is emitted as an expression rather than quoted as a literal.
     */
    private function interpolatedIdentifier(Expr $expr, int $line): ?string
    {
        // `sprintf('%s.leftNotBoolean', $type)` is the same identifier as `"{$type}.leftNotBoolean"`, and
        // rules write both. Rewritten into the interpolated form rather than translated separately, so the
        // kind check below and the rendering stay one implementation.
        //
        // Only when the whole thing does *not* fold to a literal, and the order is load-bearing rather than
        // stylistic. The four `OperandInArithmetic*` increment rules build their identifier as
        // `sprintf(..., $this->getIdentifier())` where the helper returns a literal, so `rawStringLiteral()`
        // folds the lot at transpile time. Rewriting first pre-empted that, sent the helper call through
        // `resolve()`, and refused on `Scalar_String` -- four rules that emitted stopped, and the emit-all
        // count is what caught it. The same ordering the node-list combinator records for the same reason.
        if (! $this->foldsToALiteral($expr, $line)) {
            $expr = $this->sprintfAsInterpolation($expr) ?? $expr;
        }

        if (! $expr instanceof InterpolatedString) {
            return null;
        }

        $parts = [];
        foreach ($expr->parts as $part) {
            if ($part instanceof InterpolatedStringPart) {
                $parts[] = $this->context->backend->bytes($part->value);

                continue;
            }

            if (! $part instanceof Expr) {
                throw new Refusal('an identifier interpolates something that is not an expression', $line);
            }

            $subject = $this->resolve($part, $line);
            if (! in_array($subject['kind'], ['bytes', 'class-name'], true)) {
                throw new Refusal("an identifier cannot interpolate a {$subject['kind']}", $line);
            }

            $parts[] = $this->operand($subject);
        }

        if (count($parts) < 2) {
            return null;
        }

        $this->context->identifierIsExpression = true;

        return Transpiler::$target === 'php'
            ? implode(' . ', $parts)
            : 'format!("{}", ' . implode(', ', $parts) . ')';
    }

    /** The reported code, written as PHP: quoted when it is a literal, kept as-is when the rule computes it. */
    private function reportedCode(): string
    {
        $identifier = $this->context->identifier ?? throw new Refusal('no identifier to use as the reported code');

        return $this->context->identifierIsExpression ? $identifier : $this->context->backend->bytes($identifier);
    }

    /** Pulls the message and the identifier out of a `RuleErrorBuilder::message(..)->..->build()` chain. */
    private function takeMessage(Expr $chain): void
    {
        while ($chain instanceof MethodCall) {
            if ($this->identifierName($chain->name) === 'identifier' && count($chain->getArgs()) === 1) {
                // Reset first: a rule that reports several things may compute one code and write the next as a
                // literal, and a flag that only ever turns on left the literal unquoted — a plugin naming an
                // undefined constant. `interpolatedIdentifier()` turns it back on when it applies.
                $this->context->identifierIsExpression = false;
                $identifier = $this->interpolatedIdentifier($chain->getArgs()[0]->value, $chain->getStartLine())
                    ?? $this->rawStringLiteral($chain->getArgs()[0]->value, $chain->getStartLine());
                // A second identifier is only a problem if the first was never reported under: a rule that
                // reports two different things takes one per finding, and the report in between is what makes
                // the change deliberate rather than an overwrite nobody sees.
                if ($this->context->identifier !== null && $this->context->identifier !== $identifier && ! $this->context->reportTaken) {
                    throw new Refusal('a second identifier before the first was reported', $chain->getStartLine());
                }

                $this->context->identifier = $identifier;
                $this->context->identifiers[] = $identifier;
            }

            // `->line($classMethod->getLine())` moves the finding off the node the hook fired for and onto the
            // member the rule is really talking about. A rule looping a class-like's methods reports one finding
            // per method, and every one of them would otherwise land on the class's own line.
            if ($this->identifierName($chain->name) === 'line' && count($chain->getArgs()) === 1) {
                $this->context->anchor = $this->reportAnchor($chain->getArgs()[0]->value, $chain->getStartLine());
                $this->context->anchorNeedsLoop = $this->context->inLoop;
            }

            $chain = $chain->var;
        }

        if (! $chain instanceof StaticCall || $this->identifierName($chain->name) !== 'message') {
            throw new Refusal('error builder chain does not start with message()', $chain->getStartLine());
        }

        $args = $chain->getArgs();
        if (count($args) !== 1) {
            throw new Refusal('message() with more than one argument', $chain->getStartLine());
        }

        $message = $this->translateMessageExpression($args[0]->value);
        if ($this->context->message !== null && $this->context->message !== $message && ! $this->context->reportTaken) {
            throw new Refusal('a second message before the first was reported', $chain->getStartLine());
        }

        $this->context->message = $message;
        $this->context->reportTaken = false;
    }

    /**
     * The builder chain a `return` hands back, unwrapped from the list a rule error is usually wrapped in.
     *
     * PHPStan's own signature is `list<IdentifierRuleError>`, so a helper that builds one finding writes
     * `return [RuleErrorBuilder::message(..)->build()];`. Every place that recognises a returned finding was
     * written against the other spelling — a bare `?RuleError`, which is what a helper called for its value
     * returns — and answered no to the wrapped one. That is why `ExplicitClassPrefixSuffixRule` refused with
     * `guard body is neither return [] nor continue`: the guard bodies inside its three helpers each return
     * one built error inside a one-element array.
     *
     * Only a single-element literal unwraps. Two findings in one return is a different question, and a
     * variable holding the list is not a literal to look inside.
     */
    private function returnedRuleError(Expr $expr): ?Expr
    {
        if ($expr instanceof Array_ && count($expr->items) === 1) {
            $inner = $expr->items[0]->value ?? null;
            if ($inner instanceof Expr && $this->isRuleErrorBuilder($inner)) {
                return $inner;
            }

            return null;
        }

        return $this->isRuleErrorBuilder($expr) ? $expr : null;
    }

    private function isRuleErrorBuilder(Node $expr): bool
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof StaticCall
            && $expr->class instanceof Name
            && $expr->class->getLast() === 'RuleErrorBuilder';
    }

    /**
     * Appends to a list accumulator, declaring it at its binding site the first time.
     *
     * Restricted to appending a *node* — what a subtree search or a member loop yielded — because that is the
     * only accumulator shape the corpus has, and a list of anything else would need a rendering for its items
     * that nothing has pinned down.
     */
    private function appendToList(string $name, Expr $value, int $line): void
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a list a rule builds, which only the PHP target carries', $line);
        }

        $item = $this->resolve($value, $line);

        // Appending what a check handed back is bookkeeping the original needs and the plugin does not: the
        // check reported before it answered, so the finding is already out. Dropped rather than appended,
        // which also keeps the accumulator from being declared -- an emitted `$errors = []` that nothing
        // reads is the sort of dead line the snapshots exist to notice.
        if ($item['kind'] === 'check-result') {
            return;
        }

        // A class name renders as a PHP string, so a list of them is as well defined as a list of nodes. The
        // restriction below is about having a rendering for the item, not about what a list may hold.
        if (! in_array($item['kind'], ['expr', 'found-node', 'method-decl', 'class-name', 'bytes'], true)) {
            throw new Refusal("appending a {$item['kind']} to a list", $line);
        }

        if (! isset($this->context->listAccumulators[$name])) {
            [$slot, $indent] = $this->context->accumulatorSlots[$name]
                ?? throw new Refusal("appending to \${$name}, which was never bound to an empty array", $line);

            array_splice($this->context->lines, $slot, 0, [new Stm('declare-list', ['target' => $name], $indent)]);
            // Every later slot moved down by one, so a second accumulator declares in the right place too.
            foreach ($this->context->accumulatorSlots as $other => [$otherSlot, $otherIndent]) {
                if ($otherSlot > $slot) {
                    $this->context->accumulatorSlots[$other] = [$otherSlot + 1, $otherIndent];
                }
            }

            $this->context->listAccumulators[$name] = true;
        }

        $this->context->listItemKinds[$name] = $item['kind'];
        $this->context->lines[] = new Stm('append', ['target' => $name, 'value' => $this->operand($item)], $this->context->indent);
    }

    /**
     * `foreach ($configuredMap as $key => $value)` — a configured map walked for both sides.
     *
     * The only keyed iteration besides collected data. A configured map is the one thing the plugin holds where
     * the key carries meaning: `traitRequiresInterface` is trait => interface, and a rule reading only the
     * values would have nothing to check them against.
     *
     * Both sides bind as configured strings, and every comparison against one folds case — metadata lowercases
     * what it holds, which is the same folding PHPStan gets by canonicalising through reflection.
     */
    private function translateMapForeach(Foreach_ $stmt): bool
    {
        if (! $stmt->keyVar instanceof Variable
            || ! is_string($stmt->keyVar->name)
            || ! $stmt->valueVar instanceof Variable
            || ! is_string($stmt->valueVar->name)
        ) {
            return false;
        }

        $subject = $this->resolve($stmt->expr, $stmt->getStartLine());
        if ($subject['kind'] !== 'config-list') {
            return false;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a configured map walked by key, which only the PHP target carries', $stmt->getStartLine());
        }

        $key = Emitter::snake($stmt->keyVar->name);
        $value = Emitter::snake($stmt->valueVar->name);

        $savedLocals = $this->context->locals;
        $savedLiterals = $this->context->literals;
        $savedCaches = $this->context->caches;
        $savedLoop = $this->context->inLoop;
        $this->context->inLoop = true;
        unset($this->context->literals[$stmt->keyVar->name], $this->context->literals[$stmt->valueVar->name]);
        $this->context->locals[$stmt->keyVar->name] = ['rust' => $key, 'kind' => 'config-bytes', 'php' => '$' . $key];
        $this->context->locals[$stmt->valueVar->name] = ['rust' => $value, 'kind' => 'config-bytes', 'php' => '$' . $value];

        $this->context->lines[] = new Stm('foreach-keyed-open', [
            'iterable' => $this->operand($subject),
            'key' => $key,
            'variable' => $value,
        ], $this->context->indent);
        $this->context->indent += 4;
        ++$this->context->loopDepth;

        try {
            foreach ($stmt->stmts as $statement) {
                $this->translateStatement($statement);
            }
        } finally {
            --$this->context->loopDepth;
            $this->context->indent -= 4;
            $this->context->inLoop = $savedLoop;
            $this->context->locals = $savedLocals;
            $this->context->literals = $savedLiterals;
            $this->context->caches = $savedCaches;
        }

        $this->context->lines[] = new Stm('block-close', [], $this->context->indent);

        return true;
    }

    /**
     * Binds the third argument of `preg_match()` to the match, without emitting anything.
     *
     * A rule reads a named group out of it — `$matches['method_name']` — and each read runs the match where it
     * is read. That is a deliberate trade: the alternative is emitting a real `preg_match` and carrying its
     * `$matches` array through the translated control flow, and a match is pure, so running it twice costs a
     * little and cannot answer differently.
     */
    private function bindCaptures(FuncCall $match, int $line): void
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a regular-expression match, which only the PHP target carries', $line);
        }

        $args = $match->getArgs();
        if (count($args) !== 3 || ! $args[2]->value instanceof Variable || ! is_string($args[2]->value->name)) {
            throw new Refusal('preg_match() without a plain variable to bind the match to', $line);
        }

        $pattern = $this->stringLiteral($args[0]->value, $line);
        $subject = $this->resolve($args[1]->value, $line);
        if (! in_array($subject['kind'], ['bytes', 'docblock', 'message'], true)) {
            throw new Refusal("preg_match() over a {$subject['kind']}", $line);
        }

        $this->context->locals[$args[2]->value->name] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'captures',
            'php' => self::PHP_ONLY,
            'patternPhp' => $this->context->backend->bytes($pattern),
            'subjectPhp' => $this->operand($subject),
        ];
    }

    /**
     * One named group of a bound match, as a PHP expression.
     *
     * @param Descriptor $captures
     */
    private function capturedGroup(array $captures, string $group, int $line): string
    {
        return 'Support::captured('
            . $this->handlePart($captures, 'patternPhp', $line) . ', '
            . $this->handlePart($captures, 'subjectPhp', $line) . ', '
            . $this->context->backend->bytes($group) . ')';
    }

    /**
     * Whether a name is incremented anywhere in the method being translated.
     *
     * A local assigned an integer literal is ordinarily folded — a read of it emits the literal, which is
     * exact and shorter. A *counter* cannot be: `$n = 0` followed by `++$n` in a loop is a value that
     * changes, and folding it would emit `0` at every read and report a count that is always the initial
     * one. So the binding has to know, at the assignment, what happens to the name later.
     *
     * Looked up in the method rather than guessed from the assignment, because nothing about `$n = 0` says
     * which of the two it is. `SingleRequiredMethodRule` counts `#[Required]` methods this way and reports
     * the count; `TaggedIteratorOverRepeatedServiceCallRule` reaches the same shape through
     * `array_count_values()`.
     */
    /**
     * The field names a record copied into `$name` inside a loop will carry, or null when there is no copy.
     *
     * `$site = null; foreach (..) { $record = $this->flagRecord(..); ..; $site = $record; }` is the shape.
     * `$site` is not an unassigned scalar there — it is the accumulator the loop folds records into, and its
     * fields have to be declared before the loop.
     *
     * Read from the producer's returned array literal rather than by inlining it. Inlining resolves each
     * field against the loop item, which is not bound at the point `$site = null` is translated; the names
     * are all that is needed to declare the locals, and they are written out in the source.
     *
     * PHP only, like the fold it prepares. Asking the same question on a Rust target and answering it here
     * would emit declarations for a materialisation that then refuses.
     *
     * @return list<string>|null
     */
    private function carriedRecordFields(string $name): ?array
    {
        $method = $this->context->currentMethod;
        if (Transpiler::$target !== 'php' || ! $method instanceof ClassMethod) {
            return null;
        }

        $source = null;
        foreach ((new NodeFinder())->findInstanceOf([$method], Assign::class) as $assign) {
            if ($assign->var instanceof Variable
                && $assign->var->name === $name
                && $assign->expr instanceof Variable
                && is_string($assign->expr->name)
            ) {
                $source = $assign->expr->name;

                break;
            }
        }

        if ($source === null) {
            return null;
        }

        // What that name was assigned from: an own-method call, whose returned literal names the fields.
        foreach ((new NodeFinder())->findInstanceOf([$method], Assign::class) as $assign) {
            if (! $assign->var instanceof Variable
                || $assign->var->name !== $source
                || ! $assign->expr instanceof MethodCall
                || ! $this->isOwnMethodCall($assign->expr)
            ) {
                continue;
            }

            $producer = $this->context->currentClass instanceof ClassLike
                ? $this->declaringOf($this->memberName($assign->expr->name, $assign->getStartLine()))
                : null;
            if ($producer === null) {
                return null;
            }

            $body = $this->findMethod($producer['class'], $this->memberName($assign->expr->name, $assign->getStartLine()));

            return $this->returnedRecordKeys($body);
        }

        return null;
    }

    /**
     * The keys of the array literal a producer returns, or null when it returns something else.
     *
     * @return list<string>|null
     */
    private function returnedRecordKeys(ClassMethod $producer): ?array
    {
        $keys = null;
        foreach ((new NodeFinder())->findInstanceOf([$producer], Return_::class) as $return) {
            if (! $return->expr instanceof Array_) {
                continue;
            }

            $found = [];
            foreach ($return->expr->items as $item) {
                if ($item === null || ! $item->key instanceof String_) {
                    return null;
                }

                $found[] = $item->key->value;
            }

            // Two returned literals with different keys are two record shapes, and one set of declarations
            // cannot stand for both. Refused by answering null, which leaves the fold to name the obstacle.
            if ($keys !== null && $keys !== $found) {
                return null;
            }

            $keys = $found;
        }

        return $keys === [] ? null : $keys;
    }

    private function isIncremented(string $name): bool
    {
        $method = $this->context->currentMethod;
        if (! $method instanceof ClassMethod) {
            return false;
        }

        foreach ((new NodeFinder())->findInstanceOf([$method], Expr::class) as $found) {
            if (($found instanceof PreInc || $found instanceof PostInc)
                && $found->var instanceof Variable
                && $found->var->name === $name
            ) {
                return true;
            }
        }

        return false;
    }

    private function bindLocal(Assign $assign, int $line): void
    {
        if ($this->bindsATagPair($assign, $line)) {
            return;
        }

        // `$position = $this->table[$key];` where the table is fixed at transpile time. Before the property
        // paths below, which resolve the receiver first and answer `unknown local $this` -- a message about
        // this transpiler's state rather than about the rule, and the reason the read was invisible here.
        // `$trueType = new ConstantBooleanType(true);` — a constructed type the rule only ever asks a
        // question *with*, so it binds as the question rather than as a value. Nothing renders it: the
        // predicate that reads it folds the construction away entirely.
        if ($assign->var instanceof Variable
            && is_string($assign->var->name)
            && $this->isConstantTrueConstruction($assign->expr)
        ) {
            $this->context->locals[$assign->var->name] = ['rust' => self::PHP_ONLY, 'kind' => 'constant-true-type'];

            return;
        }

        if ($assign->var instanceof Variable && is_string($assign->var->name)) {
            $mapped = $this->constantMapValue($assign->expr, $line);
            if ($mapped !== null) {
                $this->context->locals[$assign->var->name] = $mapped;

                return;
            }
        }

        if (! $assign->var instanceof Variable || ! is_string($assign->var->name)) {
            throw new Refusal('assignment to something other than a simple local', $line);
        }

        $name = $assign->var->name;
        $value = $assign->expr;

        // `$matches = Strings::match(..)` — the pattern and its subject, not a value. Bound before the
        // ordinary resolution because a match array is not something the vocabulary reads; the two questions
        // a rule asks of it are handled where they are asked.
        $match = $this->boundPatternMatch($value, $line);
        if ($match !== null) {
            $this->context->locals[$name] = $match;

            return;
        }

        // `$analyzer = new SomeAnalyzer();` — a collaborator the code builds for itself rather than taking
        // through a constructor. Remembered as a handle and nothing emitted: such an analyzer carries no state
        // a plugin would have to hold, and the calls on it resolve through the same table an injected one
        // uses. Two of the corpus's Symfony rules reach `AttributeFinder` this way, and both refused on the
        // `new` rather than on anything the analyzer does.
        if ($value instanceof New_ && $value->class instanceof Name) {
            // The short name, which is what the index resolves and what an injected collaborator is recorded
            // under — `$param->type->getLast()` there, the same shape here.
            $class = $value->class->getLast();
            if ($this->findClassByName($class) !== null) {
                $this->context->localCollaborators[$name] = $class;

                return;
            }
        }

        // `$n = 0` that something later increments is a counter, not a constant. Declared as a real variable
        // and read as one, where an integer local is ordinarily folded to its literal — folding a counter
        // would emit `0` at every read and report a count that never moved off its initial value.
        if ($value instanceof Int_ && $this->isIncremented($name)) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a counter carried across a loop, which only the PHP target carries', $line);
            }

            $local = Emitter::snake($name);
            $this->declareLocal($local, (string) $value->value, $line);
            $this->context->locals[$name] = ['rust' => '$' . $local, 'kind' => 'int', 'php' => '$' . $local];

            return;
        }

        // $ruleErrors = [];  — the accumulator a rule fills in a loop. Reports are emitted where they
        // are appended, so the binding itself produces no code.
        if ($value instanceof Array_ && $value->items === []) {
            $this->context->locals[$name] = ['rust' => '', 'kind' => 'accumulator'];
            $this->context->accumulatorSlots[$name] = [count($this->context->lines), $this->context->indent];

            return;
        }

        // $x = <a condition>  — a predicate given a name, which reads better in the rule and inlines here.
        // (`preg_match()` is handled where statements are, since it binds through its third argument.)
        // Restricted to expressions that can only be conditions, because translating speculatively can inline
        // a helper as a side effect, and a value that turned out not to be a condition would leave those lines
        // behind. Refused rather than rebound if the name is already taken: an alias that was reassigned would
        // silently stand for the first expression everywhere.
        // `===` and `!==` join them for the same reason: their result can only be a boolean, so translating
        // one as a condition cannot turn out to have been a value. `composer/pcre` names both halves of its
        // test — `$isRegex = $node->class->toString() === Regex::class;` — before combining them.
        if ($value instanceof BooleanAnd || $value instanceof BooleanOr || $value instanceof BooleanNot
            || $value instanceof Identical || $value instanceof NotIdentical
        ) {
            if (isset($this->context->locals[$name])) {
                throw new Refusal("\${$name} is assigned a condition twice, and the second would be ignored", $line);
            }

            $condition = '(' . $this->translateCondition($value) . ')';
            $this->context->locals[$name] = ['rust' => $condition, 'kind' => 'bool', 'php' => $condition];

            return;
        }

        // $flag = true;  /  $flag = false;  — state carried across loop iterations, which needs a
        // real mutable binding rather than a compile-time alias like every other local here.
        $boolean = $this->isBooleanLiteral($value);
        if ($boolean !== null) {
            $this->assignBoolean($name, $boolean === 'true', $line);

            return;
        }

        // $x = sprintf(..)  /  $x = self::SOME_MESSAGE
        if ($value instanceof FuncCall
            && $value->name instanceof Name
            && $value->name->toString() === 'sprintf'
        ) {
            $this->context->locals[$name] = ['rust' => $this->translateSprintf($value), 'kind' => 'message'];

            return;
        }

        // `$x = $scope->getType(<expr>)` — resolved as the expression it is, rather than described here.
        // This used to bind the *node* with the kind `type` and let the type query substitute the receiver,
        // which read as a shortcut and was a lie: it worked only because the receiver was the one position a
        // type could come from. Once any sub-expression can be asked about, the lie emits a helper call with
        // the node where the type belongs — and `getRequirements()` never learns a type was wanted.
        if ($value instanceof MethodCall
            && $this->identifierName($value->name) === 'getType'
            && $value->var instanceof Variable
            && $value->var->name === 'scope'
            && count($value->getArgs()) === 1
        ) {
            $this->context->locals[$name] = $this->resolve($value, $line);

            return;
        }

        // `$x = $this->reflectionProvider->getConstant($node->name, $scope)` — bound to the node, not to a
        // reflection object. Every question the rule then asks of `$x` is answered from the constant read
        // itself, and mago has no reflection to stand in the middle: `isDeprecated()`, `getName()` and the
        // existence check all go back through {@see Constants::constantMetadata()}, which resolves the name
        // the way PHP does. Binding a descriptor that pretends to be a reflection would put a second
        // spelling of the same lookup in the emitted plugin.
        if ($value instanceof MethodCall
            && $this->identifierName($value->name) === 'getConstant'
            && count($value->getArgs()) === 2
            && $value->var instanceof PropertyFetch
            && ($this->context->injected[$this->memberName($value->var->name, $line)] ?? null) === 'reflectionProvider'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a constant lookup, which only the PHP target carries', $line);
            }

            $subject = $this->resolve($value->getArgs()[0]->value, $line);
            $this->context->locals[$name] = [
                'rust' => $this->operand($subject),
                'kind' => 'constant-read',
                'php' => $this->operand($subject),
            ];

            return;
        }

        // $x = $scope->getClassReflection()
        if ($value instanceof MethodCall
            && $this->identifierName($value->name) === 'getClassReflection'
            && $value->var instanceof Variable
            && $value->var->name === 'scope'
        ) {
            $this->context->locals[$name] = ['rust' => 'context', 'kind' => 'class-reflection'];

            return;
        }

        // `$x = preg_split(<pattern>, <text>, -1, PREG_SPLIT_NO_EMPTY)` — the pieces a separator left, split
        // while the plugin runs because the subject is a literal read out of the analysed code. Only the flag
        // combination the corpus writes: a different `$limit` or flag set means different pieces, and a helper
        // that ignored them would hand the rule a list it did not ask for.
        if ($value instanceof FuncCall
            && $value->name instanceof Name
            && $value->name->toString() === 'preg_split'
        ) {
            $this->context->locals[$name] = $this->splitByPattern($value, $line);

            return;
        }

        // $x = <a call>->getArgs()
        //
        // The receiver is resolved rather than assumed to be the hook's own node, which is what the
        // *expression* form at {@see resolveReflection()} has always done. Assumed here, a helper reading
        // `$setMethodCall->getArgs()` asked the hook for its arguments instead, and the hook is a `Closure` in
        // `PreferAutowireAttributeOverConfigParamRule` -- so the refusal read "no argument list on a Closure
        // node", naming the hook rather than the receiver it never looked at. A latent defect for any rule
        // that *assigns* the arguments of a node it found, which is why the expression form was right and this
        // one was not.
        if ($value instanceof MethodCall && $this->identifierName($value->name) === 'getArgs') {
            $of = $this->resolve($value->var, $line);
            $path = $of['kind'] === 'hook-node' ? $this->argListPath($line) : $this->argListPath($line, $of);

            $this->context->locals[$name] = Transpiler::$target === 'php'
                ? ['rust' => $path, 'kind' => 'args', 'php' => $path]
                : ['rust' => $path, 'kind' => 'args'];

            return;
        }

        // $x = <a lookup>[$k] — the value the table holds for a key, which is the read beside the `isset()`
        // that {@see issetOverConstant()} already answered. `NoDuplicateArgAutowireByTypeRule` tests the key
        // and then binds the value to put it in its message.
        if ($value instanceof ArrayDimFetch
            && $value->dim instanceof Expr
            && $value->var instanceof Variable
            && is_string($value->var->name)
            && ($this->context->locals[$value->var->name]['kind'] ?? null) === 'lookup'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a lookup read, which only the PHP target carries', $line);
            }

            $table = $this->context->locals[$value->var->name];
            $this->context->locals[$name] = [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->context->backend->call('lookup_value', [
                    $this->operand($table),
                    $this->stringValue($value->dim, $line),
                ]),
            ];

            return;
        }

        // $x = <args>[N] ?? <args>[M] — "the Nth argument, or the Mth when there is no Nth".
        //
        // `PreferAutowireAttributeOverConfigParamRule` writes `$args[1] ?? $args[0]`, whose own comment says
        // why: `set(id, class)` names the class second and `set(class)` names it first. Both sides must index
        // the *same* list, or the two reads are about different calls and `??` is not a fallback between them.
        if ($value instanceof Coalesce) {
            $preferred = $this->argIndexOf($value->left);
            $fallback = $this->argIndexOf($value->right);

            if ($preferred !== null
                && $fallback !== null
                && $preferred[1] === $fallback[1]
                && $this->operand($preferred[2]) === $this->operand($fallback[2])
            ) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal(
                        'an argument read with a positional fallback, which only the PHP target carries',
                        $line,
                    );
                }

                $list = $this->operand($preferred[2]);
                $this->context->locals[$name] = [
                    'rust' => self::PHP_ONLY,
                    'kind' => $preferred[1] ? 'expr' : 'arg',
                    'key' => 'arg' . $preferred[0] . 'or' . $fallback[0],
                    'php' => '(Support::positionalArgAt(' . $list . ', ' . $preferred[0] . ')'
                        . ' ?? Support::positionalArgAt(' . $list . ', ' . $fallback[0] . '))',
                ];

                return;
            }
        }

        // $x = <args>[N]  or  $x = <args>[N]->value  or  $x = $node->getArgs()[N]
        $argIndex = $this->argIndexOf($value);
        if ($argIndex !== null) {
            [$index, $unwrapped, $list] = $argIndex;

            // Inside a predicate helper the binding is the expression itself, because there is no statement
            // position to bail from — see {@see refuseAHoistedExit()} for what the hoisted form did instead.
            // Sound rather than convenient: `argumentList()` and `positionalArgAt()` both answer null for a
            // subject that has no arguments, and every question the helper then asks of the value is
            // null-tolerant, so a missing argument makes the guard chain false. That is what the helper's own
            // `return false` says.
            if ($this->context->predicateDepth > 0) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal(
                        'an argument read inside a predicate helper, which only the PHP target carries',
                        $line,
                    );
                }

                $this->context->locals[$name] = [
                    'rust' => self::PHP_ONLY,
                    'kind' => $unwrapped ? 'expr' : 'arg',
                    'key' => 'arg' . $index,
                    'php' => 'Support::positionalArgAt(' . $this->operand($list) . ', ' . $index . ')',
                ];

                return;
            }

            $bind = $this->unusedBindName('arg' . ($index === 0 ? '' : (string) $index) . '_value');
            $this->context->lines[] = new Stm('bind-arg', [
                'bind' => $bind,
                'args' => $this->operand($list),
                'index' => (string) $index,
                'exit' => $this->bindingExit(),
            ], $this->context->indent);
            $this->context->locals[$name] = ['rust' => $bind, 'kind' => $unwrapped ? 'expr' : 'arg', 'key' => $bind];
            if (Transpiler::$target === 'php') {
                // The binding is a PHP variable, so later reads of the local render as one.
                $this->context->locals[$name]['php'] = '$' . $bind;
            }

            return;
        }

        // $x = <expr>->value  (unwrap an Arg node)
        // `is_string` on the variable's own name, because `Variable::$name` is `string|Expr` and `$$x`
        // makes it an `Expr`. Using one as an array key is `Illegal offset type`, the same shape as the
        // `(string) $node->name` casts a commit ago: a fatal that no corpus rule reaches, inside a guard
        // that reads as if it had already established a string.
        if ($value instanceof PropertyFetch
            && $this->identifierName($value->name) === 'value'
            && $value->var instanceof Variable
            && is_string($value->var->name)
            && ($this->context->locals[$value->var->name]['kind'] ?? null) === 'arg'
        ) {
            $this->context->locals[$name] = ['rust' => $this->context->locals[$value->var->name]['rust'], 'kind' => 'expr', 'key' => $this->exprKey($value)];
            if (isset($this->context->locals[$value->var->name]['php'])) {
                $this->context->locals[$name]['php'] = $this->context->locals[$value->var->name]['php'];
            }

            return;
        }

        // $x = (string) <expr>  — the cast is not a translation step
        if ($value instanceof Expr\Cast\String_) {
            $subject = $this->resolve($value->expr, $line);
            $this->context->locals[$name] = $subject + ['key' => $this->exprKey($value->expr)];

            return;
        }

        // $x = $node->name->toString()  (a string local, compared against literals later)
        if ($value instanceof MethodCall && $this->identifierName($value->name) === 'toString') {
            $subject = $this->resolve($value->var, $line);
            $this->context->locals[$name] = ['rust' => $subject['rust'], 'kind' => $subject['kind'], 'key' => $subject['key'] ?? ''];
            if (isset($subject['php'])) {
                // An alias is the same expression under another name, so it renders the same way.
                $this->context->locals[$name]['php'] = $subject['php'];
            }

            return;
        }

        // `$x = null;` — an accumulator opened before the loop that fills it.
        //
        // Bound rather than refused so that the refusal names the fold instead of the initialiser. `null` is
        // an `Expr_ConstFetch` to php-parser, so the old message was "access path outside the vocabulary:
        // Expr_ConstFetch", which reads as a missing table row for constants in general; the real gap is the
        // loop that assigns into this name and the `return` that hands it back.
        //
        // The kind carries no value, so every read of it refuses. That is the point: binding the name is not
        // support for the shape, only an honest place to stand while the shape is refused.
        if ($value instanceof ConstFetch && strtolower((string) $value->name) === 'null') {
            // Unless the method goes on to copy a record into this name inside a loop. Then `null` is the
            // record's own absent state and the fields have to exist here, before the loop, or the copy has
            // nowhere to write and the `!== null` test before it has nothing to ask. Only the field *names*
            // are needed to declare them, and the producer's returned literal carries those — inlining it
            // here would resolve expressions over a loop item that is not bound yet.
            $carried = $this->carriedRecordFields($name);
            if ($carried !== null) {
                $record = [];
                foreach ($carried as $field) {
                    $local = Emitter::snake($name . '_' . $field);
                    $this->declareLocal($local, 'null', $line);
                    $record[$field] = ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => '$' . $local, 'local' => true];
                }

                $this->context->locals[$name] = ['rust' => self::PHP_ONLY, 'kind' => 'record', 'record' => $record];

                return;
            }

            $this->context->locals[$name] = ['rust' => self::PHP_ONLY, 'kind' => 'unassigned', 'php' => 'null'];

            return;
        }

        // `$site = $record;` — the fold's own step, and a copy rather than an alias. Aliasing would make the
        // two names one set of locals, and the agreement check that compares them would then compare a value
        // with itself and never hold. Emitted as one assignment per field the accumulator declared.
        if ($value instanceof Variable
            && is_string($value->name)
            && ($this->context->locals[$name]['kind'] ?? null) === 'record'
            && ($this->context->locals[$value->name]['kind'] ?? null) === 'record'
        ) {
            $this->copyRecord($name, $value->name, $line);

            return;
        }

        if ($this->bindConstructedObjectType($name, $value, $line)) {
            return;
        }

        // $x = <resolvable path>  (plain alias, inheriting any refinement)
        try {
            $subject = $this->resolve($value, $line);
        } catch (Refusal $refusal) {
            throw new Refusal('assignment value outside the vocabulary: ' . $refusal->getMessage(), $line);
        }

        $this->context->locals[$name] = $subject + ['key' => $this->exprKey($value)];
    }

    /**
     * `$t = new ObjectType($className);` — a type the rule constructs only to compare against.
     *
     * {@see objectTypeName()} already reads that when it is written inline, and a rule binding it to a name
     * first is asking the same question one step apart. The name carries what the inline form would have
     * given and the assignment emits nothing: there is no `ObjectType` at runtime here, only the class name
     * the comparison needs.
     *
     * `FormTypeClassNameRule` is the corpus rule that writes both sides to locals, and it refused on the
     * assignment rather than on anything it asks.
     */
    private function bindConstructedObjectType(string $name, Expr $value, int $line): bool
    {
        $objectType = $this->objectTypeName($value, $line);
        if ($objectType === null) {
            return false;
        }

        $this->context->locals[$name] = [
            'rust' => self::PHP_ONLY,
            'kind' => 'object-type',
            'php' => $objectType,
            'key' => $this->exprKey($value),
        ];

        return true;
    }

    /** `true` / `false` as a string, or null when the expression is not a boolean literal. */
    private function isBooleanLiteral(Expr $expr): ?string
    {
        if (! $expr instanceof ConstFetch) {
            return null;
        }

        $name = strtolower($expr->name->toString());

        return in_array($name, ['true', 'false'], true) ? $name : null;
    }

    /** Declares the binding on first assignment, and assigns thereafter. */
    private function assignBoolean(string $name, bool $value, int $line): void
    {
        $rust = Emitter::snake($name);
        $literal = $value ? 'true' : 'false';

        if (($this->context->locals[$name]['kind'] ?? null) === 'bool') {
            $this->context->lines[] = new Stm('assign', ['target' => $this->context->locals[$name]['rust'], 'value' => $literal], $this->context->indent);

            return;
        }

        if (isset($this->context->locals[$name])) {
            throw new Refusal("\${$name} is already bound to something that is not a flag", $line);
        }

        $this->declareLocal($rust, $literal, $line);
        $this->context->locals[$name] = ['rust' => $rust, 'kind' => 'bool'];
        if (Transpiler::$target === 'php') {
            $this->context->locals[$name]['php'] = '$' . $rust;
        }
    }

    /** @return array{int, bool, Descriptor}|null */
    private function argIndexOf(Expr $value): ?array
    {
        $unwrapped = false;
        if ($value instanceof PropertyFetch && $this->identifierName($value->name) === 'value') {
            $inner = $value->var;
            if ($inner instanceof ArrayDimFetch) {
                $value = $inner;
                $unwrapped = true;
            }
        }

        if (! $value instanceof ArrayDimFetch || ! $value->dim instanceof Int_) {
            return null;
        }

        // The list, so the caller knows *whose* arguments these are: a rule reads `$methodCall->getArgs()[0]` of a
        // call it found, and the hook's own node is not that call.
        $container = $value->var;
        if ($container instanceof MethodCall && $this->identifierName($container->name) === 'getArgs') {
            return [$value->dim->value, $unwrapped, $this->resolve($container, $container->getStartLine())];
        }

        if ($container instanceof Variable && is_string($container->name)
            && ($this->context->locals[$container->name]['kind'] ?? null) === 'args'
        ) {
            return [$value->dim->value, $unwrapped, $this->context->locals[$container->name]];
        }

        return null;
    }

    /** @param Descriptor|null $subject the node whose arguments these are, or null for the hook's own */
    private function argListPath(int $line, ?array $subject = null): string
    {
        // A found call is a call: its arguments live in the same place, and the only thing the hook's kind decides
        // is whether *this* node has an argument list at all.
        if ($subject !== null) {
            $kind = $subject['as'] ?? null;

            // A plain expression the rule has already narrowed itself. `NoSetClassServiceDuplicationRule`
            // guards `! $node->var instanceof MethodCall` and then asks that receiver for its arguments, so
            // the `instanceof` is what makes the question well-formed — the same argument the `->value`
            // reading on an `expr` makes about its own `instanceof String_`. The helper answers an empty
            // list for anything that is not a call, so a rule that asked without narrowing declines rather
            // than reporting: `count(..) !== 1` holds and the producer returns null.
            if ($kind === null && $subject['kind'] === 'expr' && Transpiler::$target === 'php') {
                return 'Support::argumentList($context, ' . $this->operand($subject) . ')';
            }

            // The normalised call is the hook's own node: PHPStan's normaliser hands back the same call with
            // its arguments in positional order, and on a positional call it hands back the arguments
            // untouched. So its argument list is the hook's, and the reordering the name implies is the case
            // the guard above it has already declined.
            if ($subject['kind'] === 'normalised-call' && Transpiler::$target === 'php') {
                return $this->argListPath($line);
            }

            if ($kind === null || ! in_array($kind, self::ARGUMENT_LIST_KINDS, true)) {
                throw new Refusal('no argument list on a ' . ($kind ?? $subject['kind']) . ' node', $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal("a found {$kind}'s arguments, which only the PHP target carries", $line);
            }

            return 'Support::argumentList($context, ' . $this->operand($subject) . ')';
        }

        $kinds = self::ARGUMENT_LIST_KINDS;

        // An instantiation carries one too, and `new Foo;` carries none — which the PHP helper answers as an
        // empty list, the same thing PHPStan's `getArgs()` returns. The Rust field is not optional in the same
        // way, so that target keeps refusing rather than guessing. A nullsafe call is PHP-only for its own
        // reason: {@see Vocabulary::HOOKS} refuses that hook on the Rust targets before this is reached.
        if (Transpiler::$target === 'php') {
            $kinds[] = 'Instantiation';
            $kinds[] = 'NullSafeMethodCall';
        }

        if (! in_array($this->context->nodeKind, $kinds, true)) {
            throw new Refusal("no argument list on a {$this->context->nodeKind} node", $line);
        }

        return Transpiler::$target === 'php'
            ? 'Support::argumentList($context, $node)'
            : '&node.argument_list';
    }

    /**
     * Returns a Rust expression that is true exactly when the PHP condition is true.
     *
     * Impure, and load-bearingly so: translating a condition records whether it needs the class metadata,
     * whether it narrowed the rule to classes, and why a guard cannot hold in Mago's model. A caller reads
     * that state back afterwards, so it has to be understood as written *during* this call.
     *
     * @phpstan-impure
     */
    private function translateCondition(Expr $cond): string
    {
        if ($cond instanceof BooleanNot) {
            $inner = $cond->expr;
            if ($inner instanceof BooleanAnd || $inner instanceof BooleanOr) {
                // The inner form may already be parenthesised, and `!((..))` is a lint.
                return '!(' . $this->stripOuterParentheses($this->translateCondition($inner)) . ')';
            }

            return $this->translatePredicate($inner, negated: true);
        }

        if ($cond instanceof BooleanAnd) {
            $narrowings = $this->context->narrowedKinds;
            $left = $this->parenthesiseDisjunction($cond->left);
            $this->keepNarrowingsOf($cond->left, '&&', $narrowings);

            // Short-circuited at *translation* time, not only in the rendering. A left operand that cannot
            // hold makes the right one unreachable, and translating it anyway refuses on whatever it asks —
            // `hasRouteAnnotationOrAttribute()` takes `ClassLike|ClassMethod` and opens with
            // `$node instanceof ClassMethod && ! $node->isPublic()`, so a class-like caller was refused on a
            // visibility question about a declaration that has none. `combine()` folds the identity operand
            // and cannot help here: by then the right side has already been translated.
            if ($this->stripOuterParentheses($left) === 'false') {
                return 'false';
            }

            return $this->combine('&&', $left, $this->parenthesiseDisjunction($cond->right));
        }

        if ($cond instanceof BooleanOr) {
            $narrowings = $this->context->narrowedKinds;
            $left = $this->translateCondition($cond->left);
            $this->keepNarrowingsOf($cond->left, '||', $narrowings);

            return $this->combine('||', $left, $this->translateCondition($cond->right));
        }

        return $this->translatePredicate($cond, negated: false);
    }

    /**
     * Whether what the left operand of a connective established still holds for the right one.
     *
     * Short-circuit decides it. `$x instanceof K && rest` reaches `rest` only where the test held, and
     * `! $x instanceof K || rest` only where it held as well, so those two carry the narrowing over. Every
     * other shape rolls the record back to what it was before the left operand was translated.
     *
     * Only those two shapes carry, rather than a polarity rule applied recursively. A rollback loses
     * precision and cannot invent any, and a compound operand is where the reasoning stops being local:
     * `! A && ! B` establishes "A or B" and neither of them, which is the case this was written for.
     *
     * This is not the same question as what holds *after* a guard. `if (! $x instanceof K) { return; }` exits
     * where the test fails, so the code following it does see a `K` — {@see translateGuard()} keeps that one
     * and discards the compound conditions for the same reason as here.
     *
     * Found through `NoProtectedClassStmtRule`, whose `! $m instanceof ClassMethod && ! $m instanceof
     * ClassConst && ! $m instanceof Property` guard left `Property` recorded for a member the very next line
     * reads as a method. The read resolved, against the wrong field table.
     *
     * @param array<string, string> $before
     */
    private function keepNarrowingsOf(Expr $operand, string $connective, array $before): void
    {
        if ($connective === '&&' ? $this->narrowsWhenTrue($operand) : $this->narrowsWhenFalse($operand)) {
            return;
        }

        $this->context->narrowedKinds = $before;
    }

    /**
     * Whether an operand being *true* means every `instanceof` it recorded held.
     *
     * A conjunction is true only when both sides are, so a narrowing anywhere inside one holds. A disjunction
     * is true when either side is, so neither side's narrowing is guaranteed — and a negation records the kind
     * the subject is *not*.
     */
    private function narrowsWhenTrue(Expr $operand): bool
    {
        if ($operand instanceof BooleanAnd) {
            return $this->narrowsWhenTrue($operand->left) || $this->narrowsWhenTrue($operand->right);
        }

        return $operand instanceof Instanceof_;
    }

    /**
     * Whether an operand being *false* means every `instanceof` it recorded held.
     *
     * The mirror of {@see narrowsWhenTrue()}: `! ($x instanceof K)` is false exactly where the subject is a
     * `K`, and a disjunction is false only when both sides are.
     */
    private function narrowsWhenFalse(Expr $operand): bool
    {
        if ($operand instanceof BooleanOr) {
            return $this->narrowsWhenFalse($operand->left) || $this->narrowsWhenFalse($operand->right);
        }

        return $operand instanceof BooleanNot && $operand->expr instanceof Instanceof_;
    }

    /**
     * Joins two translated operands, folding away one that cannot hold in Mago's model.
     *
     * A guard can mix a question Mago answers with one it settles by construction — `! $node->name instanceof
     * Identifier || $this->isVirtualNullsafeCall($node)`, where the second is about a synthetic node PHPStan
     * dispatches and Mago has no equivalent of. `unreachable()` is the wrong tool for that: it marks the whole
     * guard as dropped, which would take the first question with it. Folding the operand keeps the guard and
     * removes only the part that is constant.
     *
     * The parenthesis-stripping is not incidental: an inlined helper hands its expression back wrapped, so the
     * first version of this compared against a bare `false`, missed `(false)`, and emitted `|| (false)` into a
     * plugin. `tests/Fixtures/expected/PositionalFlagOnReceiverRule.php` is what pins that.
     */
    private function combine(string $operator, string $left, string $right): string
    {
        $constant = $operator === '||' ? 'false' : 'true';
        if ($this->stripOuterParentheses($left) === $constant) {
            return $right;
        }

        if ($this->stripOuterParentheses($right) === $constant) {
            return $left;
        }

        return $left . ' ' . $operator . ' ' . $right;
    }

    /**
     * Drops parentheses that wrap the whole expression.
     *
     * An inlined helper is parenthesised so it can sit inside a larger condition, but as the entire
     * condition of an `if` those parentheses are what Rust warns about.
     */
    private function stripOuterParentheses(string $expression): string
    {
        if (! str_starts_with($expression, '(') || ! str_ends_with($expression, ')')) {
            return $expression;
        }

        $depth = 0;
        $length = strlen($expression);
        foreach (str_split($expression) as $index => $character) {
            $depth += ($character === '(' ? 1 : ($character === ')' ? -1 : 0));
            if ($depth === 0 && $index < $length - 1) {
                return $expression; // the opening paren closes early, so it is not a wrapper
            }
        }

        return substr($expression, 1, -1);
    }

    /** `&&` binds tighter than `||` in both languages, but only when the parentheses are kept. */
    private function parenthesiseDisjunction(Expr $cond): string
    {
        $translated = $this->translateCondition($cond);

        return $cond instanceof BooleanOr ? "({$translated})" : $translated;
    }

    private function translatePredicate(Expr $expr, bool $negated): string
    {
        $check = $this->predicate($expr);

        // Both constants fold, not just one. A predicate settled by construction is `true`, and the guard around it
        // is `! true` — left unfolded that emitted `if (!(true))`, a guard that can never hold, carrying whatever
        // comment happened to precede it. Folded, {@see translateGuard()} drops it and states the reason.
        if ($check === 'false' || $check === 'true') {
            $holds = $check === 'true';

            return $negated === $holds ? 'false' : 'true';
        }

        return $negated ? '!(' . $this->stripOuterParentheses($check) . ')' : $check;
    }

    /**
     * `<cond> ? <a> : <b>` as one value, or null when it is not that shape.
     *
     * Both sides have to resolve to the same kind. Two kinds have no single descriptor -- whichever is
     * chosen, the other is described wrongly to whatever reads the value next -- and that is not a
     * theoretical objection: taking a mismatched pair in the two-way *binding* recogniser put a
     * `resolved-name` in front of a message that cannot render one, and three rules that emitted stopped.
     *
     * @return Descriptor|null
     */
    private function chosenValue(Ternary $expr, int $line): ?array
    {
        if (! $expr->if instanceof Expr) {
            return null;
        }

        $condition = $this->translateCondition($expr->cond);

        try {
            $left = $this->sideOfAChoice($expr->if, $line);
            $right = $this->sideOfAChoice($expr->else, $line);
        } catch (Refusal) {
            return null;
        }

        if ($left['kind'] !== $right['kind']) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a value chosen by a condition, which only the PHP target carries', $line);
        }

        // `as` only when a side carries one: the descriptor shape has no null for it, and a literal null
        // would describe the value as "of kind nothing" rather than as unqualified.
        $as = $left['as'] ?? $right['as'] ?? null;

        return ($as === null ? [] : ['as' => $as]) + [
            'rust' => self::PHP_ONLY,
            'kind' => $left['kind'],
            'php' => '(' . $this->context->backend->conditional(
                $condition,
                $this->operand($left),
                $this->operand($right),
            ) . ')',
        ];
    }

    /**
     * One side of a chosen value, as a descriptor.
     *
     * A string literal is not a descriptor `resolve()` produces -- it refuses with `Scalar_String`, because
     * a literal is normally read through `rawStringLiteral()` where a literal is what the position wants. Both
     * sides of this ternary are literals in the rule that needs it, so the literal reading is tried first and
     * anything else falls through to the ordinary resolution.
     *
     * @return Descriptor
     */
    private function sideOfAChoice(Expr $expr, int $line): array
    {
        try {
            $literal = $this->rawStringLiteral($expr, $line);
        } catch (Refusal) {
            return $this->resolve($expr, $line);
        }

        return [
            'rust' => $this->context->backend->bytes($literal),
            'kind' => 'bytes',
            'php' => $this->context->backend->bytes($literal),
        ];
    }

    /** Whether an expression is known at transpile time as a string, so no interpolation is needed. */
    private function foldsToALiteral(Expr $expr, int $line): bool
    {
        try {
            $this->rawStringLiteral($expr, $line);
        } catch (Refusal) {
            return false;
        }

        return true;
    }

    /**
     * `sprintf(<a literal format>, ...)` as the interpolated string it is equal to, or null.
     *
     * Only `%s` placeholders, and only as many as there are arguments. Anything else -- a width, a `%d`, a
     * positional `%1$s` -- is a different rendering, and answering it here would be inventing one: the point
     * of the rewrite is that the two spellings are the *same* string, not that one approximates the other.
     */
    private function sprintfAsInterpolation(Expr $expr): ?InterpolatedString
    {
        if (! $expr instanceof FuncCall
            || ! $expr->name instanceof Name
            || $expr->name->toString() !== 'sprintf'
            || count($expr->getArgs()) < 2
        ) {
            return null;
        }

        $arguments = $expr->getArgs();
        $format = array_shift($arguments);
        if (! $format->value instanceof String_) {
            return null;
        }

        $segments = explode('%s', $format->value->value);
        if (count($segments) !== count($arguments) + 1 || str_contains($format->value->value, '%')
            && substr_count($format->value->value, '%s') * 2 !== substr_count($format->value->value, '%') * 2
        ) {
            return null;
        }

        $parts = [];
        foreach ($segments as $index => $segment) {
            if ($segment !== '') {
                $parts[] = new InterpolatedStringPart($segment);
            }

            if (isset($arguments[$index])) {
                $parts[] = $arguments[$index]->value;
            }
        }

        return $parts === [] ? null : new InterpolatedString($parts, $expr->getAttributes());
    }

    /**
     * `array_filter(<a name list>, fn ($n) => $n !== A::class && ...)`, or null when it is another filter.
     *
     * @param array<Arg> $args
     * @return Descriptor|null
     */
    private function namesWithoutTheExcluded(array $args, int $line): ?array
    {
        $closure = $args[1]->value;
        if (! $closure instanceof ArrowFunction || count($closure->params) !== 1) {
            return null;
        }

        $parameter = $closure->params[0]->var;
        if (! $parameter instanceof Variable || ! is_string($parameter->name)) {
            return null;
        }

        $excluded = $this->excludedNames($closure->expr, $parameter->name, $line);
        if ($excluded === null) {
            return null;
        }

        $of = $this->resolve($args[0]->value, $line);
        if (! in_array($of['kind'], ['class-names', 'list', 'sole-class'], true)) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a name list with exclusions, which only the PHP target carries', $line);
        }

        // `sole-class` through its list rendering, for the reason the `in_array` branch records: the classes
        // a type names is a list, and the single-class reduction beside it answers null for the intersection
        // this filter exists to take apart.
        return [
            'rust' => self::PHP_ONLY,
            'kind' => 'class-names',
            'php' => $this->context->backend->call('names_except', [
                $of['kind'] === 'sole-class' ? $this->handlePart($of, 'listPhp', $line) : $this->operand($of),
                $this->byteSliceList($excluded),
            ]),
        ];
    }

    /**
     * The literals a `!==` conjunction on one parameter rules out, or null when the body is anything else.
     *
     * Recursive over `&&` so a filter excluding three names reads the same as one excluding two, and strict
     * about the shape: each operand has to compare *this* parameter against a name literal. Anything else --
     * a call, a loose comparison, a comparison of something else -- means the filter asks a question this has
     * no reading for, and returning null lets the refusal name the filter rather than a wrong answer.
     *
     * @return list<string>|null
     */
    private function excludedNames(Expr $body, string $parameter, int $line): ?array
    {
        if ($body instanceof BooleanAnd) {
            $left = $this->excludedNames($body->left, $parameter, $line);
            $right = $this->excludedNames($body->right, $parameter, $line);

            return $left === null || $right === null ? null : [...$left, ...$right];
        }

        if (! $body instanceof NotIdentical) {
            return null;
        }

        foreach ([[$body->left, $body->right], [$body->right, $body->left]] as [$subject, $against]) {
            if (! $subject instanceof Variable || $subject->name !== $parameter) {
                continue;
            }

            try {
                return [$this->rawStringLiteral($against, $line)];
            } catch (Refusal) {
                return null;
            }
        }

        return null;
    }

    /** Returns a Rust expression that is true exactly when the PHP predicate is true. */
    private function predicate(Expr $expr): string
    {
        if ($expr instanceof Variable && is_string($expr->name)
            && ($this->context->locals[$expr->name]['kind'] ?? null) === 'bool'
        ) {
            return $this->operand($this->context->locals[$expr->name]);
        }

        if ($expr instanceof StaticCall) {
            return $this->staticHelperPredicate($expr);
        }

        if ($expr instanceof Instanceof_) {
            return $this->instanceofPredicate($expr);
        }

        if ($expr instanceof MethodCall) {
            return $this->methodPredicate($expr);
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Name) {
            return $this->functionPredicate($expr);
        }

        if ($expr instanceof NotIdentical || $expr instanceof Identical) {
            $equal = $this->equality($expr->left, $expr->right, $expr->getStartLine());

            return $expr instanceof NotIdentical ? "!({$equal})" : $equal;
        }

        if ($expr instanceof GreaterOrEqual || $expr instanceof Greater
            || $expr instanceof SmallerOrEqual || $expr instanceof Smaller
        ) {
            return $this->intComparison($expr);
        }

        if ($expr instanceof Bool_) {
            return $this->boolCast($expr);
        }

        if ($expr instanceof Isset_) {
            return $this->issetOverConstant($expr);
        }

        return $this->remainingPredicate($expr);
    }

    /**
     * The predicate shapes that are not calls, comparisons or `instanceof`.
     *
     * Split off so {@see predicate()} stays a dispatch. A `match` used as a set membership test, and a bare
     * flag read on an argument, are the two that reach here.
     */
    private function remainingPredicate(Expr $expr): string
    {
        if ($expr instanceof Match_) {
            return $this->matchAsOneOf($expr);
        }

        // `$arg->unpack` is a bare flag read used as a condition. php-parser sets it on the `Arg`; Mago spells
        // a spread only in the argument's text, which is what the helper reads.
        if ($expr instanceof PropertyFetch) {
            $subject = $this->resolve($expr, $expr->getStartLine());
            if ($subject['kind'] === 'argument-unpack') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a spread-argument test, which only the PHP target carries', $expr->getStartLine());
                }

                return 'Support::argumentIsUnpacked(' . $this->operand($subject) . ')';
            }

            if ($subject['kind'] === 'config-bool') {
                return $this->operand($subject);
            }
        }

        throw new Refusal('condition outside the vocabulary: ' . $this->describe($expr), $expr->getStartLine());
    }

    private function staticHelperPredicate(StaticCall $expr): string
    {
        if (! $expr->class instanceof Name) {
            throw new Refusal('static call on a dynamic class name', $expr->getStartLine());
        }

        $helper = $expr->class->getLast();
        $method = $this->memberName($expr->name, $expr->getStartLine());
        $args = $expr->getArgs();

        // `Strings::match($subject, $pattern)` as a bare condition rather than through `=== null`. The truthy
        // and the non-null answers are the same one: Nette returns the capture array or null, and a match of
        // the empty string still gives `['']`, which is a non-empty array. So this reduces to the test
        // {@see patternTest()} already emits, and reaching it from here is the whole of the change — the
        // helper, its semantics and its `bytesValue()` handling of a pattern's backslashes were already there.
        $match = $this->patternTest($expr, $expr->getStartLine());
        if ($match !== null) {
            return $match;
        }

        if ($helper === 'NamingHelper' && $method === 'isName' && count($args) === 2) {
            $literal = $this->stringLiteral($args[1]->value, $expr->getStartLine());

            return $this->nameEquals($this->resolve($args[0]->value, $expr->getStartLine()), $literal, $expr->getStartLine());
        }

        // The plural, whose body is `array_any($names, fn ($name) => self::isName($node, $name))` — the same
        // question of a list, which {@see oneOf} already answers. Found by auditing what refusals name rather
        // than by reading the vocabulary: without this the call falls through to generic resolution, which
        // tries to resolve the list and refuses with `access path outside the vocabulary: Expr_Array`. Two
        // rules were refused that way, and the array literal was never the obstacle.
        if ($helper === 'NamingHelper' && $method === 'isNames' && count($args) === 2) {
            return $this->oneOf(
                $args[0]->value,
                $this->stringList($args[1]->value, $expr->getStartLine()),
                'NamingHelper::isNames()',
                $expr->getStartLine(),
                $this->classNameList($args[1]->value, $expr->getStartLine()),
            );
        }

        if ($helper === 'MethodCallNameAnalyzer' && $method === 'isThisMethodCall' && count($args) === 2) {
            $literal = $this->stringLiteral($args[1]->value, $expr->getStartLine());

            return $this->context->backend->call('is_this_method_call', [
                ...(Transpiler::$target === 'php' ? ['$context', '$node'] : ['node']),
                $this->context->backend->bytes($literal),
            ]);
        }

        // `self::other()` inside an analyzer class already being inlined: the class is the one we are in, so it
        // needs no lookup. Without this, `findClassByName('self')` finds nothing and the refusal names `self`,
        // which points at no file anyone can open.
        if (in_array($helper, ['self', 'static'], true) && $this->context->currentClass instanceof ClassLike) {
            return $this->inlineMethod($this->context->currentClass, $method, array_values($args), $expr->getStartLine(), $this->context->useMap);
        }

        // Any other static helper whose source we can find is inlined rather than hand-translated — unless a
        // runtime helper stands in for it. Asked here rather than at the call site because the table is keyed
        // on the fully qualified name, and only the index knows which file a short name resolved to.
        $helperClass = $this->findClassByName($helper);
        if ($helperClass !== null) {
            $stood = $this->staticHelperStandIn($helperClass, $method, $args, $expr->getStartLine());
            if ($stood !== null) {
                return $stood;
            }

            return $this->inlineMethod($helperClass['class'], $method, array_values($args), $expr->getStartLine(), $helperClass['uses']);
        }

        throw new Refusal("unknown static helper {$helper}::{$method}()", $expr->getStartLine());
    }

    /**
     * `$ruleError = RuleErrorBuilder::...; $ruleErrors[] = $ruleError;` — one append written in two statements.
     *
     * Several rules in the corpus write it this way, and the one-statement form beside it was already taken.
     * The message was taken at the assignment and remembered as the pending report; this is the statement that
     * says the original *collects* it, so the report goes here and the loop carries on — an append rather than
     * a `return` is what says the rule does not stop at the first finding.
     *
     * Without this arm the append fell through to generic resolution and refused with `unknown local
     * $ruleError`, which names a variable that is not the obstacle.
     *
     * @return bool whether the append was taken, so the caller emits nothing for it
     */
    private function takesThePendingReport(Expr $target, Expr $value): bool
    {
        if (! $target instanceof ArrayDimFetch || $target->dim instanceof Expr) {
            return false;
        }

        if (! $value instanceof Variable || $this->context->pendingReport === null) {
            return false;
        }

        if ($value->name !== $this->context->pendingReport) {
            return false;
        }

        $this->context->lines[] = $this->reportNode();
        $this->context->reportedInline = true;
        $this->context->reportTaken = true;
        $this->context->pendingReport = null;

        return true;
    }

    /**
     * `$variable->name instanceof Expr` — php-parser types a variable's name as `string|Expr`, so the
     * test asks whether the name is *computed*. The name resolves to bytes and a string cannot answer it,
     * which is what `no node predicate for instanceof Expr on a bytes` was saying.
     *
     * In Mago the question is the owner's node kind: a written `$x` is a `DirectVariable`, and `$$x` and
     * `${expr}` are `IndirectVariable` and `NestedVariable`. `HOOK_KINDS[Variable::class]` registers all
     * three and its docblock already says a rule asking `is_string($node->name)` is asking which fired —
     * this is the same question asked of a node the rule navigated to, answered off the `of` the name
     * read carries.
     *
     * Not folded to false, which was the tempting shortcut: the rule's earlier guard requires
     * php-parser's `Variable`, and that covers all three kinds, so `$$x = $this->service;` reaches this
     * test and PHPStan answers true and stays silent. Folding would report it.
     */
    private function computedNameTest(string $owner, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a computed-name test, which only the PHP target carries', $line);
        }

        return '! ' . $this->context->backend->call('node_kind_is', [
            '$context',
            $owner,
            $this->context->backend->bytes('DirectVariable'),
        ]);
    }

    /**
     * The runtime helper that stands in for a static collaborator method, or null when none does.
     *
     * The same table {@see resolveCollaboratorCall()} reads, reached from the other kind of call. A helper
     * stands in for exactly the methods whose statements do not translate, so this has to be asked *before*
     * the inliner runs — otherwise the refusal names a statement inside a file the rule under test does not
     * even declare.
     *
     * Only the PHP target. The Rust targets have no runtime to call, and refusing by name here leaves them
     * saying what is missing rather than inlining a body that will refuse a few lines further in.
     *
     * @param array{class: ClassLike, uses: array<string, string>, namespace: string|null} $helperClass
     * @param array<Arg> $args
     */
    private function staticHelperStandIn(array $helperClass, string $method, array $args, int $line): ?string
    {
        $entry = Vocabulary::COLLABORATOR_CALLS[$this->fullyQualified($helperClass) . '::' . $method] ?? null;
        if ($entry === null) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal("{$method}() is answered by a runtime helper, which only the PHP target carries", $line);
        }

        $arguments = $this->collaboratorArguments($entry, $args, $method, $line);
        $this->context->runtimeHelpers[explode('::', $entry['helper'])[0]] = true;

        return $entry['helper'] . '(' . implode(', ', $arguments) . ')';
    }

    private function instanceofPredicate(Instanceof_ $expr): string
    {
        if (! $expr->class instanceof Name) {
            throw new Refusal('instanceof with a dynamic class', $expr->getStartLine());
        }

        $wanted = $this->resolveClassName($expr->class);
        $subject = $this->resolve($expr->expr, $expr->getStartLine());

        // `$type instanceof TypeWithClassName` asks whether the type names one class, and every rule that asks
        // goes on to use that name — so the descriptor is the name, and the test is that there is one. The same
        // reduction the receiver-typed rules already use for `getObjectClassReflections()`.
        if ($subject['kind'] === 'type' && $wanted === 'PHPStan\Type\TypeWithClassName') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a class-named type test, which only the PHP target carries', $expr->getStartLine());
            }

            return 'Support::soleObjectClass(' . $this->operand($subject) . ') !== null';
        }

        // `$type instanceof ConstantStringType` asks whether the type is one literal string. Mago renders such
        // a type as plain `string`, and carries the literal on the scalar's refinement — probed, because the
        // rendering answers "not constant" for every string there is.
        if ($subject['kind'] === 'type' && $wanted === 'PHPStan\Type\Constant\ConstantStringType') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a constant-string type test, which only the PHP target carries', $expr->getStartLine());
            }

            return isset($subject['of'])
                ? 'Support::constantStringAt($context, ' . $subject['of'] . ') !== null'
                : 'Support::constantStringOf(' . $this->operand($subject) . ') !== null';
        }

        // `$type instanceof ErrorType`  the *inverse* of the null test below, and both rules that ask it read
        // `ErrorType` as a reason to stay silent. {@see Runtime\RuleLevel::narrowedReceiverType()} already
        // folds `ErrorType` to null for the same reason its siblings do, so the descriptor carries no
        // `ErrorType` to compare against and the question is whether the narrowing produced anything.
        if (in_array($subject['kind'], ['type', 'type-without-null'], true)
            && $wanted === 'PHPStan\Type\ErrorType'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('an error-type test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->operand($subject) . ' === null';
        }

        // `$type instanceof Type` narrows nothing — every type is one — so it asks only whether the resolution
        // produced anything. `NoInstanceOfStaticReflectionRule` reads it that way: its resolver answers null
        // for the nodes its union guard admitted and it does not read, and this guard is how the rule
        // declines them. The two tests above narrow a *shape*; this one is the null test, which is why it
        // renders as a comparison rather than as a question.
        if (in_array($subject['kind'], ['type', 'type-without-null'], true) && $wanted === 'PHPStan\Type\Type') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a resolved-type null test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->operand($subject) . ' !== null';
        }

        // `$type instanceof ObjectType` is a *type* test, not a node test.
        if ($wanted === ObjectType::class) {
            // A null-stripped type is still a type; the kind only records that `removeNull` was applied.
            if (! in_array($subject['kind'], ['type', 'type-without-null'], true)) {
                throw new Refusal('ObjectType test on something that is not a resolved type', $expr->getStartLine());
            }

            if (Transpiler::$target === 'php') {
                // The descriptor already carries how the type is reached, and which requirement that needs was
                // recorded where it was built. This used to insist on the receiver, on the belief that no other
                // position was exposed; a probe says a node hook can ask about any sub-expression.
                return $this->context->backend->call('type_is_named_object', [$this->operand($subject)]);
            }

            return "support::type_is_named_object(context, {$subject['rust']})";
        }

        // `$node instanceof MethodCall` on the hook node of a rule registered for every expression: the branch
        // says which concrete kind it handles, and the plugin registered all of them, so the test is a
        // node-kind test. Only where the hook names its kinds — elsewhere the hook *is* the kind and the
        // question is settled by which hook fired.
        // `$type instanceof UnionType` — Mago models a type as its atomic parts, so a union is one with more
        // than one part. True of `A|null` on both sides, which is the case a count would otherwise disagree on.
        if ($wanted === 'PHPStan\\Type\\UnionType' && in_array($subject['kind'], ['type', 'type-without-null'], true)) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a union-type test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->context->backend->call('type_is_union', [$this->operand($subject)]);
        }

        // `$node->name instanceof Identifier` — php-parser types a written member name as an identifier and a
        // computed one as an expression. Mago spells the same split structurally, which is what this reads.
        if ($wanted === Identifier::class && $subject['kind'] === 'name-part') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a written-name test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->context->backend->call('is_written_name', [$this->operand($subject)]);
        }

        // `$arrayItem->key instanceof Expr` on a field php-parser types `?Expr`. There the test is the
        // presence of the value, not its shape: an element written without a key has none, and every other
        // element's key is an expression by construction. Kept apart from the dynamic-name arm below, which
        // reads the same source text and asks the opposite question — the first version of this rule went
        // through that arm and skipped exactly the string keys it exists to report.
        if ($wanted === Expr::class && $subject['kind'] === 'expr-option') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a nullable field, which only the PHP target navigates', $expr->getStartLine());
            }

            return $this->operand($subject) . ' !== null';
        }

        // `$node->class instanceof Expr` — php-parser types a written class part as `Name` and anything computed
        // as an expression, so this asks "is the class dynamic". Mago has no such split in the tree; the
        // question is whether the part is a written name.
        if ($wanted === Expr::class && $subject['kind'] === 'bytes' && isset($subject['of'])) {
            return $this->computedNameTest((string) $subject['of'], $expr->getStartLine());
        }

        if ($wanted === Expr::class && in_array($subject['kind'], ['expr', 'name-expr', 'name-part'], true)) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a dynamic-name test, which only the PHP target carries', $expr->getStartLine());
            }

            // Two spellings of the same question, and they need different helpers. A *class* part arrives
            // unwrapped, so a written one is a name node. A *member* part arrives as its selector, which is
            // never a name node — asking `isName()` of one answers false for every call there is, and the
            // guard would then report on all of them.
            $helper = $subject['kind'] === 'name-part' ? 'is_written_name' : 'is_name';

            return '! ' . $this->context->backend->call($helper, [$this->operand($subject)]);
        }

        if ($subject['kind'] === 'hook-node'
            && isset(Vocabulary::EXPRESSION_KINDS[$wanted])
            && $this->context->hookKinds !== []
        ) {
            if (! in_array(Vocabulary::EXPRESSION_KINDS[$wanted], $this->context->hookKinds, true)) {
                return $this->unreachable("this plugin does not register {$wanted}, so the branch never runs");
            }

            // `instanceof MethodCall` also holds for `?->` on PHPStan's side: it desugars a nullsafe call into
            // a `MethodCall` carrying a `virtualNullsafeMethodCall` attribute, which is why
            // `hihaho/phpstan-rules` has a trait method that tests for exactly that. Mago keeps the two kinds
            // apart, so the test has to name both or the port stays silent where the original reports —
            // measured on a fixture pair, where PHPStan reported the nullsafe call and the port did not.
            $kinds = [Vocabulary::EXPRESSION_KINDS[$wanted]];
            if ($wanted === MethodCall::class && in_array('NullSafeMethodCall', $this->context->hookKinds, true)) {
                $kinds[] = 'NullSafeMethodCall';
            }

            $tests = [];
            foreach ($kinds as $kind) {
                $tests[] = $this->context->backend->call('node_kind_is', ['$context', '$node', $this->context->backend->bytes($kind)]);
            }

            return count($tests) === 1 ? $tests[0] : '(' . implode(' || ', $tests) . ')';
        }

        // `$node instanceof BinaryOp\Div` and `$node instanceof AssignOp\Div` — php-parser gives every
        // operator its own class, and Mago keeps the operator as a child of one kind. So the test is the
        // operator's own text, and that alone: the helper matches a child of a named `NodeKind`, so the
        // `Binary` reader answers false for an `Assignment` and vice versa. {@see Vocabulary::OPERATOR_KINDS}
        if ($subject['kind'] === 'hook-node' && isset(Vocabulary::OPERATOR_KINDS[$wanted])) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('an operator test, which only the PHP target carries', $expr->getStartLine());
            }

            [$helper, $operator] = Vocabulary::OPERATOR_KINDS[$wanted];

            return $this->context->backend->call($helper, ['$context', '$node', $this->context->backend->bytes($operator)]);
        }

        if ($wanted === Class_::class && $subject['kind'] === 'hook-node') {
            return $this->classHookIsClass();
        }

        if ($subject['kind'] === 'hint-option' || $subject['kind'] === 'hint') {
            $suffix = $subject['kind'] === 'hint-option' ? '_option' : '';
            $hintPredicates = [
                UnionType::class => 'hint_is_union',
                IntersectionType::class => 'hint_is_intersection',
                Name::class => "hint{$suffix}_is_name",
            ];
            if (! isset($hintPredicates[$wanted])) {
                throw new Refusal("instanceof {$wanted} on a type hint", $expr->getStartLine());
            }

            // `hint_option_is_name` and `hint_is_name` differ only in whether the hint may be absent,
            // which a null-tolerant PHP helper covers with one name.
            $helper = Transpiler::$target === 'php'
                ? str_replace('_option', '', $hintPredicates[$wanted])
                : $hintPredicates[$wanted];

            return $this->context->backend->call($helper, [$this->operand($subject)]);
        }

        if ($wanted === ClassReflection::class) {
            // `$x instanceof ClassReflection` where `$x` came from `getClass(<a value>)`. The reflection object
            // has no equivalent here — the handle *is* the name — so the test is whether the codebase knows
            // that name, which is the `hasClass()` the producing helper guards with. Emitted rather than
            // folded away: whether that guard has already run is a fact about the inliner, and a redundant
            // test is cheap where a wrong assumption is not.
            if ($subject['kind'] === 'named-class') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a named-class test, which only the PHP target carries', $expr->getStartLine());
                }

                return $this->context->backend->call('class_exists', ['$context', $this->operand($subject)]);
            }

            if ($subject['kind'] !== 'class-reflection') {
                // Names what it is. A rule holding a `?ClassReflection` the package *wires* — the facade
                // reflection two debug rules take in their constructor — is stopped by that service having no
                // equivalent, not by the `instanceof` around it, and the old message hid which.
                throw new Refusal(sprintf(
                    'ClassReflection test on a %s%s',
                    $subject['kind'],
                    $subject['kind'] === 'service' ? ', which the plugin has no equivalent for' : '',
                ), $expr->getStartLine());
            }

            return $this->context->classFrom === 'metadata'
                ? $this->alwaysHolds('a declaration hook fires inside a class-like, so there is always an enclosing class')
                : $this->context->backend->call('is_in_class', Transpiler::$target === 'php' ? ['$context', '$node'] : ['context']);
        }

        if ($subject['kind'] === 'name-selector') {
            if ($wanted === Identifier::class) {
                return $this->context->backend->call('selector_is_identifier', [$this->operand($subject)]);
            }

            throw new Refusal("instanceof {$wanted} on a member selector", $expr->getStartLine());
        }

        // `$node->name instanceof Identifier` on the class-like under analysis asks whether it is named, and
        // an anonymous class is the one that is not. This folded to always-true while the class hook could
        // not fire for one; it registers `AnonymousClass` now, so the question is real and the node's own kind
        // answers it — the same move `isAnonymous()` made, and this comment used to cite that fold as its
        // reason.
        if ($wanted === Identifier::class
            && ($subject['key'] ?? null) === '$node->name'
            && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)
        ) {
            if (Transpiler::$target !== 'php') {
                return $this->alwaysHolds(
                    'the Rust class hook fires for a named class-like only, so a declaration here always has a name',
                );
            }

            return '! ' . $this->context->backend->call(
                'declaration_kind_is',
                ['$context', '$node', $this->context->backend->bytes('AnonymousClass')],
            );
        }

        // `$node instanceof ClassMethod` inside a helper that takes `ClassLike|ClassMethod`: the caller passed a
        // method declaration, so the narrowing holds by construction here.
        if ($subject['kind'] === 'method-decl' && $wanted === ClassMethod::class) {
            return $this->alwaysHolds('the caller passed a method declaration, so this narrowing holds by construction');
        }

        // And the other caller of the same helper. A class-like declaration is never a method one, so the
        // narrowing cannot hold — which is what makes the rest of that conjunct unreachable rather than
        // untranslatable.
        if ($subject['kind'] === 'hook-node'
            && $wanted === ClassMethod::class
            && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)
        ) {
            return 'false';
        }

        // `$firstItem instanceof ArrayItem` asks whether the literal has an element at that position, since
        // php-parser can hold a hole there and the read answers null.
        if ($subject['kind'] === 'array-element') {
            return $this->operand($subject) . ' !== null';
        }

        // The same test on a method *looked up by name* is a real question, and dropping it was a defect: the
        // lookup answers null for a class that declares no such method, and every predicate below is
        // null-tolerant, so a missing provider reported as a non-static one.
        if ($subject['kind'] === 'maybe-method-decl' && $wanted === ClassMethod::class) {
            return $this->operand($subject) . ' !== null';
        }

        // `$docComment instanceof Doc` asks whether the declaration has a docblock at all, and the descriptor is
        // already its text, so the question is whether that text exists.
        // `$docComment instanceof Doc` asks whether the declaration has a docblock at all, and `$parsed
        // instanceof PhpDocNode` asks the same of a parse that only happens when there is one. Both are "is
        // there a docblock here", and the descriptor is already its text.
        if ($subject['kind'] === 'docblock') {
            if ($wanted !== Doc::class && $wanted !== 'PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode') {
                throw new Refusal("instanceof {$wanted} on a docblock", $expr->getStartLine());
            }

            return $this->operand($subject) . ' !== null';
        }

        // `$arg->value instanceof ConstFetch` asks whether the value is a bare constant name. Mago splits that
        // across two node kinds — a keyword `Literal` for true/false/null, a `ConstantAccess` for anything else
        // — so it is one helper rather than a node-kind test.
        if ($wanted === ConstFetch::class) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a constant-name test, which only the PHP target carries', $expr->getStartLine());
            }

            return 'Support::isConstantName(' . $this->operand($subject) . ')';
        }

        // `$arg->name instanceof Identifier` asks whether the call named the parameter. php-parser answers it
        // with a nullable field; Mago answers it with the node kind under `Argument`.
        if ($subject['kind'] === 'argument-name') {
            if ($wanted !== Identifier::class) {
                throw new Refusal("instanceof {$wanted} on an argument name", $expr->getStartLine());
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('a named-argument test, which only the PHP target carries', $expr->getStartLine());
            }

            return 'Support::argumentIsNamed(' . $this->operand($subject) . ')';
        }

        // `$classLike->name instanceof Identifier` asks whether a class-like is named, which php-parser
        // answers with a nullable field because it models an anonymous class as a `Class_` with no name. Mago
        // gives an anonymous class its own node kind, `AnonymousClass` — probed, not assumed — so a search for
        // class-likes cannot return one and the question is already settled for everything the loop sees.
        if ($subject['kind'] === 'class-like-name') {
            if ($wanted !== Identifier::class) {
                throw new Refusal("instanceof {$wanted} on a class-like's name", $expr->getStartLine());
            }

            return $this->alwaysHolds(
                'a class-like found by a subtree search is always named: Mago models an anonymous class as its '
                . 'own node kind, which a search for classes, interfaces, traits and enums never returns',
            );
        }

        // `$node->namespacedName instanceof Name` on a class-like declaration. PHPStan makes that property
        // null for an anonymous class, which is the only way the test can fail — and a class-like hook never
        // receives one, for the reason the branch above already measured: Mago models an anonymous class as its
        // own `AnonymousClass` kind, and the hook registers `Class`, `Enum` and `Interface`. Probed a second
        // time from this side: a `Class` hook over a file holding an anonymous class fired once, for the named
        // one.
        //
        // Folded rather than translated, because the translation was wrong. `instanceof Name` on a name *string*
        // emitted `Support::isName()`, whose parameter is a `Part` — so the plugin would have died with a
        // TypeError the first time the rule ran. Nothing caught it because neither corpus rule reaching this
        // emits, which is luck rather than safety.
        if ($wanted === Name::class && $subject['kind'] === 'class-name'
            && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)
        ) {
            return $this->alwaysHolds(
                'a class-like declaration reaching this hook always has a qualified name: PHPStan leaves it '
                . 'null only for an anonymous class, and Mago gives those their own node kind, which this hook '
                . 'does not register',
            );
        }

        // `$node instanceof Interface_` inside a class-like hook that registers several kinds. The rule is
        // asking which of its targets fired, and the node's own kind answers it — `Support::declarationKindIs`
        // was already there for the reflection spelling of the same question, so nothing new runs.
        //
        // Against the node's kind rather than the rule's `instanceof` class, because the two disagree on the
        // one that matters: php-parser's `Class_` is the base of `Interface_` and `Trait_` in name only, and
        // Mago gives each declaration its own kind.
        if ($subject['kind'] === 'hook-node'
            && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)
            && isset(self::DECLARATION_KINDS[$wanted])
        ) {
            return $this->declarationKindIs(self::DECLARATION_KINDS[$wanted], self::DECLARATION_KINDS[$wanted]);
        }

        if ($subject['kind'] === 'extends') {
            if ($wanted === Name::class) {
                return $this->context->backend->call('has_extends', Transpiler::$target === 'php' ? ['$context', '$node'] : ['node']);
            }

            throw new Refusal("instanceof {$wanted} on an extends clause", $expr->getStartLine());
        }

        // `$implement instanceof FullyQualified` over a list of names the *codebase* resolved. The blanket
        // refusal below is right about the general case and wrong about this one: the question is whether the
        // name arrives resolved, and every entry in `directParentInterfaces` does — metadata resolves them,
        // and so does PHPStan's own name resolution before a rule sees the tree. So the test holds for every
        // item the loop can see.
        //
        // Sound only because the comparison that follows reads the same resolved list. Metadata answers
        // lowercased, which the name comparison already folds for a metadata-sourced list — that fold is what
        // keeps this from being the approximation the refusal below warns about.
        if ($wanted === FullyQualified::class && $subject['kind'] === 'class-name'
            && ($subject['as'] ?? null) === 'metadata-name'
        ) {
            return $this->alwaysHolds(
                'every name in this list arrived resolved: the codebase resolved it, and PHPStan resolves '
                . 'names before a rule sees the tree, so there is no unresolved spelling for the loop to skip',
            );
        }

        // `$node->class instanceof FullyQualified` is *not* a question about the spelling, which is what it
        // reads like. PHPStan resolves names before a rule sees the tree, so an imported `Guard::keep()`
        // arrives as a `FullyQualified` node holding the resolved name — measured, not reasoned about: a
        // fixture translating it as a written-name test went silent on the imported call while the original
        // reported it. Answering it needs the resolved name on both sides of the comparison that follows, and
        // `Support::nameEquals()` compares the text as written, so this is refused rather than approximated.
        if ($wanted === FullyQualified::class) {
            throw new Refusal(
                'instanceof FullyQualified, which PHPStan answers after its own name resolution: an imported '
                . 'name arrives as one too, so the test is about resolution rather than spelling and the '
                . 'comparison after it would have to read resolved names',
                $expr->getStartLine(),
            );
        }

        // `$node instanceof PreInc` in a body four rules share, each hooking one cell of the prefix/postfix
        // times increment/decrement grid. The hook fires for one php-parser class, so the test is decided
        // here — true for the class this rule registered, false for its three siblings.
        //
        // Narrow on purpose. Both classes have to be hook entries that sit on the same Mago node *and* carry
        // a gate, which is the situation the fold is about: several php-parser classes share one node kind
        // and the operator in a child tells them apart. A virtual PHPStan node is excluded by it —
        // `$node->getOriginalNode() instanceof Class_` inside the class hook is a real runtime question, and
        // answering it from the hook entry would fold it to false.
        $registered = Vocabulary::HOOKS[$this->context->nodeType] ?? null;
        $tested = Vocabulary::HOOKS[$wanted] ?? null;
        if ($subject['kind'] === 'hook-node'
            && $this->context->hookKinds === []
            && $registered !== null
            && $tested !== null
            && isset($registered['gate'], $tested['gate'])
            && $registered['node'] === $tested['node']
        ) {
            return $wanted === $this->context->nodeType
                ? $this->alwaysHolds('this hook fires for one operator, and this is the node class it registered')
                : 'false';
        }

        // `$args[0] ?? null` then `! $firstArg instanceof Arg`, which is a null-guard wearing a type test:
        // php-parser's `getArgs()` yields `Arg` objects, so the class is never in question and the only
        // thing the test can decide is whether an argument was there. `NoGetRepositoryOutsideServiceRule`
        // was rewritten into this shape upstream and stopped emitting on it.
        //
        // Faithful for both producers of this kind, which is why it reads the *kind* rather than the source
        // expression: `Support::argumentAt()` answers `?Part`, null exactly when the index is absent, and an
        // element of an `args` iteration is never null, where the original is tautologically true as well.
        //
        // **Named unsafe cell, and deliberately unpriced: first-class callable syntax.** `foo(...)` makes
        // php-parser return a `VariadicPlaceholder`, so the original answers *false* while this answers
        // whatever mago's argument list does there. An example line was added to price it and does not:
        // `NoGetRepositoryOutsideServiceRule` treats "no argument" and "an argument that is not a literal
        // class name" as the same dynamic case, so both engines stay silent whichever way mago answers, and
        // the gate passing over that line is agreement on zero rather than evidence. Settling it needs a
        // rule that reports on the no-argument branch; no rule in the corpus has one.
        //
        // Gated on this one class and this one kind. The contrast is in the same upstream release:
        // `NoReturnSetterMethodRule` asks `instanceof Identifier` of a `returnType`, where the class really
        // is the question, and a widened arm would collapse it to a presence test that is always true.
        if ($wanted === Arg::class && $subject['kind'] === 'argument') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('an argument-presence test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->operand($subject) . ' !== null';
        }

        if (! isset(Vocabulary::NODE_PREDICATES[$wanted])) {
            $impossible = $this->impossibleNodePredicate($wanted, $expr->getStartLine());
            if ($impossible !== null) {
                return $impossible;
            }

            throw new Refusal("no node predicate for instanceof {$wanted} on a {$subject['kind']}", $expr->getStartLine());
        }

        $this->rememberNarrowedKind($expr->expr, $subject, $wanted);

        return $this->nodePredicate(Vocabulary::NODE_PREDICATES[$wanted], $subject, $wanted, $expr->getStartLine());
    }

    /**
     * Records that an expression has been tested for a node kind, so later reads of its fields navigate it.
     *
     * {@see rememberRefined()} is the same idea for a guard that *binds*, and it does not reach a helper the
     * inliner takes as a predicate: there the guard becomes a conjunct of a boolean expression, no binding
     * statement is emitted, and nothing records what the test established. `NoRoutingPrefixRule` is the shape
     * — `! $methodCall->var instanceof MethodCall` and then `$parentCaller->name` — and without this the field
     * read falls through to the `ConstFetch` arm, which answers `Support::constantNameText()` about a method
     * call.
     *
     * That mis-resolution is worse than it looks. The rule's own `instanceof Identifier` is what refused; had
     * the rule written only `$parentCaller->name->toString() !== 'import'`, the comparison would have
     * translated and compared null against `'import'`, so every `@FrameworkBundle` import the original allows
     * would have been reported. The narrowing is the fix; the refusal was the alarm.
     *
     * Kept as the node kind rather than a field map, because {@see Vocabulary::FIELDS} is already keyed by one
     * and the `as` lookup already consults it — this only says which key to use.
     *
     * @param Descriptor $descriptor
     */
    private function rememberNarrowedKind(Expr $subject, array $descriptor, string $wanted): void
    {
        $kind = Vocabulary::HOOKS[$wanted]['kind'] ?? null;
        if (! in_array($descriptor['kind'], self::NARROWABLE_KINDS, true)
            || $kind === null
            || ! isset(Vocabulary::FIELDS[$kind])
        ) {
            return;
        }

        $key = $this->exprKey($subject);

        $this->context->narrowedKinds[$key] = $kind;
    }

    /**
     * The whole-type shape tests, by the PHPStan query that asks them.
     *
     * Each is the union rule PHPStan's `yes` means: every atomic has to qualify, so `bool|null` is a `maybe`
     * there and is not one here either. Value is the runtime helper and the noun a refusal names.
     *
     * `isLiteralString()` reads the same refinement `getConstantStrings()` does, so a rule that asks both
     * questions gets consistent answers; `isObject()` carries one divergence, stated on `Types::typeIsObject()`.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    /**
     * The definite-truthiness tails, by the PHPStan query that asks them, to the runtime helper.
     *
     * A map rather than a pair of comparisons so the arm reading it is one lookup: this method is in the
     * baseline for cognitive complexity, and an `||` here costs more than the table does.
     */
    private const array TRUTHINESS_TAILS = [
        'isTrue' => 'type_is_definitely_truthy',
        'isFalse' => 'type_is_definitely_falsy',
    ];

    private const array TYPE_SHAPE_QUERIES = [
        'isBoolean' => ['type_is_boolean', 'boolean-type'],
        'isLiteralString' => ['type_is_literal_string', 'literal-string'],
        'isObject' => ['type_is_object', 'object-type'],
        'canCallMethods' => ['type_can_call_methods', 'method-callable-type'],
    ];

    /**
     * `->isTrue()` or `->isFalse()` on the *boolean cast* of a type, which is one question about the type.
     *
     * Mago has no boolean cast of a type -- only `MixedType` carries truthiness -- so it is computed from the
     * atomics in {@see Truthiness}, and `->toBoolean()` resolves to a
     * `boolean-cast` marker carrying its receiver rather than to a boolean object.
     *
     * **This is the one predicate in this class whose error direction is inverted, and that class is worth
     * reading before changing this.** Its consumer stays quiet only when every union member is definitely
     * truthy or definitely falsy and both occur, so answering "cannot tell" makes the rule *report*.
     * Under-detecting is the unsafe direction, which is the opposite of every other refusal here.
     *
     * Reading the descriptor rather than the call chain is what carries the local: `ArrayFilterStrictRule`
     * writes `$booleanType = $innerType->toBoolean();` and asks the question a statement later, so a
     * chain-shaped match sees `->isTrue()` on a variable and refuses.
     *
     * @param string $helper the runtime helper, from {@see TRUTHINESS_TAILS}
     * @param string $name    the PHPStan query, for the refusal to name
     */
    private function definiteTruthinessTest(Expr $receiver, string $helper, string $name, int $line): string
    {
        $of = $this->resolve($receiver, $line);
        if ($of['kind'] !== 'boolean-cast') {
            throw new Refusal(
                "->{$name}() on a {$of['kind']} rather than on the boolean cast of a type, which is the only "
                . 'receiver a definite-truthiness helper can answer for',
                $line,
            );
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('a definite-truthiness test, which only the PHP target carries', $line);
        }

        return $this->context->backend->call($helper, [$this->operand($of)]);
    }

    /**
     * `<a type>->toBoolean()` as a marker carrying its receiver, rather than as a boolean.
     *
     * PHPStan answers this with a boolean *type* -- `true`, `false`, or the undecided `bool` -- and mago has
     * no equivalent: a boolean cast of a type is not in the SDK's model, and only `MixedType` carries
     * truthiness at all.
     *
     * So nothing is computed here and the question is asked at the `->isTrue()` / `->isFalse()` tail that
     * reads this kind. That keeps the undecided third state out of the port entirely, which is the same
     * reason `->no()` is refused: `bool` as a *value* has nowhere to live here, while "definitely true" and
     * "definitely false" are each one predicate.
     *
     * @return Descriptor
     */
    private function booleanCastOf(Expr $receiver, int $line): array
    {
        $of = $this->resolve($receiver, $line);
        if (! in_array($of['kind'], ['type', 'type-without-null'], true)) {
            throw new Refusal("toBoolean() of a {$of['kind']} rather than of an inferred type", $line);
        }

        return ['rust' => self::PHP_ONLY, 'kind' => 'boolean-cast', 'php' => $this->operand($of)];
    }

    /**
     * A trinary-logic tail: `->yes()`, `->no()` or `->maybe()` on a type or scope query.
     *
     * `maybe` reaches here only for `hasVariableType`, which is the one query carrying a third state of its
     * own; every other query refuses it below, because the arms here render a tail as `yes` or its negation.
     *
     * This docblock used to sit two members up, above `TYPE_SHAPE_QUERIES`, where it annotated a constant
     * that has no `$tail`. Narrowing the parameter is what surfaced that: PHPStan read the tail as a bare
     * `string` and rejected the call, which is the only reason anyone looked.
     *
     * @param 'maybe'|'no'|'yes' $tail
     */
    private function trinaryTailPredicate(MethodCall $inner, string $tail, int $line): string
    {
        $name = $this->memberName($inner->name, $line);
        $args = $inner->getArgs();

        // `->no()` is not `! ->yes()`, and collapsing it that way is wrong on exactly the types PHPStan
        // answers `Maybe` for. Measured on a real corpus: of 243822 inferred types, 4.23 % would make an
        // `isNull()` a `Maybe` and 0.88 % an `isBoolean()` — so the third state is reachable, not theoretical.
        //
        // Refused rather than emitted, and it costs nothing today. Counted by grep over the seven corpus
        // packages the census names -- which is the configuration, because a wider checkout answers
        // differently -- there are 90 trinary tails: 83 `->yes()`, six `->no()`, one `->maybe()`. Every rule
        // using either of the latter two refuses or is not a census rule at all, checked rule by rule rather
        // than asserted, so **no emitting rule uses `->no()` or `->maybe()`**.
        //
        // The figure this replaces said 86 of 93 and could not be re-derived from any package set in the
        // checkout. It is restated rather than carried, because a count nobody can reproduce is not evidence.
        //
        // What this stops is the next one arriving quietly and reporting where the original stays silent.
        //
        // `hasVariableType()->no()` is exempt below, because that one is not a collapse: it maps onto a helper
        // that answers the same question directly rather than onto the negation of another.
        //
        // **That exemption is the general shape, and the refusal used to deny it existed.** This said "the
        // port has one boolean to answer with", which reads as a property of the target and is not one. What
        // cannot be represented is `Maybe` as a value, and neither direction needs it. A reader sizing
        // `AssertSameWithCountRule` off the old wording would have costed a three-valued type lattice; what
        // that rule wants is one `no`-direction helper for `isArray()`.
        //
        // **The helper is per query, not one flipped quantifier reused.** A union reduces through
        // `notBenevolentUnionResults()`, which is agreement-or-`Maybe` -- so there `yes` is every atomic
        // qualifying and `no` is none of them, and the shape helpers in `Runtime\Types` are written that way.
        // An intersection reduces through `intersectResults()`, which is *any* constituent qualifying, and
        // that is how an accessory refines its base: `non-empty-array` is `ArrayType & NonEmptyArrayType`,
        // where the base answers `Maybe` to `isIterableAtLeastOnce()` and the accessory answers `Yes`. Every
        // atomic qualifying downgrades that to `Maybe` and silently weakens `non-empty-string`,
        // `non-empty-array` and `literal-string` alike. `intersectResults()` also takes a per-predicate
        // filter and answers `No` for an empty filtered set, which no single helper carries either.
        //
        // So the refusal names the missing helper rather than the target's limits, and names it for the one
        // query. It is still a refusal, and deliberately: writing `! ->yes()` here is the collapse the
        // paragraph above measures.
        // `->maybe()` reaches this method only because `hasVariableType` needs it, and every arm below was
        // written for a two-valued tail: they end in `negateUnless($tail === 'yes', ..)`, which renders a
        // `maybe` as the negation of `yes` — that is `no`-or-`maybe`, the exact collapse the refusal below
        // exists to stop. No rule in the corpus asks a `maybe` of anything else today, so the emit diff
        // cannot catch this one; it is refused rather than left for the next rule to trip over.
        if ($tail === 'maybe' && $name !== 'hasVariableType') {
            throw new Refusal(
                "->{$name}()->maybe(), which no helper answers: the arms here render a tail as `yes` or its "
                . 'negation, and `maybe` is neither. A helper for this one query would carry it, the way '
                . '`hasVariableType()` does with a third state of its own',
                $line,
            );
        }

        if ($tail === 'no' && $name !== 'hasVariableType') {
            throw new Refusal(
                "->{$name}()->no(), for which no `no`-direction helper exists: it is not `! ->yes()`, because "
                . 'PHPStan answers Maybe for a type that is partly this and partly not. A helper for this one '
                . 'query would carry it, the way `hasVariableType()` already does — reducing a union and an '
                . 'intersection the way PHPStan does, which are not the same quantifier',
                $line,
            );
        }

        if ($name === 'hasMethod' && count($args) === 1) {
            // The name may be a literal or a value the rule computed — the second array element of
            // `[$this, 'handle']`, read as a constant string — so it arrives as a descriptor either way.
            return $this->negateUnless(
                $tail === 'yes',
                $this->typeQuery($inner, 'type_has_method', $this->methodNameArgument($args, $name, $line), $line),
            );
        }

        // `(new ObjectType(A))->isSuperTypeOf(new ObjectType($b))->yes()` — "is `$b` an A", asked between two
        // types the rule constructed rather than inferred. Mago answers it from the codebase's ancestry, which
        // is the same question without the intermediate objects.
        if ($name === 'isSuperTypeOf' && count($args) === 1) {
            $parent = $this->objectTypeName($inner->var, $line);
            $child = $this->objectTypeName($args[0]->value, $line);
            if ($parent !== null && $child !== null) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a class-ancestry test between constructed types, which only the PHP target carries', $line);
                }

                return $this->negateUnless(
                    $tail === 'yes',
                    $this->context->backend->call('class_descends_from', ['$context', $child, $parent]),
                );
            }
        }

        // `(new ConstantBooleanType(true))->isSuperTypeOf($argType)->yes()` — "is this argument's type
        // exactly `true`". The rule constructs the container to ask a question about the *input*, so the
        // constructed side folds away and what is left is a predicate on the inferred type.
        // {@see Runtime\Types::typeIsLiteralTrue()} carries why the refinement is read and not only the kind.
        if ($name === 'isSuperTypeOf' && count($args) === 1 && $this->isConstantTrueType($inner->var)) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a literal-true type test, which only the PHP target carries', $line);
            }

            return $this->negateUnless(
                $tail === 'yes',
                $this->context->backend->call('type_is_literal_true', [$this->operand($this->resolve($args[0]->value, $line))]),
            );
        }

        // `$type->isCallable()->yes()` — whether the type can be called. Mago carries a callable as one of a
        // type's atomic parts, and a closure as a named object, which is what the helper reads.
        if ($name === 'isCallable' && $args === []) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a callable-type test, which only the PHP target carries', $line);
            }

            return $this->negateUnless(
                $tail === 'yes',
                $this->context->backend->call('type_is_callable', ['$context', $this->operand($this->resolve($inner->var, $line))]),
            );
        }

        // `$constantReflection->isDeprecated()->yes()`. PHPStan answers a trinary because a reflection can be
        // unsure; mago answers a flag bit, so this is a definite yes or no and the `maybe` the trinary exists
        // for does not arise. Gated on the subject being a constant read, so no other `isDeprecated()` is
        // silently caught by it.
        if ($name === 'isDeprecated' && $args === []
            && $this->resolve($inner->var, $line)['kind'] === 'constant-read'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a constant-deprecation test, which only the PHP target carries', $line);
            }

            return $this->negateUnless(
                $tail === 'yes',
                $this->context->backend->call('constant_is_deprecated', [
                    '$context',
                    $this->operand($this->resolve($inner->var, $line)),
                ]),
            );
        }

        $truthiness = self::TRUTHINESS_TAILS[$name] ?? null;
        if ($truthiness !== null && $args === []) {
            return $this->negateUnless(
                $tail === 'yes',
                $this->definiteTruthinessTest($inner->var, $truthiness, $name, $line),
            );
        }

        // The whole-type shape tests, which share one form: every atomic has to qualify, which is what
        // PHPStan's `yes` means, and the runtime helper is the only thing that differs between them.
        $shape = self::TYPE_SHAPE_QUERIES[$name] ?? null;
        if ($shape !== null && $args === []) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("a {$shape[1]} test, which only the PHP target carries", $line);
            }

            return $this->negateUnless(
                $tail === 'yes',
                $this->context->backend->call($shape[0], [$this->operand($this->resolve($inner->var, $line))]),
            );
        }

        if ($name === 'isSuperTypeOf' && count($args) === 1) {
            return $this->superTypeQuery($inner, $args[0]->value, $tail, $line);
        }

        if ($name === 'isInstanceOf' && count($args) === 1) {
            $literal = $this->classLiteral($args[0]->value, $line);

            return $this->negateUnless(
                $tail === 'yes',
                $this->typeQuery($inner, 'type_is_instance_of', ['rust' => $literal, 'kind' => 'bytes', 'php' => $this->context->backend->bytes($literal)], $line),
            );
        }

        if (
            $name === 'hasVariableType' && count($args) === 1
            && $inner->var instanceof Variable && $inner->var->name === 'scope'
        ) {
            return $this->definednessTest($args[0]->value, $tail, $line);
        }

        throw new Refusal("trinary tail on an unsupported query ->{$name}()", $line);
    }

    /**
     * A question asked of an inferred type, with the thing asked about as a descriptor.
     *
     * @param Descriptor $about the name the question names
     */
    /**
     * `$container->isSuperTypeOf($input)->yes()`, between two types the rule did not construct.
     *
     * The SDK spells it `TypeComparator::isContainedBy($input, $container)` — the same question with the
     * arguments the other way round — reachable as `$context->types` because `NodeAnalysisContext extends
     * LifecycleContext`. The constructed-`ObjectType` spelling is handled above and falls through to here
     * when either side is an inferred type instead.
     *
     * `yes` only. The SDK answers a bool where PHPStan answers a trinary, so `! isContainedBy()` is *maybe or
     * no*, and reading it as `no` would claim a proof the comparator never gave.
     */
    /**
     * `$scope->hasVariableType($name)->yes()`, which only the analyzer target can answer.
     *
     * The rule asks about the scope *before* this node, which only the pre hook reaches.
     *
     * **The PHP target refuses here rather than downstream.** `support::variable_is_undefined` is an
     * analyzer-side helper with no PHP counterpart, so an extension-host plugin cannot ask the question the
     * way the analyzer does — which is what `carthage-software/mago#2334` asks for.
     *
     * **The reason is narrower than "no definedness", and that sentence stood here until it was probed.**
     * `TypeFlags::$possiblyUndefined` exists in the installed SDK and `Type::$flags` is a public readonly
     * property, so the signal is reachable from any type a plugin holds. What is missing is a *type at the
     * position the rule asks about*: probed on mago 1.47.6, a `Foreach` node hook requesting
     * `ExpressionTypes`, `TargetExpressionTypes`, `ArgumentTypes` and `ReceiverType` together gets a type for
     * the iterated expression and **no type at all** for the key or value variable — `$rows` answers `array`
     * while `$k`, `$v`, `$j` and `$w` answer nothing. So the flag has nothing to attach to.
     *
     * **That reading was wrong too, and the correction is the operative fact: the capability is implemented
     * and unreleased.** `#2334` closed as completed on 2026-09-07 by `90d64baf9`, "feat(extension): expose
     * variable definedness to analyzer hooks", adding `FileAnalysisRequirement::VariableDefinedness`,
     * `NodeAnalysisContext::getVariableDefinedness(string)` and a `Undefined | PossiblyDefined | Defined`
     * enum. It is keyed by **variable name**, not by span -- which is why the probe above could not see it
     * and why "a span-keyed type at the loop variable" was the wrong thing to ask for. The probe requested
     * four requirements and `VariableDefinedness` was not among them, correctly: it does not exist in the
     * installed SDK.
     *
     * So this is a version boundary and not a ceiling. 1.47.6 of 2026-09-04 is still the newest release as
     * of 2026-09-10 -- checked, not assumed -- so nothing a consumer can install carries it. Reaching it
     * means pinning a dev ref, which changes a constraint every downstream consumer inherits and is not a
     * decision this file gets to make.
     *
     * **The map, run rather than read.** The composer package fetches a released binary by tag and a dev ref
     * has no release artefact, so the SDK installs from `dev-main` and the analyzer does not. Building it --
     * a shallow clone and `cargo build --release --bin mago` -- gets a runnable one at HEAD without changing
     * anything this package requires. Note the built binary still reports `1.47.6`: the version string is
     * unbumped, so it names the last release rather than the tree it was built from.
     *
     * Probed on that binary, two `foreach` nodes, one variable name carrying the control:
     *
     *     in definedBefore(), where `$k = 'outer';` precedes the loop
     *       $k Defined      $v Undefined     $rows Defined     $nonesuch Undefined
     *     in notDefinedBefore(), where nothing precedes it
     *       $k Undefined    $w Undefined     $rows Defined     $nonesuch Undefined
     *
     * `$k` answers `Defined` in the first and `Undefined` in the second, differing only in whether it was
     * assigned before the loop -- which is exactly what `hasVariableType($name)->yes()` asks. A name the
     * function never mentions answers `Undefined` rather than null, confirming the source read below, and no
     * null appears anywhere because the requirement was declared.
     *
     * `hasVariableType($name)->yes()` is `getVariableDefinedness($name) === VariableDefinedness::Defined`,
     * one to one. The method's own docblock says it answers whether a local variable exists *immediately
     * before the target node executes*, which is the pre-scope question the rule asks and the reason the
     * analyzer target needs the pre hook.
     *
     * **`null` cannot occur in a generated plugin, which is narrower than "null means unavailable".** The
     * body is `if ($this->variableDefinedness === null) return null;` and then
     * `$definedness[$variable] ?? VariableDefinedness::Undefined`. So a *missing name* answers `Undefined`,
     * and `null` answers only that the plugin did not declare `FileAnalysisRequirement::VariableDefinedness`.
     * A plugin that declares it never sees null, so the hazard is closed by construction rather than by a
     * guard -- and the guard would have been the wrong shape anyway: reading null as undefined inverts
     * `OverwriteVariablesWithForeachRule`, which reports when the variable *is* already defined, so it would
     * report on every fresh loop variable.
     *
     * `TypeFlags::$possiblyUndefined` is a different mechanism and unblocks none of these three.
     *
     * **The analyzer target is not a way round this, though it looks like one.** It carries
     * `variable_is_undefined` where the PHP target refuses, so the obvious next thought is that these rules
     * already emit there. They do not: `Foreach_` and `For_` are `phpOnly` hooks, so the analyzer refuses for
     * the opposite reason -- it has the answer and no hook where the PHP target has the hook and no answer,
     * and `DisallowedImplicitArrayCreationRule` refuses on `Stmt_While` before reaching either. Adding the
     * hooks would emit Rust nothing here can run: `variable_is_undefined` is not in mago's own source, this
     * package ships no `.rs` beyond expected-output fixtures, and the fires gate covers the PHP target only.
     * Two targets each holding exactly the half the other lacks reads as an opportunity until both halves
     * are checked.
     *
     * **Two other routes to the same outcome were checked before calling it absent**, because an absence
     * claim resting on one measurement is a fact about where the measurement was taken. There is no scope or
     * variable-by-name API to fall back on: a plugin's surface is `FileAnalysis::getExpressionType(Node|Span)`
     * and `getMultipleExpressionTypes()`, both span-keyed, with `ReferenceRegistry` a write path rather than
     * a query. And the *absence* of a type is not itself the signal -- the probe fixture defines `$k` before
     * its loop and leaves `$j` undefined before its own, and both answer "no type", so nothing distinguishes
     * them. That pair is the control: had absence tracked definedness, reading it would have been the route
     * and no upstream change would be needed. Without this the php target built the Rust call
     * anyway and refused two layers later naming a leaked Rust operand, so the census recorded a downstream
     * shape as the obstacle for a rule whose real blocker is its first guard.
     *
     * **The boundary was crossed at mago 1.48.1, and everything above is kept as the probe record rather
     * than as a live refusal.** The issue closed 2026-09-07 and the capability shipped in the release of
     * 2026-09-12; the map above -- run on a `cargo`-built dev binary before any release carried it -- is now
     * what licenses the implementation rather than what documented its absence. It is kept in full because it
     * is the only measurement of what `getVariableDefinedness()` answers at a `foreach`, and because the
     * control it names (absence of a type not tracking definedness) is why no cheaper route was taken.
     *
     * Nothing here noticed the crossing. The emit diff saw no change, the census recorded the refusal as
     * settled, and the suite was green; a claim of absence suppresses the work that would falsify it.
     * `RecheckesAnUpstreamBlockWhenMagoMovesTest` is what fired, by pinning the version the claim was
     * measured against.
     *
     * **The PHP target now answers all three tails and the analyzer target still answers two.** That
     * asymmetry is deliberate: the analyzer branch is left byte-for-byte as it was, because
     * `variable_is_undefined` is not in mago's own source, this package ships no `.rs` beyond fixtures, and
     * the fires gate covers the PHP target only -- so widening it would emit Rust nothing here can run.
     *
     * Three rules turn on this, and **lifting it made none of them emit**, which the paragraphs above
     * predicted. Each carries a further, unrelated obstacle and each recorded needs list was a *floor*:
     * `OverwriteVariablesWithForeachRule` now stops at a `Stmt_Foreach` guard body,
     * `DisallowedImplicitArrayCreationRule` at `Stmt_While`, and `OverwriteVariablesWithForLoopInitRule` at
     * the `->init` iteration that always hid its definedness guard. The 147 findings they are worth is what
     * they pay when they port, not what this lifted.
     */
    /**
     * The three `hasVariableType()` tails, by the runtime helper each one is.
     *
     * Three entries rather than one negated, because the tails are not negations of each other: a variable
     * defined on one branch and not another answers `Maybe` to all of `yes`, `no` and `maybe` being false for
     * the other two. `DisallowedImplicitArrayCreationRule` is the rule that needs the distinction kept --
     * it reports "does not exist" for `no` and "might not exist" for `maybe`, so a collapse mislabels rather
     * than merely widens.
     */
    private const array DEFINEDNESS_TAILS = [
        'yes' => 'variable_is_defined',
        'no' => 'variable_is_undefined',
        'maybe' => 'variable_is_possibly_defined',
    ];

    /** @param 'maybe'|'no'|'yes' $tail */
    private function definednessTest(Expr $argument, string $tail, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            // The analyzer target has carried this since before the PHP one could, through a helper that
            // answers the `no` direction and a negation for `yes`. Left exactly as it was: `maybe` was never
            // reachable there, and widening it would move emitted Rust this repository cannot run.
            if ($tail === 'maybe') {
                throw new Refusal('a `maybe` definedness tail, which only the PHP target carries', $line);
            }

            $this->context->readsPriorScope = true;

            return $this->negateUnless($tail === 'no', 'support::variable_is_undefined(context, '
                . $this->variableNameExpression($argument, $line) . ')');
        }

        return $this->definednessOfName($this->phpVariableName($argument, $line), $tail);
    }

    /**
     * The same test with the name already rendered, for a trinary the rule bound to a local first.
     *
     * Setting the requirement flag here rather than at each call site is what keeps the two in step: a
     * plugin that asks the question without declaring `VariableDefinedness` reads `null` for every name and
     * goes silent, which is a failure no test would show as anything but a missing finding.
     *
     * @param string             $name a PHP expression producing the variable's name; it may *evaluate* to
     *                                 null, which the helpers answer false for rather than coercing to `''`
     * @param 'maybe'|'no'|'yes' $tail
     */
    private function definednessOfName(string $name, string $tail): string
    {
        $this->context->usesVariableDefinedness = true;

        return $this->context->backend->call(self::DEFINEDNESS_TAILS[$tail], ['$context', $name]);
    }

    /**
     * The name of the variable a definedness test asks about, as a PHP expression.
     *
     * The Rust twin is {@see variableNameExpression()}. Separate rather than target-branched inside it,
     * because the PHP side reaches a different helper and may answer null, which the Rust side cannot.
     *
     * It carries only the `<node>->name` shape. The twin also has a branch for a local of kind
     * `variable-name`, which was copied here and then removed: nothing in `src/` ever *writes* that kind, so
     * both branches are unreachable. The twin's is left alone as pre-existing rather than widened into.
     */
    private function phpVariableName(Expr $expr, int $line): string
    {
        if ($expr instanceof PropertyFetch && $this->memberName($expr->name, $expr->getStartLine()) === 'name') {
            return $this->context->backend->call('direct_variable_name', [
                '$context',
                $this->operand($this->resolve($expr->var, $line)),
            ]);
        }

        throw new Refusal('variable name outside the vocabulary', $line);
    }

    private function superTypeQuery(MethodCall $inner, Expr $argument, string $tail, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a supertype test, which only the PHP target carries', $line);
        }

        if ($tail !== 'yes') {
            throw new Refusal("->isSuperTypeOf()->{$tail}(), which the SDK's boolean answer cannot prove", $line);
        }

        $container = $this->resolve($inner->var, $line);
        $this->requireType($container, $line);
        $input = $this->resolve($argument, $line);
        $this->requireType($input, $line);

        return $this->context->backend->call('type_is_super_type_of', [
            '$context',
            $this->operand($container),
            $this->operand($input),
        ]);
    }

    /**
     * A question asked of an inferred type, with the thing asked about as a descriptor.
     *
     * @param Descriptor $about the name the question names
     */
    private function typeQuery(MethodCall $inner, string $helper, array $about, int $line): string
    {
        $subject = $this->resolve($inner->var, $line);
        $this->requireType($subject, $line);

        if (Transpiler::$target !== 'php') {
            return "support::{$helper}(context, {$subject['rust']}, b\"{$about['rust']}\")";
        }

        // Every type descriptor already carries how it is reached — `$context->receiverType` where the SDK
        // hands it over ready-made, `Support::expressionType()` where the rule asks by node. The old form of
        // this check refused anything but the receiver, on the belief that nothing else was exposed; a probe
        // says otherwise, and the requirement each one needs is recorded where the descriptor is built.
        return $this->context->backend->call($helper, ['$context', $this->operand($subject), $this->operand($about)]);
    }

    /**
     * The class `new ObjectType(<name>)` names, as a PHP expression, or null when the expression is not one.
     *
     * A rule building a type to compare against writes `new ObjectType(Request::class)`; the name is all that
     * survives the translation, because the comparison becomes an ancestry question on the codebase.
     */
    private function objectTypeName(Expr $expr, int $line): ?string
    {
        // A name bound to one earlier. `FormTypeClassNameRule` writes both sides of its comparison to locals
        // first, so without this the constructed-type reading never sees a `New_` and the rule refuses on the
        // assignment rather than on anything it asks.
        if ($expr instanceof Variable && is_string($expr->name)) {
            $local = $this->context->locals[$expr->name] ?? null;
            $carried = ($local['kind'] ?? null) === 'object-type' ? ($local['php'] ?? null) : null;

            return is_string($carried) ? $carried : null;
        }

        if (! $expr instanceof New_
            || ! $expr->class instanceof Name
            || $expr->class->getLast() !== 'ObjectType'
            || count($expr->getArgs()) !== 1
        ) {
            return null;
        }

        $argument = $expr->getArgs()[0]->value;

        try {
            return $this->context->backend->bytes($this->classLiteral($argument, $line));
        } catch (Refusal) {
            $resolved = $this->resolve($argument, $line);

            return in_array($resolved['kind'], ['class-name', 'bytes', 'resolved-name'], true)
                ? $this->operand($resolved)
                : null;
        }
    }

    /** Keeps a predicate as it is, or negates it, without the caller repeating the ternary. */
    private function negateUnless(bool $asIs, string $predicate): string
    {
        if ($asIs) {
            return $predicate;
        }

        // Folded rather than wrapped. A predicate settled by construction — "this hook only fires for a named
        // class" — is `true`, and the guard around it is `! true`. Left unfolded that emitted `if (!(true))`, dead
        // code carrying whatever comment happened to precede it; folded, {@see translateGuard()} drops the guard
        // and states the reason.
        return match ($predicate) {
            'true' => 'false',
            'false' => 'true',
            default => "!({$predicate})",
        };
    }

    /**
     * `$classReflection->isSubclassOfClass($otherReflection)` — the same question `isSubclassOf()` asks, with
     * a reflection *handle* on both sides instead of a name on the right.
     *
     * `CombinedStaticCallRule` asks it of the class a static call names, against the `Facade` handle its
     * constructor took, which is why the receiver is a named class rather than the scope's own reflection.
     *
     * Its own method so {@see methodPredicate()} keeps the complexity it had: that method is already
     * baselined and adding a branch to it grows a figure the baseline pins.
     */
    private function namedClassSubclassTest(MethodCall $expr, Expr $argument): string
    {
        // `$classReflection->isSubclassOfClass($otherReflection)` — the same question `isSubclassOf()` asks,
        // with a reflection *handle* on both sides instead of a name on the right. `CombinedStaticCallRule`
        // asks it of the class a static call names against the `Facade` handle its constructor took, which
        // is why the receiver here is a named class rather than the scope's own reflection.
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a named-class subclass test, which only the PHP target carries', $expr->getStartLine());
        }

        $subject = $this->resolve($expr->var, $expr->getStartLine());
        if (! in_array($subject['kind'], ['named-class', 'class-name'], true)) {
            throw new Refusal(
                'isSubclassOfClass() on a ' . $subject['kind'] . ' rather than a class handle',
                $expr->getStartLine(),
            );
        }

        $ancestor = $this->resolve($argument, $expr->getStartLine());
        if (! in_array($ancestor['kind'], ['named-class', 'class-name'], true)) {
            throw new Refusal(
                'isSubclassOfClass() against a ' . $ancestor['kind'] . ' rather than a class handle',
                $expr->getStartLine(),
            );
        }

        return $this->context->backend->call('named_class_is_subclass_of', [
            '$context',
            $this->operand($subject),
            $this->operand($ancestor),
        ]);
    }

    /**
     * Whether every node kind this plugin registers sits inside a class-like.
     *
     * `$this->context->nodeKind` alone is not the question. A rule declaring `FunctionLike` gets `Method` as its primary
     * kind — which is always in a class — while the plugin registers `Function`, `Closure` and `ArrowFunction`
     * as well, and a plain function is not. Asking the primary kind would fold `isInClass()` and
     * `getClassReflection() === null` to constants for exactly the rules where the answer varies at runtime.
     *
     * `$this->context->hookKinds` holds the set only when there is more than one, so a single-kind hook falls back to
     * the kind itself.
     */
    private function everyHookKindIsInAClass(): bool
    {
        $kinds = $this->context->hookKinds === [] ? [$this->context->nodeKind] : $this->context->hookKinds;

        foreach ($kinds as $kind) {
            if (! in_array($kind, self::HOOK_KINDS_ALWAYS_IN_A_CLASS, true)) {
                return false;
            }
        }

        return true;
    }

    private function alwaysHolds(string $reason): string
    {
        $this->context->unreachableGuard = $reason;

        return 'true';
    }

    private function methodPredicate(MethodCall $expr): string
    {
        $method = $this->memberName($expr->name, $expr->getStartLine());
        $args = $expr->getArgs();

        if (in_array($method, ['yes', 'no', 'maybe'], true) && $expr->var instanceof MethodCall) {
            return $this->trinaryTailPredicate($expr->var, $method, $expr->getStartLine());
        }

        // A trinary the rule bound to a local first. `DisallowedImplicitArrayCreationRule` writes
        // `$certainty = $scope->hasVariableType($node->name);` and asks two questions of it in separate
        // statements, so a chain-shaped match sees `->no()` on a variable and refuses. Narrowed to a local
        // already carrying a definedness descriptor, so no other receiver changes shape.
        if (in_array($method, ['yes', 'no', 'maybe'], true) && $expr->var instanceof Variable
            && is_string($expr->var->name)
        ) {
            $local = $this->context->locals[$expr->var->name] ?? null;
            if (($local['kind'] ?? null) === 'definedness' && isset($local['php'])) {
                return $this->definednessOfName($local['php'], $method);
            }
        }

        if ($method === 'isInClass' && $expr->var instanceof Variable && $expr->var->name === 'scope') {
            // Folded only where every kind the plugin registers is inside a class-like, and the fold *says
            // so*: it used to return a bare `true`, which left `$unreachableGuard` unset and refused the rule
            // its own fold had just made trivially true. Three rules were refused that way.
            return $this->everyHookKindIsInAClass()
                ? $this->alwaysHolds('this hook fires only on a class-like or one of its members, so the scope it carries is always in a class')
                : $this->context->backend->call('is_in_class', Transpiler::$target === 'php' ? ['$context', '$node'] : ['context']);
        }

        // `$scope->isInTrait()`, which a rule asks so it can skip a body PHPStan analyses once per using
        // class. No fold beside the one above: a trait is a class-like, so every hook that always fires
        // inside one can still be inside a trait, and answering `false` by construction would be wrong for
        // exactly the bodies the guard exists for.
        if ($method === 'isInTrait' && $args === [] && $expr->var instanceof Variable && $expr->var->name === 'scope') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a trait-scope test, which only the PHP target carries', $expr->getStartLine());
            }

            return 'Support::isInTrait($context, $node)';
        }

        // `$classReflection->isAttributeClass()` — whether the class-like carries PHP's own `#[Attribute]`.
        // That is what the reflection answers, and the attribute is on the declaration, so the question is the
        // one {@see Vocabulary::COLLABORATOR_CALLS} already answers for `AttributeFinder::hasAttribute()`:
        // resolved names, compared exactly, which is how `#[\Attribute]` and an imported `#[Attribute]` both
        // come back as `Attribute`.
        if ($method === 'isAttributeClass' && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if ($subject['kind'] === 'class-reflection' || $subject['kind'] === 'hook-node') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('an attribute-class test, which only the PHP target carries', $expr->getStartLine());
                }

                return 'Support::hasAttributeNamed($context, $node, ' . $this->context->backend->bytes('Attribute') . ')';
            }
        }

        // $classReflection->is($type) — the enclosing class, against a literal or a loop variable
        if ($method === 'is' && count($args) === 1) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());

            // The same question asked of a class the rule *named* rather than of the scope's. A reflection
            // handle taken from `getClass($name)` inside a loop is just the name here, and descent is what
            // `is()` means either way — `VariablePropertyFetchRule` asks it of each class its receiver type
            // names, to let a universal object crate through.
            if (in_array($subject['kind'], ['named-class', 'class-name'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('is() on a named class, which only the PHP target carries', $expr->getStartLine());
                }

                return 'Support::classDescendsFrom($context, ' . $this->operand($subject) . ', '
                    . $this->bytesValue($args[0]->value, $expr->getStartLine()) . ')';
            }

            if ($subject['kind'] !== 'class-reflection') {
                throw new Refusal('is() on something other than the scope class', $expr->getStartLine());
            }

            return $this->enclosingClassIs($this->bytesValue($args[0]->value, $expr->getStartLine()));
        }

        // `isAbstract()` on the class-like *declaration* the hook fired for, which is a modifier on it rather
        // than a metadata flag.
        if ($method === 'isAbstract' && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if ($subject['kind'] === 'hook-node') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('isAbstract() on a declaration, which only the PHP target carries', $expr->getStartLine());
                }

                return 'Support::declarationIsAbstract($context, ' . $this->operand($subject) . ')';
            }
        }

        // The same two predicates asked of a class the rule *named* rather than of the declaration a hook
        // fired for. `$reflectionProvider->getClass($someName)->isAbstract()` is a question about a class the
        // plugin only knows while it runs, so it goes to the codebase instead of to the hook's own node. Kept
        // ahead of the declaration arm and matched on the subject's kind, so that arm's folds — which are
        // about *which hook fired* — cannot be widened onto a subject they do not describe.
        if (in_array($method, ['isAbstract', 'isInterface', 'isBuiltin'], true) && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if ($subject['kind'] === 'named-class') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal("{$method}() of a named class, which only the PHP target carries", $expr->getStartLine());
                }

                $helper = [
                    'isAbstract' => 'named_class_is_abstract',
                    'isInterface' => 'named_class_is_interface',
                    'isBuiltin' => 'named_class_is_builtin',
                ][$method];

                return $this->context->backend->call($helper, ['$context', $this->operand($subject)]);
            }
        }

        // Reflection predicates. Inside a declaration hook these come from the class metadata, and
        // two of them are settled by which hook it is: the class hook fires only for classes, and
        // never for anonymous ones, which are a separate node in Mago.
        if (in_array($method, ['isClass', 'isAnonymous', 'isAbstract', 'isInterface', 'isTrait', 'isEnum'], true) && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());

            // Either spelling of the same subject. A rule may ask `$scope->getClassReflection()->isAnonymous()`
            // or `$node->isAnonymous()` straight off the declaration the hook fired for, and every answer below
            // is about *which hook fired* rather than about how the rule reached it — so gating on the
            // reflection spelling refused `NoConstructorAndRequiredTogetherRule` for writing the shorter one.
            $onTheDeclaration = $subject['kind'] === 'hook-node'
                && in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true);

            if ($subject['kind'] !== 'class-reflection' && ! $onTheDeclaration) {
                throw new Refusal(
                    sprintf(
                        '%s() on a %s, which is neither a class reflection nor the class-like declaration a hook fired for',
                        $method,
                        $subject['kind'],
                    ),
                    $expr->getStartLine(),
                );
            }

            // `isAbstract()` asked of the *enclosing* class from a hook that fired on something inside it —
            // `PreferDirectIsNameRule` registers `MethodCall` and asks whether the Rector rule around the call
            // is the abstract base. There is no `abstract` token near that node, so the answer comes from the
            // enclosing class-like's metadata flag rather than from a modifier. Only `isAbstract`: the other
            // five below are about *which hook fired*, and asking them of an enclosing class means something
            // else.
            if ($method === 'isAbstract' && $this->context->classFrom !== 'metadata') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal("an enclosing class's abstractness, which only the PHP target carries", $expr->getStartLine());
                }

                return 'Support::enclosingClassIsAbstract($context, $node)';
            }

            if ($this->context->classFrom !== 'metadata') {
                throw new Refusal("{$method}() outside a declaration hook", $expr->getStartLine());
            }

            // The same five, asked of the *enclosing* class from a hook that fired on something inside it.
            // `classFrom: 'metadata'` is true of every member hook as well as of the declaration hooks, so
            // without this the answers below compared the *member's* kind against `Class` — false for every
            // method ever written, which is a guard that never passes rather than a wrong finding. That is
            // the shape this repository has already shipped once: `NativeReflectionHopRule`'s plugin asks
            // `isInterface()` from a `Method` hook and has been silent since it was first emitted.
            //
            // `isAbstract` keeps its own branch above because it reads a metadata flag rather than a kind.
            if (! in_array($this->context->nodeKind, self::CLASS_LIKE_HOOK_KINDS, true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal("an enclosing class's kind, which only the PHP target carries", $expr->getStartLine());
                }

                $this->context->usesMetadata = true;
                $asked = $method === 'isAnonymous' ? 'AnonymousClass' : substr($method, 2);

                return 'Support::enclosingClassKindIs($context, $node, ' . $this->context->backend->bytes($asked) . ')';
            }

            $this->context->usesMetadata = true;

            return match ($method) {
                'isClass' => $this->classHookIsClass(),
                // Once the class hook registers `AnonymousClass` this is a real question, and the node's own
                // kind answers it. It was folded to unreachable while the hook could not fire for one.
                'isAnonymous' => $this->declarationKindIs('AnonymousClass', 'an anonymous class'),
                // A trait is never a target: PHPStan's `InClassNode` does not fire for one either, so the
                // question is settled whichever breadth the rule got.
                'isTrait' => $this->unreachable('no declaration hook fires for a trait, which InClassNode does not visit either'),
                // These two are only settled where the rule narrowed to classes itself. Where it did not, the
                // plugin targets enums and interfaces as well and the question is a real one — folding it there
                // would report on precisely what the rule excludes.
                'isInterface' => $this->declarationKindIs('Interface', 'an interface'),
                'isEnum' => $this->declarationKindIs('Enum', 'an enum'),
                // The class metadata carries this on the Rust side; on the PHP side the hook's own node *is* the
                // declaration, so the modifier is right there. Without a rendering here the PHP target emitted
                // Rust and refused on it one step later, which named the operand instead of the question.
                default => Transpiler::$target === 'php'
                    ? 'Support::declarationIsAbstract($context, $node)'
                    : 'support::metadata_is_abstract(metadata)',
            };
        }

        // `$classReflection->hasMethod($name)` on the declaration the hook fired for: whether anything in its
        // hierarchy declares that method. Only that shape — a class the rule *named* has a more direct
        // translation further down, and answering here would replace it with a lookup saying the same thing
        // less plainly. Answered through the declaring-class lookup, which is what keeps this consistent with
        // the declaring-class read that usually follows it: a name it can attribute is a name that exists.
        if ($method === 'hasMethod'
            && count($args) === 1
            && $this->resolve($expr->var, $expr->getStartLine())['kind'] === 'class-reflection'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a declared-method test, which only the PHP target carries', $expr->getStartLine());
            }

            // Through the name-argument path, which takes a written literal without resolving it: a
            // `Scalar_String` is not an access path, and `hasMethod('rules')` is the commonest spelling there is.
            return $this->context->backend->call('class_has_method', [
                '$context',
                '$node',
                $this->operand($this->methodNameArgument($args, $method, $expr->getStartLine())),
            ]);
        }

        // `$parentClass->hasNativeMethod($name)` on a class this port already reduced to a name. Native, so
        // it is not {@see Support::classHasMethod()}\'s question: that one goes through the mixin-aware
        // lookup and answers yes for a method an `@mixin` supplies, and a rule asking the native form goes on
        // to read the declaration "" which a magic method does not have. {@see Runtime\Reflect::nativeMethodExists()}
        // states the split.
        if ($method === 'hasNativeMethod' && count($args) === 1) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if (! in_array($subject['kind'], ['named-class', 'class-name'], true)) {
                throw new Refusal(
                    "hasNativeMethod() on a {$subject['kind']} rather than on a class this port has a name for",
                    $expr->getStartLine(),
                );
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('a native-method test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->context->backend->call('native_method_exists', [
                '$context',
                $this->operand($subject),
                $this->operand($this->methodNameArgument($args, $method, $expr->getStartLine())),
            ]);
        }

        // `$classReflection->implementsInterface($name)` — asked of the declaration the hook fired for.
        if ($method === 'implementsInterface' && count($args) === 1) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if ($subject['kind'] !== 'class-reflection') {
                throw new Refusal('implementsInterface() on something other than a class reflection', $expr->getStartLine());
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('an implemented-interface test, which only the PHP target carries', $expr->getStartLine());
            }

            return $this->context->backend->call('class_implements', [
                '$context',
                '$node',
                $this->interfaceNameArgument($args[0]->value, $expr->getStartLine()),
            ]);
        }

        if ($method === 'getName' && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());

            if ($subject['kind'] !== 'class-reflection') {
                throw new Refusal('getName() on something other than a class reflection', $expr->getStartLine());
            }

            $this->context->usesMetadata = true;

            throw new Refusal('getName() used as a predicate', $expr->getStartLine());
        }

        if ($method === 'isSubclassOfClass' && count($args) === 1) {
            return $this->namedClassSubclassTest($expr, $args[0]->value);
        }

        if ($method === 'isSubclassOf' && count($args) === 1) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if ($subject['kind'] !== 'class-reflection') {
                throw new Refusal('isSubclassOf() on something other than the scope class', $expr->getStartLine());
            }

            $literal = $this->classLiteral($args[0]->value, $expr->getStartLine());

            // PHPStan's isSubclassOf() excludes the class itself; Mago's is_instance_of() includes
            // it. For the interface/abstract parents this vocabulary sees, the two coincide.
            return $this->enclosingClassIs($this->context->backend->bytes($literal));
        }

        // `hasConstructor()` and `hasMethod($name)` on a class handle. Mago answers both the same way, through
        // the declaring-method lookup, which is what PHPStan's question means: an inherited method counts.
        if (in_array($method, ['hasConstructor', 'hasMethod'], true) && count($args) <= 1) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());

            // A class name a loop bound — one of the classes a type names — answers the same question a
            // reflection handle does: both are just the name.
            if ($subject['kind'] === 'class-name') {
                $subject['kind'] = 'named-class';
            }

            // Asked of a *type* rather than of a named class: the class is whichever one the type names, which
            // is the same reduction `instanceof TypeWithClassName` makes above.
            if ($subject['kind'] === 'type' && Transpiler::$target === 'php') {
                $subject = [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'named-class',
                    'php' => 'Support::soleObjectClass(' . $this->operand($subject) . ')',
                ];
            }

            if ($subject['kind'] === 'named-class') {
                $name = $method === 'hasConstructor'
                    ? $this->context->backend->bytes('__construct')
                    : $this->operand($this->methodNameArgument($args, $method, $expr->getStartLine()));

                return $this->context->backend->call('method_exists', ['$context', $this->operand($subject), $name]);
            }
        }

        // `isVariadic()` on a parameter. A variadic parameter has no single argument position, so every rule
        // that names the parameter an argument lands in skips one.
        if ($method === 'isVariadic' && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            if ($subject['kind'] === 'parameter') {
                return $this->parameterQuestion('parameter_is_variadic', $subject, $expr->getStartLine());
            }
        }

        if (in_array($method, ['isPublic', 'isPrivate', 'isProtected', 'isStatic', 'isMagic'], true) && $args === []) {
            $visibility = $this->visibilityPredicate($method, $expr);
            if ($visibility !== null) {
                return $visibility;
            }
        }

        if ($method === 'isFirstClassCallable') {
            return $this->unreachable('Mago parses `f(...)` as a partial application, which never reaches a call hook');
        }

        if ($expr->var instanceof Variable && $expr->var->name === 'this' && $this->context->currentClass instanceof ClassLike) {
            // The rule's own helper, unless the vocabulary has ported it. The value path already asks the
            // table before inlining and says why; a helper reached as a *condition* arrived here instead, and
            // this shortcut answered first. `hasReturnReturnFunctionLike()` is the case: it runs a php-parser
            // traverser, so inlining it refuses on `new NodeTraverser()` — inside the body the port exists to
            // replace. Asking here as well makes one order hold for both paths.
            $ported = $this->resolveCollaboratorCall($expr, $expr->getStartLine());
            if ($ported !== null) {
                return $this->operand($ported);
            }

            return $this->inlineOwnHelper($method, $args, $expr->getStartLine());
        }

        $reflected = $this->reflectionProviderCall($expr, $method, $args);
        if ($reflected !== null) {
            return $reflected;
        }

        if (in_array($method, ['isRelative', 'isSpecialClassName'], true) && $args === []) {
            $subject = $this->resolve($expr->var, $expr->getStartLine());
            $support = $method === 'isRelative' ? 'is_relative_name' : 'is_special_class_name';

            return $this->context->backend->call($support, [$this->operand($subject)]);
        }

        $this->refuseCallOnService($expr, $method);

        $configured = $this->resolveValueObjectGetter($expr, $method, $expr->getStartLine());
        if ($configured !== null) {
            return $this->operand($configured);
        }

        // A collaborator call the runtime answers, asked before inlining rather than after. A helper the
        // vocabulary has ported is not one to inline: `passesAsBoolean()` reads as a condition, so it arrives
        // here rather than through the value path, and inlining it refused inside the helper's own body on
        // the early return this port exists to remove.
        $ported = $this->resolveCollaboratorCall($expr, $expr->getStartLine());
        if ($ported !== null) {
            return $this->operand($ported);
        }

        // `if (! $node->getMethod('__construct'))` — the same lookup the value path already resolves, asked as
        // a truthiness test. php-parser answers the declaration or null, so the condition is the null check;
        // without this the predicate path refused a call the resolver two hundred lines up already knows.
        $lookup = $this->resolveMethodLookup($expr, $expr->getStartLine());
        if ($lookup !== null) {
            return $this->operand($lookup) . ' !== null';
        }

        // A collaborator that does not declare this method is not a collaborator for this call, and saying so
        // by name beats "no method X() to inline", which points at a class the reader had no reason to expect.
        $collaborator = $this->collaboratorClass($expr->var, $expr->getStartLine());
        if ($collaborator !== null && $this->declaresMethod($collaborator['class'], $method)) {
            return $this->inlineMethod($collaborator['class'], $method, array_values($args), $expr->getStartLine(), $collaborator['uses']);
        }

        throw new Refusal("method call outside the vocabulary ->{$method}()", $expr->getStartLine());
    }

    private function functionPredicate(FuncCall $expr): string
    {
        if (! $expr->name instanceof Name) {
            throw new Refusal('call to a dynamic function name', $expr->getStartLine());
        }

        $name = $expr->name->toString();
        $args = $expr->getArgs();

        if (in_array($name, ['str_ends_with', 'str_starts_with', 'str_contains'], true) && count($args) === 2) {
            $subject = $this->resolve($args[0]->value, $expr->getStartLine());
            $needle = $this->bytesValue($args[1]->value, $expr->getStartLine());

            if ($subject['kind'] === 'file') {
                $support = ['str_ends_with' => 'file_ends_with', 'str_starts_with' => 'file_starts_with', 'str_contains' => 'file_contains'][$name];

                return $this->context->backend->call($support, Transpiler::$target === 'php' ? ['$context', $needle] : ['context', $needle]);
            }

            // A method's written name is a name node here and a string to the rule, so it goes through the byte
            // helpers like any other name once its text is read.
            if ($subject['kind'] === 'method-name' && Transpiler::$target === 'php') {
                $support = ['str_ends_with' => 'bytes_end_with', 'str_starts_with' => 'bytes_start_with', 'str_contains' => 'bytes_contain'][$name];

                return $this->context->backend->call($support, ['Support::methodName(' . $this->operand($subject) . ')', $needle]);
            }

            if (in_array($subject['kind'], ['class-name', 'bytes', 'name-expr'], true)) {
                $support = ['str_ends_with' => 'bytes_end_with', 'str_starts_with' => 'bytes_start_with', 'str_contains' => 'bytes_contain'][$name];
                // A name node carries its text; the byte helpers take the text, which is the same route
                // `in_array()` and a message argument take for this kind.
                $value = $subject['kind'] === 'name-expr' && Transpiler::$target === 'php'
                    ? $this->context->backend->call('text_of', [$this->operand($subject)])
                    : $this->operand($subject);

                return $this->context->backend->call($support, [$value, $needle]);
            }

            // A written type hint, once the rule has read its text. `hintName()` answers the *resolved* name,
            // which is what `$param->type->toString()` gives after PHPStan's name resolution — so a rule
            // testing for a namespace prefix compares against the same string the original does.
            if (in_array($subject['kind'], ['hint', 'hint-option'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal("{$name}() on a type hint, which only the PHP target carries", $expr->getStartLine());
                }

                $support = ['str_ends_with' => 'bytes_end_with', 'str_starts_with' => 'bytes_start_with', 'str_contains' => 'bytes_contain'][$name];

                return $this->context->backend->call($support, [$this->nameText($subject, $expr->getStartLine()), $needle]);
            }

            throw new Refusal("{$name}() on a {$subject['kind']}", $expr->getStartLine());
        }

        // array_any(<list of strings>, fn ($x) => <predicate using $x>)
        if (in_array($name, ['array_any', 'array_all'], true) && count($args) === 2) {
            // Or over a list of *nodes*: `PreferAutowireAttributeOverConfigParamRule` asks it of
            // `$methodCall->getArgs()`. Tried *after* the string form, and the order is load-bearing rather
            // than stylistic -- asked first it resolved a `config-list`, which is a string list *and* an
            // `ITERABLES` row, reached its PHP-only guard and refused, taking the analyzer target from 34
            // emitted to 29 and the linter from 25 to 22 while php stayed at 147.
            try {
                $options = $this->stringList($args[0]->value, $expr->getStartLine());
            } catch (Refusal $stringForm) {
                $overNodes = $this->nodeListCombinator($name, $args, $expr->getStartLine());

                if ($overNodes === null) {
                    throw $stringForm;
                }

                return $overNodes;
            }

            $closure = $args[1]->value;
            if (! $closure instanceof ArrowFunction || count($closure->params) !== 1) {
                throw new Refusal("{$name}() with something other than a one-parameter arrow function", $expr->getStartLine());
            }

            $parameter = $closure->params[0]->var;
            if (! $parameter instanceof Variable || ! is_string($parameter->name)) {
                throw new Refusal("{$name}()'s parameter is not a simple variable", $expr->getStartLine());
            }

            $saved = $this->context->locals;
            $savedLiterals = $this->context->literals;
            $savedCaches = $this->context->caches;
            unset($this->context->literals[$parameter->name]);
            try {
                $this->context->locals[$parameter->name] = ['rust' => 'item', 'kind' => 'bytes', 'php' => '$item'];
                $predicate = $this->translateCondition($closure->expr);
            } finally {
                $this->context->locals = $saved;
                $this->context->literals = $savedLiterals;
                $this->context->caches = $savedCaches;
            }

            $list = $this->byteSliceList($options);
            $combinator = $name === 'array_any' ? 'any' : 'all';

            if (Transpiler::$target === 'php') {
                // PHP 8.4 has array_any(), but the generated rules should run on 8.1, so the support
                // runtime carries the combinator instead.
                return $this->context->backend->call($combinator === 'any' ? 'any_of' : 'all_of', [
                    $list,
                    "static fn (\$item): bool => {$predicate}",
                ]);
            }

            return "{$list}.iter().copied().{$combinator}(|item| {$predicate})";
        }

        if ($name === 'in_array' && count($args) >= 2) {
            return $this->inArrayPredicate($args, $expr->getStartLine());
        }

        if ($name === 'file_exists' && count($args) === 1) {
            return $this->pathExistsPredicate($args[0]->value, $expr->getStartLine());
        }

        if ($name === 'is_string' && count($args) === 1) {
            $target = $args[0]->value;
            if ($target instanceof PropertyFetch && $this->identifierName($target->name) === 'name') {
                $subject = $this->resolve($target->var, $expr->getStartLine());

                return Transpiler::$target === 'php'
                    ? $this->context->backend->call('direct_variable_name', ['$context', $this->operand($subject)]) . ' !== null'
                    : "support::direct_variable_name({$subject['rust']}).is_some()";
            }

            // A nullable string a helper handed back: `is_string($x)` is how a rule spells "the helper found
            // one", and the value is null when it did not.
            $subject = $this->resolve($target, $expr->getStartLine());
            if (in_array($subject['kind'], ['bytes', 'message'], true)) {
                return $this->operand($subject) . ' !== null';
            }

            throw new Refusal('is_string() on something outside the vocabulary', $expr->getStartLine());
        }

        // `fast_node_named($node, 'name')` — a global function `symplify/phpstan-rules` ships in
        // `src/functions/fast-functions.php`. Its body is
        // `$node instanceof Identifier || $node instanceof Name ? $node->toString() === $desiredName : false`,
        // which is the question `NamingHelper::isName()` asks and `nameEquals()` already answers. Two call sites
        // in the corpus, and the refusal named it correctly — it just had no row.
        // `fast_has_parent_constructor($scope)` — the same file's helper for "the class this sits in extends
        // one with a constructor". Three questions in one, and all three already have readings; the row is
        // here rather than the vocabulary's collaborator table because it is a global function.
        if ($name === 'fast_has_parent_constructor' && count($args) === 1) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a parent constructor test, which only the PHP target carries', $expr->getStartLine());
            }

            return 'Support::parentHasConstructor($context, $node)';
        }

        if ($name === 'fast_node_named' && count($args) === 2) {
            $literal = $this->stringLiteral($args[1]->value, $expr->getStartLine());

            return $this->nameEquals($this->resolve($args[0]->value, $expr->getStartLine()), $literal, $expr->getStartLine());
        }

        // `array_key_exists(<key>, self::MAP)` over a constant map the rule declares. The plugin carries the
        // constant itself, so the test is the original's, verbatim — no list is rebuilt and nothing about the
        // map's values has to be understood to answer membership.
        if ($name === 'array_key_exists' && count($args) === 2) {
            $map = $this->constantMapName($args[1]->value);
            if ($map !== null) {
                $key = $this->operand($this->resolve($args[0]->value, $expr->getStartLine()));

                return 'array_key_exists(' . $key . ', ' . $this->carryConstantMap($map) . ')';
            }
        }

        // `array_key_exists(<n>, $node->getArgs())` — whether the call has an argument at that position,
        // which is a count question rather than a key one. The rules asking write it both to guard a later
        // read and to report a missing argument, so the answer has to be the position and not the arity of
        // the whole list.
        if ($name === 'array_key_exists' && count($args) === 2) {
            // Speculative: the map test above writes the same function name with its table as the second
            // argument, and resolving that eagerly answered `unknown local $this` -- a regression this
            // branch caused on a shape that already worked.
            $subject = null;
            try {
                $subject = $this->resolve($args[1]->value, $expr->getStartLine());
            } catch (Refusal) {
            }

            // The position is a literal in one of the two tests the rule writes and a local read out of its
            // own table in the other -- `array_key_exists(1, ..)` beside
            // `array_key_exists($argumentPosition, ..)` -- so both spellings resolve here rather than only
            // the written one.
            $position = $args[0]->value instanceof Int_
                ? (string) $args[0]->value->value
                : $this->positionOperand($args[0]->value, $expr->getStartLine());
            if ($subject !== null && $subject['kind'] === 'args' && $position !== null) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('an argument-position test, which only the PHP target carries', $expr->getStartLine());
                }

                return $this->context->backend->call('arg_count', [$this->operand($subject)]) . ' > ' . $position;
            }
        }

        throw new Refusal("function call outside the vocabulary {$name}()", $expr->getStartLine());
    }

    /**
     * `isPublic()` and friends, of a method the codebase knows or of one as written.
     *
     * Two subjects answer the same question differently. A *reflection* answers from
     * `FunctionLikeMetadata->visibility` — not from its flags, which carry `STATIC`, `ABSTRACT` and `FINAL` and
     * no visibility at all, so a flags check would answer every method the same. A *declaration* answers from
     * its modifiers, which is the method as written and what a rule looping a class-like's body holds.
     *
     * Returns null when the subject is neither, so the caller keeps looking.
     */
    private function visibilityPredicate(string $method, MethodCall $expr): ?string
    {
        $subject = $this->resolve($expr->var, $expr->getStartLine());
        $line = $expr->getStartLine();

        if ($subject['kind'] === 'method-handle' && in_array($method, ['isPublic', 'isPrivate', 'isStatic'], true)) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("{$method}() on a method reflection, which only the PHP target carries", $line);
            }

            $helper = match ($method) {
                'isPublic' => 'reflectedMethodIsPublic',
                'isStatic' => 'reflectedMethodIsStatic',
                default => 'reflectedMethodIsPrivate',
            };

            return 'Support::' . $helper . '($context, '
                . $this->handlePart($subject, 'classPhp', $line) . ', '
                . $this->handlePart($subject, 'methodPhp', $line) . ')';
        }

        // The method-declaration hook's own node is the declaration, so the same helpers answer for it — once
        // it is a part, which is what they navigate.
        if ($subject['kind'] === 'hook-node' && $this->context->nodeKind === 'Method') {
            $subject = ['rust' => self::PHP_ONLY, 'kind' => 'method-decl', 'php' => 'Support::asPart($context, $node)'];
        }

        // A mixed class-like member keeps its modifiers at a level that depends on what it is, so the
        // declaration helpers above do not answer for one: measured in `internal/probe-class-members.php`, a
        // property's `Modifier` is a child of the `PlainProperty` inside it and a method's is its own. Only
        // `protected` is mapped, because it is the only one a rule asks of a mixed member — the others refuse
        // by name rather than reading the wrong level.
        if ($subject['kind'] === 'class-member') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal("{$method}() on a class-like member, which only the PHP target carries", $line);
            }

            if ($method !== 'isProtected') {
                throw new Refusal("{$method}() on a class-like member, where only isProtected() is mapped", $line);
            }

            return 'Support::memberIsProtected(' . $this->operand($subject) . ')';
        }

        if (! in_array($subject['kind'], ['method-decl', 'maybe-method-decl'], true)) {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal("{$method}() on a declaration, which only the PHP target carries", $line);
        }

        $helper = [
            'isPublic' => 'methodIsPublic',
            'isPrivate' => 'methodIsPrivate',
            'isProtected' => 'methodIsProtected',
            'isStatic' => 'methodIsStatic',
            'isMagic' => 'methodIsMagic',
        ][$method];

        return 'Support::' . $helper . '(' . $this->operand($subject) . ')';
    }

    /**
     * One of the vocabulary's node predicates, called on the operand.
     *
     * A predicate that answers from the node's *kind* has to look the node up, so it takes the context; one
     * that answers from the part alone does not. Named here rather than in the table so the table stays a
     * mapping from php-parser class to helper.
     *
     * @param Descriptor $subject
     */
    private function nodePredicate(string $predicate, array $subject, string $wanted, int $line): string
    {
        // Two independent facts about a predicate, kept apart because conflating them dropped a guard: whether
        // only the PHP runtime has it, and whether it has to look the node up. `is_dir_constant` is PHP-only
        // and needs no context; `is_literal_string` is both.
        if (in_array($predicate, self::PHP_ONLY_PREDICATES, true) && Transpiler::$target !== 'php') {
            throw new Refusal("instanceof {$wanted}, which only the PHP target carries", $line);
        }

        $arguments = in_array($predicate, self::CONTEXT_PREDICATES, true)
            ? ['$context', $this->operand($subject)]
            : [$this->operand($subject)];

        return $this->context->backend->call($predicate, $arguments);
    }

    /**
     * Whether a list holds names that came from Mago's metadata.
     *
     * Those arrive lowercased, so comparing against one folds case — which is what the original's strict
     * comparison against canonical names asks for. A list the rule filled itself holds whatever it put there,
     * and folding case for that would be wider than the `true` it was given, so it is not treated the same.
     *
     * @param Descriptor $haystack
     */
    private function holdsMetadataNames(array $haystack): bool
    {
        return $haystack['kind'] === 'class-names'
            || ($haystack['kind'] === 'list' && ($haystack['as'] ?? '') === 'class-name');
    }

    /**
     * `file_exists(<a path the rule built>)`.
     *
     * A plugin is PHP, so it asks the filesystem the same question the rule asks. Only of bytes: of anything
     * else there is no path to look up.
     */
    private function pathExistsPredicate(Expr $path, int $line): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal('a filesystem check, which only the PHP target carries', $line);
        }

        $subject = $this->resolve($path, $line);
        if (! in_array($subject['kind'], ['bytes', 'message'], true)) {
            throw new Refusal("file_exists() of a {$subject['kind']}", $line);
        }

        return $this->context->backend->call('path_exists', [$this->operand($subject)]);
    }

    /**
     * `count(<something>) === N`, for the two things a rule counts.
     *
     * An argument list compares against any number. A sole receiver class compares only against one: the helper
     * behind it hands back that class or null, so "exactly one" is "there is one" — and a rule asking for two
     * would be asking a question this cannot answer, which refuses rather than guessing.
     */
    private function countComparison(FuncCall $count, Expr $right, int $line): string
    {
        $subject = $this->resolve($count->getArgs()[0]->value, $line);

        // A declaration's parameter list is a plain PHP list, so its length is its length — any number is a
        // meaningful comparison, unlike the sole-receiver question below.
        // `constant-strings` beside them: the literal strings an inferred type holds are a plain PHP list of
        // them, and `MockMethodCallRule` asks `count(...) === 0` to mean "the argument is not a literal".
        // `class-names` the same way: the classes a type names, less whatever the rule filtered out, is a plain
        // PHP list, and `MockMethodCallRule` asks `count(...) === 0` to mean "nothing survived the filter".
        if (in_array($subject['kind'], ['param-decls', 'array-items', 'list', 'constant-strings', 'class-names'], true)) {
            return 'count(' . $this->operand($subject) . ') === ' . $this->intLiteral($right, $line);
        }

        if ($subject['kind'] === 'sole-class') {
            if ($this->intLiteral($right, $line) !== 1) {
                throw new Refusal('a receiver-class count other than one', $line);
            }

            return $this->operand($subject) . ' !== null';
        }

        if ($subject['kind'] !== 'args') {
            throw new Refusal('count() of something other than an argument list', $line);
        }

        $equals = Transpiler::$target === 'php' ? '===' : '==';

        return $this->context->backend->call('arg_count', [$this->operand($subject)])
            . " {$equals} " . $this->intLiteral($right, $line);
    }

    /**
     * `$classReflections === []` — "the type names no class at all".
     *
     * The *list* being empty, not the single-class reduction being null: a union receiver names two classes and
     * satisfies neither reading of the other one.
     *
     * @param Descriptor $subject
     */
    private function noClassNamed(array $subject, int $line): ?string
    {
        return $subject['kind'] === 'sole-class' && Transpiler::$target === 'php'
            ? $this->handlePart($subject, 'listPhp', $line) . ' === []'
            : null;
    }

    /** `preg_match(..) === 1` or a pattern match `=== []`, or null for any other comparison. */
    private function patternComparison(Expr $left, Expr $right, int $line): ?string
    {
        if ($right instanceof Int_ && $right->value === 1) {
            return $this->patternTest($left, $line);
        }

        return $right instanceof Array_ && $right->items === [] ? $this->saysNoMatch($left, '[]', $line) : null;
    }

    /** `count($node->getArgs()) === N` and `$args === []`. */
    private function equality(Expr $left, Expr $right, int $line): string
    {
        if ($left instanceof FuncCall && $left->name instanceof Name && $left->name->toString() === 'count') {
            return $this->countComparison($left, $right, $line);
        }

        // `preg_match($pattern, $subject) === 1`, which is how the corpus spells a pattern test that is not
        // written through Nette. The `1` is the only value worth comparing against — `0` is no match and
        // `false` is a broken pattern — and the helper answers the same boolean either way.
        //
        // `Regex::match($subject, $pattern) === []` is the same test asked the other way round.
        $match = $this->patternComparison($left, $right, $line);
        if ($match !== null) {
            return $match;
        }

        // A value that cannot exist in Mago's model, compared against anything, is false. Folded here rather
        // than refused: the comparison is real PHPStan code, and the answer is knowable.
        try {
            if ($this->resolve($left, $line)['kind'] === 'never') {
                return 'false';
            }
        } catch (Refusal) {
            // Not resolvable on its own; the paths below say what it is instead.
        }

        // <args> === []  /  <members> === []
        if ($right instanceof Array_ && $right->items === []) {
            $subject = $this->resolve($left, $line);

            // An argument list is iterable *and* countable, and only the count answers this: the PHP helper
            // hands back the list node, which is never equal to an empty array. Checked before the iterable
            // path, which would otherwise emit a comparison that is false whatever the call looks like.
            if ($subject['kind'] === 'args') {
                return $this->context->backend->call('arg_count', [$this->operand($subject)])
                    . (Transpiler::$target === 'php' ? ' === 0' : ' == 0');
            }

            $emptyClasses = $this->noClassNamed($subject, $line);
            if ($emptyClasses !== null) {
                return $emptyClasses;
            }

            // A list the rule built is as emptiable as one the vocabulary produced; it is absent from `ITERABLES`
            // only because nothing iterates it back. `param-decls` is the same case one step along: the
            // `foreach` over it is mapped where the loop is opened rather than through that table, so asking
            // whether a method takes no parameters at all had no reading.
            // `lookup` joins them for the same reason: it is an array at runtime, so a rule asking whether the
            // table came back empty is asking the question `=== []` already answers. It is absent from
            // `ITERABLES` because nothing iterates it back -- the two rules that read one ask `isset()` and a
            // value read, never a walk.
            if (isset(Vocabulary::ITERABLES[$subject['kind']]) || in_array($subject['kind'], ['list', 'param-decls', 'lookup'], true)) {
                if (Transpiler::$target === 'php') {
                    return $this->operand($subject) . ' === []';
                }

                return "{$subject['rust']}.is_empty()";
            }

            throw new Refusal("empty-array comparison against a {$subject['kind']}", $line);
        }

        // $flag === true / $flag === false
        if ($left instanceof Variable && is_string($left->name)
            && ($this->context->locals[$left->name]['kind'] ?? null) === 'bool'
            && ($wanted = $this->isBooleanLiteral($right)) !== null
        ) {
            $flag = $this->operand($this->context->locals[$left->name]);

            return $wanted === 'true' ? $flag : "!{$flag}";
        }

        // `$classReflection->is(TestCase::class) === false` — a predicate compared to a boolean literal. The
        // literal is what makes translating the left side as a predicate safe: an expression compared to
        // `true` or `false` can only have been one, so this cannot turn out to have been a value whose
        // inlining left lines behind.
        if ($left instanceof MethodCall && ($wanted = $this->isBooleanLiteral($right)) !== null) {
            $predicate = $this->methodPredicate($left);

            return $wanted === 'true' ? $predicate : '!(' . $this->stripOuterParentheses($predicate) . ')';
        }

        $againstNull = $this->nullComparison($left, $right, $line);
        if ($againstNull !== null) {
            return $againstNull;
        }

        // strtoupper($x) === $x  — the idiomatic "is this already uppercase" test
        if ($left instanceof FuncCall
            && $left->name instanceof Name
            && $left->name->toString() === 'strtoupper'
            && count($left->getArgs()) === 1
        ) {
            $inner = $this->resolve($left->getArgs()[0]->value, $line);
            $other = $this->resolve($right, $line);
            if ($inner['rust'] !== $other['rust']) {
                throw new Refusal('strtoupper() compared against something else', $line);
            }

            return $this->context->backend->call('is_uppercase', [$this->operand($inner)]);
        }

        $betweenStrings = $this->stringComparison($left, $right, $line);
        if ($betweenStrings !== null) {
            return $betweenStrings;
        }

        // <name>->toString() === 'literal'   /   <string local> === 'literal'
        if ($left instanceof MethodCall && $this->identifierName($left->name) === 'toString') {
            return $this->nameEquals($this->resolve($left->var, $line), $this->stringLiteral($right, $line), $line);
        }

        // `->toLowerString() === 'null'` is the same comparison with the case folded, and the fold is what the
        // rule wrote rather than something extra to emit — but only where the helper it lands on folds too.
        // Most do. A *member selector* does not, deliberately: `selectorIs()` compares method names as written.
        // So the fold has to travel, and it did not: `IllegalConstructorMethodCallRule` writes
        // `->toLowerString() !== '__construct'`, the port emitted the case-sensitive comparison, and it was
        // silent on `$subject->__CONSTRUCT()` where PHPStan reports. The comment here used to claim the helpers
        // already folded, which was true of every arm but the one that mattered.
        if ($left instanceof MethodCall
            && $left->name instanceof Identifier
            && $left->name->toString() === 'toLowerString'
        ) {
            return $this->nameEquals($this->resolve($left->var, $line), $this->stringLiteral($right, $line), $line, true);
        }

        if ($left instanceof PropertyFetch && $this->identifierName($left->name) === 'name') {
            return $this->nameFieldEquals($left, $right, $line);
        }

        // `local-name` is here for the *bound* spelling of a comparison the inline one already made:
        // `$node->name === 'x'` translated, and `$n = (string) $node->name; $n === 'x'` refused, because a
        // declaration's name resolves to `local-name` and only the other name kinds were listed. Two corpus
        // rules write the second form and neither asks anything the first does not.
        $subject = $this->resolve($left, $line);
        if (in_array($subject['kind'], ['local-name', 'name-selector', 'name-expr', 'extends', 'hint', 'hint-option'], true)) {
            return $this->nameEquals($subject, $this->stringLiteral($right, $line), $line);
        }

        // A value the rule computed, against a literal: `strtolower($name->getLast()) !== 'request'` is two
        // strings, and the case fold is the rule's own. Compared as strings rather than through the name
        // helpers, which fold case again and would make the fold invisible.
        // `attribute-name` joins them because an attribute's name *is* a computed string once the rule has
        // called `->toString()` on it, and a rule comparing it to `Attribute::class` is comparing two strings.
        if (in_array($subject['kind'], ['bytes', 'class-name'], true) && Transpiler::$target === 'php') {
            try {
                return $this->operand($subject) . ' === ' . $this->context->backend->bytes($this->stringLiteral($right, $line));
            } catch (Refusal $notLiteral) {
                // Two computed strings rather than one against a written word. The fold's agreement check is
                // the shape that needs it — `$record['paramName'] !== $site['paramName']` asks whether two
                // declarers named the flag parameter the same thing, and neither side is a literal. Reached
                // only after the literal reading fails, so nothing that compared against a word changes.
                $other = $this->resolve($right, $line);
                if (! in_array($other['kind'], ['bytes', 'class-name'], true)) {
                    throw $notLiteral;
                }

                return $this->operand($subject) . ' === ' . $this->operand($other);
            }
        }

        // `$parts === false` on a runtime split. `preg_split()` answers false only for a pattern it cannot
        // compile, and the pattern reached the helper as a literal the transpiler read out of the rule — so
        // the helper answers a list and the guard cannot hold. Folded rather than translated: there is no
        // `false` for the comparison to find.
        if ($right instanceof ConstFetch && strtolower($right->name->toString()) === 'false'
            && $this->resolve($left, $line)['kind'] === 'text-parts'
        ) {
            return $this->unreachable(
                'a runtime split answers a list: `preg_split()` returns false only for a pattern it cannot '
                . 'compile, and the pattern is a literal read out of the rule',
            );
        }

        // `$parentClass !== false` on a class handle whose helper answers null for "nothing found". The
        // original's absent value is `false` because it comes from `ReflectionClass::getParentClass()`; the
        // helper's is null, and the guard asks the same question either way. Faithful rather than lenient:
        // the two values are the same fact spelled differently, which is why this is folded into the null
        // test rather than compared against a boolean the helper never returns.
        if ($right instanceof ConstFetch
            && strtolower($right->name->toString()) === 'false'
            && $subject['kind'] === 'named-class'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a parent-class absence test, which only the PHP target carries', $line);
            }

            return $this->operand($subject) . ' === null';
        }

        throw new Refusal(
            'comparison outside the vocabulary: ' . $this->describe($left) . ' against ' . $this->describe($right),
            $line,
        );
    }

    /**
     * `<expr>->name === '<literal>'`, which means two different things depending on the receiver.
     *
     * On a variable it is php-parser's `Variable::$name` and the comparison is against the variable's own
     * name. On a receiver that already resolved to a name — `$node->name` of a method declaration is
     * `local-name` — the second `->name` is `Identifier::$name`, the same string, so reading it is the
     * identity and this is the name comparison.
     *
     * Taking the variable branch regardless emitted `directVariableName(declarationName(..))`, passing a
     * string where a Node is expected. It parsed, so nothing before `AnalysesTheEmittedPluginsTest` caught
     * it, and `$node->name->name` is how `RequireParentConstructCallRule` spells the test.
     */
    private function nameFieldEquals(PropertyFetch $left, Expr $right, int $line): string
    {
        $subject = $this->resolve($left->var, $line);
        $literal = $this->stringLiteral($right, $line);

        if (in_array($subject['kind'], ['local-name', 'name-selector', 'name-expr'], true)) {
            return $this->nameEquals($subject, $literal, $line);
        }

        if (Transpiler::$target === 'php') {
            return $this->context->backend->call('direct_variable_name', ['$context', $this->operand($subject)])
                . ' === ' . $this->context->backend->bytes($literal);
        }

        return "support::direct_variable_name({$subject['rust']}) == Some(&b\"{$literal}\"[..])";
    }

    /**
     * Both sides of a comparison as rendered numbers, when both sides are numbers.
     *
     * Only on the PHP target, and only for kinds that are already a number: a threshold rule compares what it
     * measured against what the neon configured, and neither operand is a node. Returning null leaves the
     * node-shaped comparisons below to the paths written for them.
     *
     * @return array{string, string}|null
     */
    private function numericOperands(BinaryOp $expr): ?array
    {
        if (Transpiler::$target !== 'php') {
            return null;
        }

        // `number` is a value the plugin computes rather than one the rule wrote — the analysed PHP version
        // is the one that reaches here, and a carried constant map's value is the other side of it.
        $numeric = ['int', 'config-number', 'number'];
        $line = $expr->getStartLine();
        try {
            $left = $this->constantMapValue($expr->left, $line) ?? $this->resolve($expr->left, $line);
            $right = $this->constantMapValue($expr->right, $line) ?? $this->resolve($expr->right, $line);
        } catch (Refusal) {
            return null;
        }

        if (! in_array($left['kind'], $numeric, true) || ! in_array($right['kind'], $numeric, true)) {
            return null;
        }

        return [$this->operand($left), $this->operand($right)];
    }

    /** `$intNode->value >= 1`, `count($found) <= 1` and friends. */
    /**
     * `count($type->getArrays()) > 0` — the whole idiom as one boolean, not a count of anything.
     *
     * `OperandsInArithmeticAdditionRule` opens with `count($leftType->getArrays()) > 0 &&
     * count($rightType->getArrays()) > 0` and declines, because `array + array` is a valid union in PHP. The
     * count is incidental: `getArrays()` answers a *type* question, and comparing its length against zero is
     * how PHPStan spells "is this type an array". Recognised whole rather than by modelling a collection this
     * vocabulary does not have — {@see Runtime\Types::typeIsWhollyArray()} carries the measured semantics,
     * including the part that is not the obvious reading: a union with a non-array member answers zero.
     *
     * Only `> 0`. Any other comparison against a length this port does not represent would be answering a
     * question about a collection with a boolean, so it falls through and refuses by its own name.
     */
    private function whollyArrayTest(BinaryOp $expr): ?string
    {
        if (! $expr instanceof Greater || $this->intLiteral($expr->right, $expr->getStartLine()) !== 0) {
            return null;
        }

        $counted = $expr->left;
        if (! $counted instanceof FuncCall
            || ! $counted->name instanceof Name
            || $counted->name->toString() !== 'count'
            || count($counted->getArgs()) !== 1
        ) {
            return null;
        }

        $inner = $counted->getArgs()[0]->value;
        if (! $inner instanceof MethodCall
            || ! $inner->name instanceof Identifier
            || $inner->name->toString() !== 'getArrays'
            || $inner->getArgs() !== []
        ) {
            return null;
        }

        $subject = $this->resolve($inner->var, $expr->getStartLine());
        if ($subject['kind'] !== 'type') {
            return null;
        }

        if (Transpiler::$target !== 'php') {
            throw new Refusal('an array-type test, which only the PHP target carries', $expr->getStartLine());
        }

        return $this->context->backend->call('type_is_wholly_array', [$this->operand($subject)]);
    }

    private function intComparison(BinaryOp $expr): string
    {
        $left = $expr->left;
        $operator = $this->numericOperator($expr);

        $arrayTest = $this->whollyArrayTest($expr);
        if ($arrayTest !== null) {
            return $arrayTest;
        }

        // `count(<a list>) <= N` — a plain PHP comparison, since both sides are numbers rather than nodes.
        if ($left instanceof FuncCall && $left->name instanceof Name && $left->name->toString() === 'count') {
            $counted = $this->countable($left, $expr->getStartLine());

            return $counted . ' ' . $operator . ' ' . $this->intLiteral($expr->right, $expr->getStartLine());
        }

        // Two numbers the rule already has: a measured value against a configured threshold. Both sides
        // resolve to numbers rather than to nodes, so the comparison is the plain PHP one — no helper, and
        // nothing about the node tree involved.
        $numeric = $this->numericOperands($expr);
        if ($numeric !== null) {
            return $numeric[0] . ' ' . $operator . ' ' . $numeric[1];
        }

        if (! $left instanceof PropertyFetch || $this->identifierName($left->name) !== 'value') {
            throw new Refusal('numeric comparison outside the vocabulary', $expr->getStartLine());
        }

        $subject = $this->resolve($left->var, $expr->getStartLine());
        $number = $this->intLiteral($expr->right, $expr->getStartLine());
        if (Transpiler::$target === 'php') {
            // Rust's `is_some_and` folds the absent case into the comparison; PHP has no equivalent, so
            // the operator is passed to the helper rather than emitted twice around a repeated call.
            return $this->context->backend->call('int_compares', [
                $this->operand($subject),
                $this->context->backend->bytes($operator),
                (string) $number,
            ]);
        }

        return "support::int_literal_value({$subject['rust']}).is_some_and(|value| value {$operator} {$number})";
    }

    /**
     * @param Descriptor $subject
     * @param bool $foldingCase whether the rule folded case itself, which only a selector comparison needs told
     */
    private function nameEquals(array $subject, string $literal, int $line, bool $foldingCase = false): string
    {
        // A comparison the rule folded, against something that is already a string: a constant name, a loop
        // item, a helper's parameter. The `bytes` arm below compares with `===`, which is case-sensitive, so
        // the fold the rule wrote was dropped — `AssertSameNullExpectedRule` writes
        // `->toLowerString() === 'null'` and the port was silent on `assertSame(NULL, $x)` where PHPStan
        // reports. The same defect the selector arm below records, one kind along.
        if ($foldingCase && in_array($subject['kind'], ['bytes', 'class-name'], true)) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a case-folded string comparison, which only the PHP target carries', $line);
            }

            return 'Support::nameIs(' . $this->operand($subject) . ', ' . $this->context->backend->bytes($literal) . ')';
        }

        // The one arm that compares as written. `nameIs()` over the selector's text is the same comparison the
        // other arms make, so a rule that wrote the fold gets it.
        if ($foldingCase && $subject['kind'] === 'name-selector') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a case-folded selector comparison, which only the PHP target carries', $line);
            }

            return 'Support::nameIs(Support::textOf(' . $this->operand($subject) . '), '
                . $this->context->backend->bytes($literal) . ')';
        }

        // A name metadata handed over is lowercased, so the fold {@see holdsMetadataNames()} applies to a
        // whole list applies to one item of it too. Without this the comparison read
        // `$implement === 'Rector\\VersionBonding\\Contract\\MinPhpVersionInterface'` against a
        // lowercased left side — never true, so the loop it guards never exited and the rule reported every
        // class the loop existed to let through. The fold is not the rule's own here; it is what makes the
        // metadata spelling comparable to the written one at all.
        if ($subject['kind'] === 'class-name' && ($subject['as'] ?? null) === 'metadata-name') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a metadata name comparison, which only the PHP target carries', $line);
            }

            return $this->context->backend->call('nameIs', [$this->operand($subject), $this->context->backend->bytes($literal)]);
        }

        return match ($subject['kind']) {
            // A declaration's own name. The descriptor carries a PHP rendering — `Vocabulary::FIELDS` maps
            // `->name` on a declaration to `Support::declarationName()` — and this arm emitted Rust regardless,
            // so the PHP target refused the rule with "operand is still Rust" and a Rust fragment for a reason.
            // The comparison is the one the `bytes` arm makes: text against the literal.
            'local-name' => Transpiler::$target === 'php'
                ? $this->operand($subject) . ' === ' . $this->context->backend->bytes($literal)
                : "support::local_name_is({$subject['rust']}, b\"{$literal}\")",
            'name-selector' => $this->context->backend->call('selector_is', [$this->operand($subject), $this->context->backend->bytes($literal)]),
            'name-expr' => $this->nameExprEquals($subject, $literal),
            // Already a string — a loop's bound item, a helper's parameter, the enclosing namespace. Compared
            // directly, because there is no node left to ask.
            'bytes', 'class-name' => Transpiler::$target === 'php'
                ? $this->operand($subject) . ' === ' . $this->context->backend->bytes($literal)
                : $this->operand($subject) . ' == b"' . $literal . '"',
            'extends' => $this->context->backend->call('extends_is', Transpiler::$target === 'php'
                ? ['$context', '$node', $this->context->backend->bytes($literal)]
                : ['context', 'node', $this->context->backend->bytes($literal)]),
            'hint', 'hint-option' => Transpiler::$target === 'php'
                ? $this->context->backend->call('hint_name_is', ['$context', $this->operand($subject), $this->context->backend->bytes($literal)])
                : sprintf(
                    'support::hint%s_name_is(context, %s, b"%s")',
                    $subject['kind'] === 'hint-option' ? '_option' : '',
                    $subject['rust'],
                    $literal,
                ),
            // Both are already resolved names, so the comparison is a string one — and both are compared against
            // a fully-qualified name, because that is what php-parser hands a rule after PHPStan has resolved
            // the AST.
            'attribute-name' => 'Support::nameIs(Support::attributeName($context, ' . $this->operand($subject) . '), ' . $this->context->backend->bytes($literal) . ')',
            'method-name' => 'Support::nameIs(Support::methodName(' . $this->operand($subject) . '), ' . $this->context->backend->bytes($literal) . ')',
            // `$node->name->toString() === 'class'` on a member name: the part carries its own text, and PHP
            // compares member names case-insensitively, which `nameIs()` already does.
            'name-part' => 'Support::nameIs(Support::textOf(' . $this->operand($subject) . '), ' . $this->context->backend->bytes($literal) . ')',
            // An arbitrary expression asked whether it *writes* this name, which is what
            // `NamingHelper::getName($node) === $name` asks. Compared with `===` rather than through
            // `nameIs()`: the original is strict, and a variable's name is case sensitive in PHP where a
            // member's is not. `writtenName()` answers null for anything that is not a variable, a name or an
            // identifier, so the comparison is false exactly where php-parser's is.
            'expr' => Transpiler::$target === 'php'
                ? 'Support::writtenName($context, ' . $this->operand($subject) . ') === ' . $this->context->backend->bytes($literal)
                : "support::expression_selector_is({$subject['rust']}, b\"{$literal}\")",
            default => throw new Refusal("name comparison against a {$subject['kind']}", $line),
        };
    }

    /**
     * Marks the guard being translated as unreachable, and gives the reason the output will carry.
     *
     * Returning the constant is what makes the guard collapse; recording the reason is what keeps the
     * collapse honest. Each reason here was checked by running the case the guard filters out through a
     * rule's good example and confirming the port reports nothing.
     */
    private function unreachable(string $reason): string
    {
        $this->context->unreachableGuard = $reason;

        return 'false';
    }

    /**
     * `$classReflection->isClass()`, and `$node->getOriginalNode() instanceof Class_`, inside the class
     * declaration hook. The same question, asked two ways.
     *
     * The PHP target asks it. It used to fold to "always true" and record the rule as narrowed, which was
     * wrong twice over: the fold is only sound where the plugin visits classes alone, and the recording claimed
     * a narrowing the predicate alone does not prove. `isClass() && $somethingElse` inside an exiting guard
     * leaves the rule reporting on enums and interfaces, and `! isClass()` reporting *only* there — but both
     * spellings set the flag, so the plugin dropped those targets and went silent on the very declarations the
     * rule is about.
     *
     * Asking at runtime costs a node-kind comparison and makes the guard the rule's own again, whatever it is
     * compounded with or negated by. The Rust target keeps the fold: its class hook fires for classes alone, so
     * the predicate really is always true there, and a rule that does *not* narrow is refused outright rather
     * than emitted — see the `classOnly` check in {@see emit()}.
     */
    private function classHookIsClass(): string
    {
        if (Transpiler::$target !== 'php') {
            $this->context->narrowedToClass = true;

            return $this->alwaysHolds('the class declaration hook fires for classes, never for an interface');
        }

        return $this->context->backend->call('declaration_kind_is', ['$context', '$node', $this->context->backend->bytes('Class')]);
    }

    /**
     * Whether the declaration the hook fired for is of one kind.
     *
     * Always the real question, never folded away. Folding it needed to know the target breadth, and the breadth
     * is only settled once the body is translated — so the fold and the targets each wanted the other's answer
     * first. Asking at runtime costs a node-kind comparison and removes the circularity: where the plugin
     * targets classes alone the answer is simply always no.
     */
    private function declarationKindIs(string $kind, string $described): string
    {
        if (Transpiler::$target !== 'php') {
            throw new Refusal("a {$described} declaration test, which only the PHP target carries");
        }

        return $this->context->backend->call('declaration_kind_is', ['$context', '$node', $this->context->backend->bytes($kind)]);
    }

    /** The enclosing-class test, from whichever source this hook provides. */
    private function enclosingClassIs(string $bytes): string
    {
        if ($this->context->classFrom === 'metadata') {
            $this->context->usesMetadata = true;

            return $this->context->backend->call('metadata_is', Transpiler::$target === 'php'
                ? ['$context', '$node', $bytes]
                : ['context', 'metadata', $bytes]);
        }

        return $this->context->backend->call('enclosing_class_is', Transpiler::$target === 'php'
            ? ['$context', '$node', $bytes]
            : ['context', $bytes]);
    }

    /**
     * @param Descriptor $subject
     */
    private function requireType(array $subject, int $line): void
    {
        // A null-stripped type answers every question a type does; the kind only records that `removeNull` was
        // applied on the way.
        if (! in_array($subject['kind'], ['type', 'type-without-null'], true)) {
            throw new Refusal('type query on something that is not a resolved type', $line);
        }
    }

    private function variableNameExpression(Expr $expr, int $line): string
    {
        if ($expr instanceof PropertyFetch && $this->memberName($expr->name, $expr->getStartLine()) === 'name') {
            $subject = $this->resolve($expr->var, $line);

            return "support::direct_variable_name({$subject['rust']}).unwrap_or_default()";
        }

        if ($expr instanceof Variable && is_string($expr->name) && isset($this->context->locals[$expr->name])) {
            $local = $this->context->locals[$expr->name];
            if ($local['kind'] === 'variable-name') {
                return $local['rust'];
            }
        }

        throw new Refusal('variable name outside the vocabulary', $line);
    }

    /**
     * A question about reflection, an inferred type, or one of the handles those produce.
     *
     * Null means "not one of these", so {@see resolve()} carries on with its other paths. Split out because
     * these branches share one idea — Mago has no reflection object, so every handle a rule holds is reduced to
     * the names a codebase lookup takes — and because `resolve()` is already the largest thing in this class.
     *
     * @return Descriptor|null
     */
    private function resolveReflection(Expr $expr, int $line): ?array
    {
        // `self::SOME_LIST` where the constant holds a list of strings. Known at transpile time, so it is
        // emitted as the list itself and iterates exactly like a configured one.
        if ($expr instanceof ClassConstFetch
            && $expr->class instanceof Name
            && in_array($expr->class->toString(), ['self', 'static'], true)
            && isset($this->context->arrayConstants[$this->memberName($expr->name, $line)])
        ) {
            $rendered = $this->byteSliceList($this->context->arrayConstants[$this->memberName($expr->name, $line)]);

            return ['rust' => $rendered, 'kind' => 'config-list', 'php' => $rendered];
        }

        // `$scope->getType(<the call's receiver>)` — the inferred type of the thing the method is called on.
        // A node hook is handed types only at the positions it asked for, and the receiver is one of them, so
        // the descriptor *is* `$context->receiverType`. Any other position is refused rather than answered
        // about the wrong expression, which is the same constraint {@see typeQuery()} enforces.
        // The receiver may be `$scope` or a local holding one -- `$rightScope = $node->getRightScope()` binds
        // the same scope under another name, and the two are measured equivalent where that matters. Asked of
        // the local's *kind* rather than of its spelling, so the reading does not depend on what the rule
        // called the variable.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getType'
            && $expr->var instanceof Variable
            && is_string($expr->var->name)
            && ($expr->var->name === 'scope'
                || ($this->context->locals[$expr->var->name]['kind'] ?? null) === 'scope')
            && count($expr->getArgs()) === 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('getType() as a value, which only the PHP target carries', $line);
            }

            $of = $this->resolve($expr->getArgs()[0]->value, $line);

            // Compared against the vocabulary's own navigation to this node kind's receiver rather than a
            // hardcoded path, so a hook whose receiver is reached differently cannot pass by accident. The
            // receiver arrives ready-made under `ReceiverType`, so it is preferred where it applies.
            $receiver = Vocabulary::FIELDS[$this->context->nodeKind]['var'][2] ?? null;
            // The table holds a template, and the hook's own node is what fills it here. Compared after the
            // substitution rather than before: the templates read `{base}` so a call the rule narrowed to
            // navigates itself, and comparing the unsubstituted form silently stopped matching — every rule
            // asking about its receiver moved off `$context->receiverType` and onto an expression lookup.
            $receiver = $receiver === null ? null : str_replace('{base}', '$node', $receiver);
            if ($receiver !== null
                && ($of['php'] ?? null) === $receiver
                && ! in_array($this->context->nodeKind, self::KINDS_WITHOUT_A_RECEIVER_TYPE, true)
            ) {
                $this->context->usesReceiverType = true;

                return ['rust' => self::PHP_ONLY, 'kind' => 'type', 'php' => '$context->receiverType'];
            }

            // Any other position is asked for by node. Probed rather than assumed, because this document and
            // its correction both had it wrong: a *node* hook that requests `ExpressionTypes` can ask
            // `$context->analysis->getExpressionType($node)` for any sub-expression, so no after-file hook is
            // needed. An array element of `[$this, 'handle']` answers `Fixture\Handler`.
            // A member name is a sub-expression like any other where it is computed — `$o->$n` names it with a
            // variable, and asking its type is how a rule tells a callable apart from a plain string.
            // `name-expr` is the class position of a static access, which is a written name *or* an
            // expression — `Foo::$m(...)` against `$class::$m(...)`. Asking its inferred type is only
            // meaningful in the second case, and the rules that ask have already guarded the first with
            // `instanceof Name`: `VariableStaticMethodCallableRule` resolves a written name and describes a
            // type, in the two arms of one `if`.
            // The hook's own node, which is a position of its own rather than a sub-expression.
            // `FileAnalysisRequirement::TargetExpressionTypes` embeds exactly it, and this transpiler never
            // asked for that requirement -- so the refusal below read as an SDK limit and was a gap here.
            // Probed: on `(int) $s` the targeted node's type is `int` and its operand's is `string`, which is
            // the pair `UselessCastRule` compares.
            if ($of['kind'] === 'hook-node') {
                $this->context->usesTargetExpressionTypes = true;

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'type',
                    'php' => 'Support::expressionType($context, $node)',
                ];
            }

            if (! in_array($of['kind'], ['expr', 'found-node', 'argument', 'const-item', 'name-part', 'name-expr'], true)) {
                throw new Refusal("the inferred type of a {$of['kind']}", $line);
            }

            $this->context->usesExpressionTypes = true;

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'type',
                'php' => 'Support::expressionType($context, ' . $this->operand($of) . ')',
                // The expression the type was asked of, kept so a question the type cannot answer can be put
                // to the expression instead. `$context->receiverType` carries none, which is what keeps the
                // constant-string arms below on their old rendering there.
                'of' => $this->operand($of),
            ];
        }

        // `$this->helper(..)` in value position — a label a rule builds for its message, most often. Reached
        // through the same producer machinery as an assignment, since it is the same helper either way.
        if ($this->isOwnMethodCall($expr)) {
            $method = $expr->name->toString();
            $declaring = $this->declaringOf($method);
            if ($declaring !== null) {
                $produced = $this->inlineValueProducer(
                    $this->findMethod($declaring['class'], $method),
                    $declaring,
                    $method,
                    array_values($expr->getArgs()),
                    $line,
                );

                if ($produced !== null) {
                    return $produced;
                }
            }
        }

        // `$this->ruleLevelHelper->findTypeToCheck($scope, <expr>, '', <criteria>)->getType()` — the whole
        // chain, recognised together because none of its parts means anything alone and the criteria is a
        // *closure over PHPStan Type objects*, which this vocabulary cannot carry. Only two rules in the
        // corpus call `findTypeToCheck()` directly, both `DynamicCallOnStaticMethods*`, and both pass the same
        // criteria — so the closure is validated by shape and anything else refuses by name rather than
        // being served silently by a stand-in built for a different question.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getType'
            && $expr->getArgs() === []
            && $expr->var instanceof MethodCall
            && $this->memberName($expr->var->name, $expr->var->getStartLine()) === 'findTypeToCheck'
        ) {
            $narrowed = $this->narrowedReceiverType($expr->var, $line);
            if ($narrowed !== null) {
                return $narrowed;
            }
        }

        // `Helper::method(..)` where the helper's source is in the package — inlined as a producer, the same
        // way a static helper in a *condition* already is. A rule package puts small resolvers on their own
        // classes, and hand-translating each one is how a vocabulary gap becomes a per-package special case.
        if ($expr instanceof StaticCall
            && $expr->class instanceof Name
            && ! in_array($expr->class->getLast(), ['self', 'static', 'parent'], true)
        ) {
            $produced = $this->inlineStaticProducer($expr, $line);
            if ($produced !== null) {
                return $produced;
            }
        }

        // `TypeCombinator::removeNull(<a type>)`. Not a no-op: a `?Widget` receiver carries a null atomic
        // beside the object one, so whether it was dropped decides whether the single-class question can be
        // answered at all — which is why the two are separate helpers rather than one tolerant one.
        if ($expr instanceof StaticCall
            && $expr->class instanceof Name
            && $expr->class->getLast() === 'TypeCombinator'
            && $this->memberName($expr->name, $expr->getStartLine()) === 'removeNull'
            && count($expr->getArgs()) === 1
        ) {
            $of = $this->resolve($expr->getArgs()[0]->value, $line);
            if ($of['kind'] !== 'type') {
                throw new Refusal("removeNull() of a {$of['kind']} rather than of an inferred type", $line);
            }

            return ['rust' => self::PHP_ONLY, 'kind' => 'type-without-null', 'php' => $this->operand($of)];
        }

        // `$scope->hasVariableType(<name>)` held as a value rather than asked immediately.
        // `DisallowedImplicitArrayCreationRule` binds the trinary to `$certainty` and then asks it twice, for
        // two different messages, so the tail never sees the call. Carries the rendered name; the question is
        // asked at the `->no()` / `->maybe()` tail that reads this kind.
        if ($expr instanceof MethodCall
            && $expr->var instanceof Variable && $expr->var->name === 'scope'
            && $this->memberName($expr->name, $expr->getStartLine()) === 'hasVariableType'
            && count($expr->getArgs()) === 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a definedness value held in a local, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'definedness',
                'php' => $this->phpVariableName($expr->getArgs()[0]->value, $line),
            ];
        }

        // `<a type>->toBoolean()`, which PHPStan answers with a boolean *type* -- `true`, `false`, or the
        // undecided `bool` -- and mago has no equivalent for. {@see booleanCastOf()} for why it carries the
        // receiver rather than computing anything here.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'toBoolean'
            && $expr->getArgs() === []
        ) {
            return $this->booleanCastOf($expr->var, $line);
        }

        // `->getValue()` on a constant-string type — the literal behind it.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getValue'
            && $expr->args === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if ($of['kind'] === 'type') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a constant type\u{2019}s value, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'php' => isset($of['of'])
                        ? 'Support::constantStringAt($context, ' . $of['of'] . ')'
                        : 'Support::constantStringOf(' . $this->operand($of) . ')',
                ];
            }

            // An element of `getConstantStrings()`. PHPStan hands back a `ConstantStringType` per element and
            // the rule asks each for its value; the list here already holds the values, so the reduction is
            // the identity and only the kind changes.
            if ($of['kind'] === 'constant-string') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => $this->operand($of)];
            }
        }

        // `->getConstantStrings()` on a type — every literal string it names, which a rule walks.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getConstantStrings'
            && $expr->args === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if ($of['kind'] !== 'type') {
                throw new Refusal("getConstantStrings() of a {$of['kind']} rather than of a type", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('the constant strings of a type, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'constant-strings',
                'php' => 'Support::constantStringsOf(' . $this->operand($of) . ')',
            ];
        }

        // `$union->getTypes()` -- a union's members, one inferred type each, which
        // {@see Runtime\AtomicShapes::unionMembers()} answers. Iterable through the `union-members` entry,
        // because the only thing a rule does with the list is walk it asking each member a question.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getTypes'
            && $expr->getArgs() === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if (! in_array($of['kind'], ['type', 'type-without-null'], true)) {
                throw new Refusal("getTypes() of a {$of['kind']}", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal("a union's members, which only the PHP target carries", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'union-members',
                'php' => 'Support::unionMembers(' . $this->operand($of) . ')',
            ];
        }

        // `$type->getIterableValueType()` -- the value type of an iterable, which
        // {@see Runtime\AtomicShapes::iterableValueType()} unions across atomics because mago spells it on
        // three different ones. Answers a `type`, so everything a rule asks of an inferred type is asked of
        // this the same way.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getIterableValueType'
            && $expr->getArgs() === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if (! in_array($of['kind'], ['type', 'type-without-null'], true)) {
                throw new Refusal("getIterableValueType() of a {$of['kind']}", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('an iterable value type, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'type',
                'php' => 'Support::iterableValueType(' . $this->operand($of) . ')',
            ];
        }

        // `getObjectClassReflections()` on a type. Mago has no reflection object, and a rule only ever asks
        // this to find out whether the receiver is one concrete class and which — so the list stands for that
        // one name, and `count(..) === 1` becomes "there is a name".
        // `getObjectClassNames()` asks for the same list as `getObjectClassReflections()` — the names rather
        // than reflections of them, and the names are all this translation ever kept.
        if ($expr instanceof MethodCall
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['getObjectClassReflections', 'getObjectClassNames'], true)
        ) {
            $of = $this->resolve($expr->var, $line);
            if (! in_array($of['kind'], ['type', 'type-without-null'], true)) {
                throw new Refusal("getObjectClassReflections() of a {$of['kind']}", $line);
            }

            $stripped = $of['kind'] === 'type-without-null';
            $helper = $stripped ? 'soleObjectClassIgnoringNull' : 'soleObjectClass';
            // The list follows the same strip. It did not, and the single-class rendering was the only one
            // any rule reached, so a nullable receiver answered the empty list to every rule that iterated —
            // emitted, loaded, ran, reported nothing. That is the failure static checks cannot see.
            $list = $stripped ? 'objectClassesIgnoringNull' : 'objectClasses';

            // Two renderings of one question, because rules ask it two ways. Most ask `count(..) === 1` and
            // then use the name, which is what `sole-class` is for. One iterates the list instead, and giving
            // that the single-class reduction would go silent on a union receiver — narrower than the rule, in
            // the direction this project refuses. So the list travels with it.
            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'sole-class',
                'php' => 'Support::' . $helper . '(' . $this->operand($of) . ')',
                'listPhp' => 'Support::' . $list . '(' . $this->operand($of) . ')',
            ];
        }

        // `getParams()` on a declaration under analysis — the parameters as *written*, not the metadata a
        // reflection lookup returns. A Symfony config file is a closure taking a `ContainerConfigurator`, so the
        // whole config-closure family gates on this list and on the first parameter's written type.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getParams'
        ) {
            // Or of a method the rule reached in a loop over the class's own methods. `declaredParams()`
            // navigates a `Part` as readily as the hook's `Node` — the hardcoded `$node` was the only thing
            // holding it to the declaration under analysis, and `NoControllerMethodInjectionRule` walks
            // `getMethods()` and asks each one.
            $of = $this->resolve($expr->var, $line);
            if (! in_array($of['kind'], ['hook-node', 'method-decl', 'maybe-method-decl'], true)) {
                throw new Refusal("getParams() of a {$of['kind']} rather than of a declaration", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('getParams(), which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'param-decls',
                'php' => 'Support::declaredParams($context, ' . ($of['kind'] === 'hook-node' ? '$node' : $this->operand($of)) . ')',
            ];
        }

        // `getVariants()` on a method handle. PHPStan models a function-like as one or more *variants* — a
        // stubbed overload set — and Mago does not: `FunctionLikeMetadata` carries exactly one `parameters`
        // list. So the variant list stands for the handle itself, and asking for its single member gives the
        // handle back.
        //
        // The divergence, documented rather than guessed at: a rule that reaches the multi-variant branch and
        // selects by argument types gets the single list here instead. Mago has no second list to choose from,
        // so there is nothing to refuse *to* — a genuinely overloaded stub is where the two disagree.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getVariants'
        ) {
            $subject = $this->resolve($expr->var, $line);
            if ($subject['kind'] === 'method-handle') {
                return ['kind' => 'variants'] + $subject;
            }
        }

        if ($expr instanceof Ternary) {
            $single = $this->singleVariant($expr, $line);
            if ($single !== null) {
                return $single;
            }
        }

        // `getParameters()` on a variant, and a position read out of the list it hands back. Neither exists as
        // a value in Mago, so both stay the method handle and the position rides along with it: every question
        // a rule asks of a parameter takes the class, the method and the index.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getParameters'
        ) {
            $subject = $this->resolve($expr->var, $line);
            if (in_array($subject['kind'], ['variants', 'method-handle'], true)) {
                return ['kind' => 'parameters'] + $subject;
            }
        }

        // `$parameters[$i]` and `$parameters[$i] ?? null` — a position in a parameter list. The `?? null` says
        // the position may not exist, which is what the helpers answer with null anyway, so it needs no
        // translation of its own.
        if ($expr instanceof Coalesce && $this->isNullConstant($expr->right)) {
            return $this->resolve($expr->left, $line);
        }

        // `$cache[$k]` where `$cache` is a cache this dropped: the read *is* the question the cache stood for.
        // Before the generic read below, because the cache is not an array in the emitted plugin — there is
        // nothing to index.
        if ($expr instanceof ArrayDimFetch
            && $expr->var instanceof Variable
            && is_string($expr->var->name)
            && isset($this->context->caches[$expr->var->name])
        ) {
            $cached = $this->context->caches[$expr->var->name];
            if ($cached['kind'] === 'unfilled-cache') {
                throw new Refusal('a cache read before anything filled it', $line);
            }

            return $cached;
        }

        if ($expr instanceof ArrayDimFetch && $expr->dim instanceof Expr) {
            $list = $this->resolve($expr->var, $line);

            // A field of a produced record. Bound at transpile time by the producer, so this is a lookup in
            // that table rather than an array read in the emitted plugin.
            if ($list['kind'] === 'record') {
                $field = $this->rawStringLiteral($expr->dim, $line);
                $found = $list['record'][$field] ?? throw new Refusal("the record carries no {$field}", $line);
                if ($found['kind'] === 'unresolved') {
                    throw new Refusal("the record's {$field} is " . ($found['reason'] ?? 'outside the vocabulary'), $line);
                }

                return $found;
            }

            // `$classReflections[0]` — the sole class the list stands for, or null, which every helper that
            // takes it tolerates.
            if ($list['kind'] === 'sole-class') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'named-class', 'php' => $this->operand($list)];
            }

            // `$closure->getParams()[0]` — a position in a declaration's parameter list.
            if ($list['kind'] === 'param-decls') {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'param-decl',
                    'key' => $this->exprKey($expr),
                    'php' => 'Support::declaredParamAt($context, $node, ' . $this->intLiteral($expr->dim, $line) . ')',
                ];
            }

            // `$variants[0]` is the one variant Mago has, so the index says nothing and the handle carries
            // through unchanged. Answered before the index is resolved, because a literal `0` is not a value
            // this vocabulary resolves and does not need to be.
            if ($list['kind'] === 'variants') {
                return $list;
            }

            if ($list['kind'] === 'parameters') {
                $index = $this->resolve($expr->dim, $line);
                if ($index['kind'] !== 'int') {
                    throw new Refusal("a parameter read at a {$index['kind']} rather than at a position", $line);
                }

                return ['kind' => 'parameter', 'indexPhp' => $this->operand($index)] + $list;
            }
        }

        // `getParentClass()` — the class a class-like extends, which metadata answers directly with
        // `directParentClass`. The *direct* parent, not the chain: `parentClasses` holds every ancestor and
        // the rules that ask this ask about the one the declaration names.
        //
        // The answer is a named class, so the questions that follow it are the ones a named class already
        // takes — `instanceof ClassReflection` becomes the existence test, `isAbstract()` goes to the
        // codebase — and null flows through all of them, which is what a class with no parent gives.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getParentClass'
            && $expr->args === []
        ) {
            $subject = $this->resolve($expr->var, $line);
            $named = match ($subject['kind']) {
                'class-reflection' => 'Support::enclosingClassName($context, $node)',
                'named-class' => $this->operand($subject),
                default => null,
            };

            if ($named !== null) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a parent class, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'named-class',
                    'php' => 'Support::parentClassName($context, ' . $named . ')',
                ];
            }
        }

        // `getFileName()` on a named class is the *path*, which metadata carries and which is all a rule
        // testing for a `vendor` segment needs. Ahead of the refusal below because that one is about parsing
        // another file's tree, which is a different question and a different obstacle.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getFileName'
            && $expr->args === []
            && $this->resolve($expr->var, $line)['kind'] === 'named-class'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a declaring file path, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::namedClassFile($context, ' . $this->operand($this->resolve($expr->var, $line)) . ')',
            ];
        }

        // `getFileName()` on a class the rule resolved — asking where *another* file is so its source can be
        // parsed. Refused by name rather than as an access path, because the accessor is not the obstacle and
        // the reason is not that the SDK cannot answer it. It can, and the route is measured
        // (`internal/probe-declaring-file-body.php`): `Codebase::getDeclaringMethod()` gives the declaring
        // file, `AfterAnalysisContext->analysis->files` finds that file's analysis, and `getSourceFile()` hands
        // over its tree. What cannot do it is a *node* hook — `FileAnalysis::getSourceFile()` and
        // `getNodeSourceFile()` both take no argument and answer about the one file the hook was given.
        //
        // So the obstacle is the hook kind, and the cost is the rule's other checks: a merged rule bundles
        // sub-rules that are node-shaped and translate today, and moving the whole rule to a whole-project hook
        // to serve one of them gives up the per-node dispatch and the inferred types the rest depend on. The
        // transpiler would also have to choose the hook from what a rule needs rather than from its
        // `getNodeType()` — the same change the collector-shaped rules want, and theirs to land with.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getFileName'
            && $expr->args === []
        ) {
            throw new Refusal(
                'the file another class is declared in, so its source can be parsed. Reachable, but only from a '
                . 'whole-project hook: a node hook is handed one file. Moving a merged rule there to serve one '
                . 'of its checks gives up the per-node dispatch its other checks need',
                $line,
            );
        }

        // `$classReflection->getInterfaces()`  every interface the class implements, transitively, which is
        // what a rule comparing its own method names against the ones it inherits walks. Only of a class this
        // port already reduced to a name: of anything else there is no class to ask the codebase about.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getInterfaces'
            && $expr->args === []
        ) {
            $subject = $this->resolve($expr->var, $line);
            if (in_array($subject['kind'], ['named-class', 'class-name'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal("a class's interfaces, which only the PHP target carries", $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'class-names',
                    'php' => 'Support::interfaceNames($context, ' . $this->operand($subject) . ')',
                ];
            }
        }

        // `$node->getMethodReflection()` on a method-declaration hook  the method the hook fired for, as a
        // handle. PHPStan hands `InClassMethodNode` a reflection of the method being declared; here the node
        // *is* that declaration, so the handle is its enclosing class and its own name. Only that hook: on any
        // other node this would be a reflection of something the hook was not given.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getMethodReflection'
            && $expr->args === []
            && $this->resolve($expr->var, $line)['kind'] === 'hook-node'
            && $this->context->nodeKind === 'Method'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a method reflection, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'method-handle',
                'php' => self::PHP_ONLY,
                'classPhp' => 'Support::enclosingClassName($context, $node)',
                'methodPhp' => 'Support::declarationName($context, $node)',
            ];
        }

        // `$methodReflection->getPrototype()`  answered as the *declaring* method, which is not the same
        // question and is the same answer wherever the result is compared against a class name.
        //
        // Measured, in `internal/probe-prototype-vs-ancestors-*.php`. PHPStan's prototype follows the written
        // `implements` order: `implements FirstIface, SecondIface` answers `FirstIface` and the reverse
        // spelling answers `SecondIface`. Mago answers `getClassAncestors()` for both as the same sorted,
        // lowercased list, so no walk over it can tell the two apart  the general question is unportable to a
        // node hook, and reading the written order would mean reading an ancestor's own `implements` clause in
        // another file.
        //
        // What makes the substitution exact here is what the divergence needs: prototype and declaring class
        // differ **only** when an ancestor *interface* declares the method. `DynamicCallOnStaticMethodsRule`
        // compares the result against `TypeInferenceTestCase` and `PHPStanTestCase`, both classes, so the
        // divergence cannot reach the comparison. A rule comparing a prototype against an *interface* name
        // needs the ordering above and has to refuse instead.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getPrototype'
            && $expr->args === []
        ) {
            $subject = $this->resolve($expr->var, $line);
            if ($subject['kind'] === 'method-handle') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a method prototype, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'method-handle',
                    'php' => self::PHP_ONLY,
                    'classPhp' => 'Support::declaringClassOfMethod($context, '
                        . $this->handlePart($subject, 'classPhp', $line) . ', '
                        . $this->handlePart($subject, 'methodPhp', $line) . ')',
                    'methodPhp' => $this->handlePart($subject, 'methodPhp', $line),
                ];
            }
        }

        // `getDeclaringClass()` on a method handle — the class a method *comes from*, not the receiver. A rule
        // gates on it so a first-party class inheriting a vendor method is judged by where the method is
        // declared, and Mago answers exactly that question.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getDeclaringClass'
        ) {
            $subject = $this->resolve($expr->var, $line);
            if ($subject['kind'] === 'method-handle') {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'named-class',
                    'php' => 'Support::declaringClassOfMethod($context, ' . $this->handlePart($subject, 'classPhp', $line)
                        . ', ' . $this->handlePart($subject, 'methodPhp', $line) . ')',
                ];
            }
        }

        // `$scope->getFunction()` — the function or method the node sits in, which a rule asks for so it can
        // compare the name. Not the same call as the `$reflectionProvider->getFunction($name, $scope)` below,
        // which resolves a function the code *names*; this one is about where the node is, and
        // `enclosingFunctionName()` already answers it for the cognitive-complexity port.
        //
        // The name rather than a handle, because the name is the whole of what the rules ask: `=== null`
        // outside a function, and `->getName()` for the comparison. A handle would be a kind with two arms
        // and no third question behind them.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getName'
            && $expr->args === []
            && $this->isScopeGetFunction($expr->var)
        ) {
            return $this->enclosingFunctionNameDescriptor($line);
        }

        if ($this->isScopeGetFunction($expr)) {
            return $this->enclosingFunctionNameDescriptor($line);
        }

        // `$reflectionProvider->getFunction($name, $scope)->getName()` — the name the codebase knows the
        // function under, which is what a rule compares against when a namespaced call may fall back to a
        // global function.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getName'
            && $expr->args === []
            && $expr->var instanceof MethodCall
            && $this->memberName($expr->var->name, $expr->var->getStartLine()) === 'getFunction'
            && count($expr->var->getArgs()) >= 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a resolved function name, which only the PHP target carries', $line);
            }

            $named = $this->resolve($expr->var->getArgs()[0]->value, $line);

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->context->backend->call('function_name', ['$context', $this->nameText($named, $line)]),
            ];
        }

        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getName' && $expr->args === []) {
            $base = $this->resolve($expr->var, $line);

            // A constant read answers its own name from the codebase, resolved the way PHP resolves it. The
            // rule interpolates this into the message, so it is the *found* name rather than the text as
            // written — `PHP_EOL` inside a namespace is looked up prefixed and found bare.
            if ($base['kind'] === 'constant-read') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a constant name, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'php' => $this->context->backend->call('constant_name', ['$context', $this->operand($base)]),
                ];
            }

            // `$methodReflection->getName()` — the *canonical* name the codebase declares, not the name the
            // rule looked the method up by. PHPStan reads it off the reflection, so a call written
            // `$o->STATICMETHOD(...)` interpolates the declared spelling into the message; reusing the
            // written name would diverge on any method not spelled as declared, and the gate compares message
            // text. {@see Runtime\ReflectedMethods::reflectedMethodName()} reads `originalName` for the same reason.
            if ($base['kind'] === 'method-handle') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a reflected method name, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'php' => 'Support::reflectedMethodName($context, ' . $this->handlePart($base, 'classPhp', $line)
                        . ', ' . $this->handlePart($base, 'methodPhp', $line) . ')',
                ];
            }

            // A class this transpiler already reduced to its name answers `getName()` with itself:
            // `getDeclaringClass()->getName()` and a class a loop bound both arrive here.
            if (in_array($base['kind'], ['named-class', 'class-name'], true)) {
                return ['rust' => $base['rust'], 'kind' => 'class-name'] + $base;
            }

            // Falls through rather than refusing when the base is something else — a parameter, for one, whose
            // `getName()` a later branch answers. Refusing here made this the only answer to `getName()` there
            // is, which cost three emitting rules the moment a bound class started arriving.
            if ($base['kind'] === 'class-reflection') {
                // Rust reads the name off the declaration hook's metadata, which only that hook is handed. The
                // PHP helper walks up to the enclosing class-like from whatever node fired, so any hook can
                // ask — and a rule asking "which class am I in" from a call hook is ordinary.
                if ($this->context->classFrom !== 'metadata' && Transpiler::$target !== 'php') {
                    throw new Refusal('getName() outside a declaration hook', $line);
                }

                $this->context->usesMetadata = $this->context->classFrom === 'metadata';

                return [
                    'rust' => 'support::metadata_name(metadata)',
                    'kind' => 'class-name',
                    'php' => 'Support::enclosingClassName($context, $node)',
                ];
            }
        }

        $parents = $this->resolveParentClassNames($expr, $line);
        if ($parents !== null) {
            return $parents;
        }

        // `$classLike->getConstants()` — the constant declarations written in a class-like body. php-parser's own
        // lookup on the declaration, not a reflection call: it answers with what this class writes, which is
        // what a rule reading their values wants.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getConstants'
            && $expr->args === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if (in_array($of['kind'], ['hook-node', 'subtree', 'expr'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('the constants a declaration writes, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'const-decls',
                    'php' => 'Support::constantDeclarations($context, ' . $this->operand($of) . ')',
                ];
            }
        }

        // `$scope->getFunctionName()` — the function or method the node sits in, which a rule uses to exempt
        // magic accessors from a rule about dynamic names.
        if ($expr instanceof MethodCall
            && $expr->var instanceof Variable
            && $expr->var->name === 'scope'
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getFunctionName'
            && $expr->args === []
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('the enclosing function name, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::enclosingFunctionName($context, $node)',
            ];
        }

        $traits = $this->resolveUsedTraitNames($expr, $line);
        if ($traits !== null) {
            return $traits;
        }

        // `$classReflection->getDisplayName()` — how PHPStan prints the class in a message, which for a plain
        // declaration is its fully qualified name.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getDisplayName'
            && $expr->args === []
            && in_array($this->resolve($expr->var, $line)['kind'], ['class-reflection', 'named-class'], true)
        ) {
            // A class this transpiler already reduced to a name prints as that name. `getDeclaringClass()`
            // answers a `named-class`, and PHPStan's `getDisplayName()` on a plain class reflection is its
            // name too — the generic decoration it adds applies to generic types, which this port has no
            // descriptor for and would refuse before reaching here.
            $resolved = $this->resolve($expr->var, $line);
            if ($resolved['kind'] === 'named-class') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a class display name, which only the PHP target carries', $line);
                }

                return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => $this->operand($resolved)];
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('a class display name, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'class-name',
                'php' => 'Support::enclosingClassName($context, $node)',
            ];
        }

        // Reflection on the code under analysis, performed at the analyser's own runtime. PHPStan can answer it
        // because larastan boots the application in the same process, so anything that application registers at
        // runtime is loaded by the time a rule asks.
        //
        // Probed in a real worker (`internal/probe-facade-alias.php`), because the two halves of this are easy
        // to assume and were worth separating: a worker autoloading the same vendor tree resolves
        // `Illuminate\Support\Facades\Cache` but not the alias `Cache`, `AliasLoader` is never loaded, and
        // `getcwd()` is the config's directory rather than the project root — so the discovery larastan uses to
        // find `bootstrap/app.php` would not find it either. The same file booted through larastan's bootstrap
        // resolves all three aliases.
        //
        // So a port would load, ask, find nothing, and look complete doing it. Refused by name: booting an
        // application inside every analyser worker is a decision about what a plugin *is*, not a translation.
        if ($expr instanceof New_
            && $expr->class instanceof Name
            && str_starts_with($expr->class->getLast(), 'Reflection')
        ) {
            throw new Refusal(
                'runtime reflection on the analysed code: a plugin worker autoloads the project but does not '
                . 'boot it, so a name the application registers at runtime resolves to nothing. Where the '
                . 'question behind it is answerable from the codebase, translate that instead — this refusal is '
                . 'about the route the rule took, not about the question it asks',
                $line,
            );
        }

        // `new NodeFinder()` — php-parser's subtree search. Stateless, so the handle carries nothing and only the
        // calls on it translate. A `find()`/`findFirst()` with a closure filter is refused there by name.
        if ($expr instanceof New_ && $expr->class instanceof Name && $expr->class->getLast() === 'NodeFinder') {
            return ['rust' => self::PHP_ONLY, 'kind' => 'node-finder', 'php' => self::PHP_ONLY];
        }

        // `$stmt->expr` on a statement a body's list yielded — the expression it holds. Only of a statement
        // item: `->expr` on anything else is a different field of a different node, and answering it from
        // here would be one mapping serving two questions. Mago wraps each item in a `Statement` category
        // node, so {@see Runtime\Statements::expressionOf()} looks through that before reading it.
        if ($expr instanceof PropertyFetch
            && $this->memberName($expr->name, $expr->getStartLine()) === 'expr'
        ) {
            $base = $this->resolve($expr->var, $line);
            if ($base['kind'] === 'expr' && ($base['as'] ?? '') === 'statement') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal("a statement's expression, which only the PHP target carries", $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'expr',
                    'php' => 'Support::statementExpression($context, ' . $this->operand($base) . ')',
                ];
            }
        }

        // `$node->stmts` — the statements a node holds, not the node. For a rule counting nested `foreach`
        // statements the distinction is the rule: searching the node itself finds the one it started from.
        // `getStmts()` is the same question as `->stmts` one call along: `InClassMethodNode` hands a rule the
        // declaration and the rule asks it for its body either way. Folded here rather than mapped separately
        // so the `as: statement` marker below cannot be set on one spelling and not the other.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getStmts'
            && $expr->args === []
        ) {
            $expr = new PropertyFetch($expr->var, new Identifier('stmts'), $expr->getAttributes());
        }

        if ($expr instanceof PropertyFetch
            && $this->memberName($expr->name, $expr->getStartLine()) === 'stmts'
        ) {
            $base = $this->resolve($expr->var, $line);
            if ($base['kind'] === 'hook-node') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('->stmts, which only the PHP target carries', $line);
                }

                // A class-like keeps members, not statements, and the two are different lists. `bodyOf()`
                // looks for a body kind — `MethodBody`, `Block`, a loop body — and a class-like has none, so
                // reading `$classLike->stmts` through it answered the empty list for every class: a rule that
                // emits, runs, walks nothing and reports nothing. Measured in
                // `internal/probe-class-members.php`: the members are `ClassLikeMember` children of the
                // class-like itself, one declaration each.
                if ($this->context->nodeKind === 'Class') {
                    return [
                        'rust' => self::PHP_ONLY,
                        'kind' => 'class-members',
                        'php' => 'Support::classMembers($context, ' . $this->operand($base) . ')',
                    ];
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'subtree',
                    // Marked so the items this yields are known to be *statements* when the loop binds one.
                    // The binder copies `as` off the iterated subject, not off the `ITERABLES` row, so the
                    // marker belongs here  put on the row instead it is never read, and `$stmt->expr` fell
                    // through to a mapping that answered about the hook node. That emitted a plugin reading the
                    // closure's own first expression for every statement in it: it parsed, loaded, ran and
                    // reported the wrong thing, which is worse than refusing.
                    'as' => 'statement',
                    'php' => 'Support::bodyOf($context, ' . $this->operand($base) . ')',
                ];
            }
        }

        // `$nodeFinder->findInstanceOf(<subtree>, Some::class)` — every node of a kind below the subtree.
        if ($expr instanceof MethodCall
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['findInstanceOf', 'findFirstInstanceOf'], true)
            && count($expr->getArgs()) === 2
        ) {
            $finder = $this->resolve($expr->var, $line);
            if ($finder['kind'] !== 'node-finder') {
                throw new Refusal("findInstanceOf() on a {$finder['kind']} rather than on a node finder", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('a subtree search, which only the PHP target carries', $line);
            }

            $searched = $this->resolveClassName($expr->getArgs()[1]->value instanceof ClassConstFetch
                && $expr->getArgs()[1]->value->class instanceof Name
                    ? $expr->getArgs()[1]->value->class
                    : throw new Refusal('a subtree search for something other than a node class', $line));

            $kinds = Vocabulary::SEARCHABLE[$searched]
                ?? throw new Refusal("no searchable node kind mapped for {$searched}", $line);

            $within = $this->subtreeArgument($expr->getArgs()[0]->value, $line);
            $found = 'Support::findKind($context, ' . $within . ", ['" . implode("', '", $kinds) . "'])";
            $first = $this->memberName($expr->name, $expr->getStartLine()) === 'findFirstInstanceOf';

            $descriptor = [
                'rust' => self::PHP_ONLY,
                'kind' => $first ? 'found-node' : 'found-nodes',
                'php' => $first ? '(' . $found . '[0] ?? null)' : $found,
            ];

            // What was searched for is what was found, so each node knows its own kind and can be navigated like
            // the hook's own. A search naming several kinds has no single set of fields, so it navigates through
            // a group instead — only the fields every kind in it answers the same way.
            if (count($kinds) === 1) {
                $descriptor['as'] = $kinds[0];
            } elseif (isset(Vocabulary::FIELD_GROUPS[$searched])) {
                $descriptor['as'] = Vocabulary::FIELD_GROUPS[$searched];
            }

            return $descriptor;
        }

        // `$nodeFinder->findFirst(<subtree>, <closure>)` — a subtree search whose filter is a closure.
        // Recognised as a question rather than translated as a closure: the filter's own narrowing guard says
        // which kind to search for and its comparison says which name, and any other closure shape is
        // refused by name below. `NoConstructorOverrideRule` asks it of a constructor body — "is there a
        // `parent::__construct()` anywhere in here".
        if ($expr instanceof MethodCall
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['findFirst', 'find'], true)
            && count($expr->getArgs()) === 2
        ) {
            $finder = $this->resolve($expr->var, $line);
            if ($finder['kind'] !== 'node-finder') {
                throw new Refusal("findFirst() on a {$finder['kind']} rather than on a node finder", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('a subtree search, which only the PHP target carries', $line);
            }

            return $this->searchFilteredByAClosure(
                $expr->getArgs()[1]->value,
                $this->subtreeArgument($expr->getArgs()[0]->value, $line),
                $line,
                $this->memberName($expr->name, $expr->getStartLine()) === 'find',
            );
        }

        // `getDocComment()` on a declaration. Mago hands comments back as file-level trivia, so the helper both
        // finds the right one and reads its text — which means the descriptor is already the text, and
        // `->getText()` on it is the identity.
        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getDocComment') {
            $base = $this->resolve($expr->var, $line);
            if (Transpiler::$target !== 'php') {
                throw new Refusal('getDocComment(), which only the PHP target carries', $line);
            }

            // `const-decl` is the constant *declaration* a class-like body gives a rule, alongside the
            // property declaration already here. Both are members whose docblock is the trivia in front of
            // them, which is the only thing the helper looks at — verified by running the emitted plugin over
            // a documented constant rather than by arguing from the shape.
            if (! in_array($base['kind'], ['method-decl', 'maybe-method-decl', 'hook-node', 'property', 'const-decl'], true)) {
                throw new Refusal("getDocComment() on a {$base['kind']}", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'docblock',
                'php' => 'Support::docblockText($context, ' . $this->operand($base) . ')',
            ];
        }

        // `<a doc parser>->parseNode($x)` — the parsed docblock of `$x`. A parsed docblock and its text stand
        // for the same thing here: the only questions a rule asks of one are which tags it carries, and those
        // are answered from the text. The parser itself cannot be inlined — its own dependencies are PHPStan's
        // `PhpDocParser` and `Lexer` — so the *question* is mapped rather than the collaborator.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'parseNode'
            && count($expr->getArgs()) === 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a parsed docblock, which only the PHP target carries', $line);
            }

            $of = $this->resolve($expr->getArgs()[0]->value, $line);
            if (! in_array($of['kind'], ['hook-node', 'method-decl', 'maybe-method-decl', 'property'], true)) {
                throw new Refusal("a docblock parsed off a {$of['kind']}", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'docblock',
                'php' => 'Support::docblockText($context, ' . $this->operand($this->asDeclarationPart($of)) . ')',
            ];
        }

        // `getTagsByName('@tag')` on a parsed docblock — the tags it carries under that name. A rule only ever
        // asks whether there are any, so the descriptor is that list and emptiness is the question.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getTagsByName'
            && count($expr->getArgs()) === 1
        ) {
            $base = $this->resolve($expr->var, $line);
            if ($base['kind'] === 'docblock') {
                $tag = $this->stringLiteral($expr->getArgs()[0]->value, $line);

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'docblock-tags',
                    'php' => 'Support::docblockTags(' . $this->operand($base) . ', ' . $this->context->backend->bytes($tag) . ')',
                ];
            }
        }

        // `getText()` on a docblock is the docblock, since the descriptor is already its text.
        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getText') {
            $base = $this->resolve($expr->var, $line);
            if ($base['kind'] === 'docblock') {
                return ['rust' => $base['rust'], 'kind' => 'bytes', 'php' => $this->operand($base)];
            }
        }

        // `getAttrGroups()` on a declaration — the `#[..]` groups written on it.
        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getAttrGroups') {
            $base = $this->resolve($expr->var, $line);
            if (Transpiler::$target !== 'php') {
                throw new Refusal('getAttrGroups(), which only the PHP target carries', $line);
            }

            if (! in_array($base['kind'], ['method-decl', 'maybe-method-decl', 'hook-node', 'property'], true)) {
                throw new Refusal("getAttrGroups() on a {$base['kind']}", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'attr-groups',
                'php' => 'Support::attributeGroups(' . $this->operand($base) . ')',
            ];
        }

        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getParts') {
            return $this->qualifiedNameParts($expr, $line);
        }

        // `$matches[1]` on a bound match — the group the pattern captured. Re-runs the pattern rather than
        // holding the array, which is what letting the descriptor carry the two halves buys: there is no
        // match array in the emitted plugin for a later read to depend on. Only an int or a string offset,
        // because those are the two a pattern can give a rule a name for.
        if ($expr instanceof ArrayDimFetch && $expr->dim instanceof Expr) {
            $of = $this->resolve($expr->var, $line);
            if ($of['kind'] === 'regex-match') {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'php' => 'Support::captured(' . ($of['patternPhp'] ?? '') . ', ' . ($of['subjectPhp'] ?? '')
                        . ', ' . $this->groupOffset($expr->dim, $line) . ')',
                ];
            }
        }

        // `Strings::after($subject, $needle, -1)` — what follows the needle's *last* occurrence. Only that
        // spelling: the third argument counts occurrences, and `1` would be "after the first", a different
        // question this does not answer under the same name.
        if ($expr instanceof StaticCall
            && $expr->class instanceof Name
            && $expr->class->getLast() === 'Strings'
            && $this->memberName($expr->name, $expr->getStartLine()) === 'after'
            && count($expr->getArgs()) === 3
            && $this->isNegativeOne($expr->getArgs()[2]->value)
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a last-occurrence split, which only the PHP target carries', $line);
            }

            $subject = $this->resolve($expr->getArgs()[0]->value, $line);
            if (! in_array($subject['kind'], ['bytes', 'class-name', 'resolved-name', 'message'], true)) {
                throw new Refusal("Strings::after() of a {$subject['kind']}", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::afterLast(' . $this->operand($subject) . ', '
                    . $this->bytesValue($expr->getArgs()[1]->value, $line) . ')',
            ];
        }

        // `$this->standard->prettyPrintExpr($expr)` — php-parser's printer, asked for an expression's source.
        // Matched on an injected printer rather than on the method name alone, and on `prettyPrintExpr` only:
        // php-parser's `prettyPrint()` takes an *array of statements*, so reading its argument as one node
        // would be a different question under the same name. The kind check below would refuse an array
        // today, which is why this was a hazard rather than a defect — the name list was still wider than
        // anything it can answer for.
        // A rule reaching it is comparing two expressions as text, and Mago hands the *written* text back
        // through the same span the node carries, so the question maps even though the printer does not.
        //
        // The two are not the same string in general, and the difference is stated rather than smoothed:
        // php-parser normalises, so `set( Foo::class )` and `class(Foo::class)` print alike where their
        // source text differs. A pair written differently but printing the same is therefore *missed*, which
        // is the under-reporting direction; a pair written the same — the duplication these rules exist to
        // catch — compares equal in both engines, and the text goes into the message identically.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'prettyPrintExpr'
            && $expr->var instanceof PropertyFetch
            && count($expr->getArgs()) === 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a printed expression, which only the PHP target carries', $line);
            }

            $printed = $this->resolve($expr->getArgs()[0]->value, $line);
            if (! in_array($printed['kind'], ['expr', 'argument', 'name-expr', 'found-node'], true)) {
                throw new Refusal("prettyPrintExpr() of a {$printed['kind']}", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::textOf(' . $this->operand($printed) . ')',
            ];
        }

        // `$this->reflectionProvider->getFunction($node->name, $scope)` — the function a call names, as the
        // codebase knows it. The service itself has no injectable equivalent, but this one question does:
        // `Support::functionName()` was written for it and says so, resolving a namespaced call the way PHP
        // does. What comes back is the *name*, because that is the only thing the rules reaching here read
        // off the reflection, and null where PHPStan throws.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getFunction'
            && $expr->var instanceof PropertyFetch
            && $this->identifierName($expr->var->name) === 'reflectionProvider'
            && count($expr->getArgs()) >= 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a function reflection, which only the PHP target carries', $line);
            }

            // The *node*, not its text: how PHP resolves a call depends on how it was written and on what the
            // file declares, and {@see Runtime\Names::calledFunctionName()} needs both. A descriptor that has
            // already been reduced to a string has lost one of them, so only the node position is accepted.
            $named = $this->resolve($expr->getArgs()[0]->value, $line);
            if ($named['kind'] !== 'name-expr') {
                throw new Refusal("getFunction() of a {$named['kind']} rather than of a written name", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'function-reflection',
                'php' => 'Support::calledFunctionName($context, ' . $this->operand($named) . ')',
            ];
        }

        // `->getName()` on one. The descriptor already holds the resolved name, so this is the identity.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getName'
            && $expr->getArgs() === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if ($of['kind'] === 'function-reflection') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => $this->operand($of)];
            }
        }

        // `$this->phpVersion->getVersionId()` — the analysed PHP version, converted to PHPStan's encoding.
        // The conversion is the whole point: {@see Runtime\Versions} has the two packings side by side, and
        // the rules reaching here compare against thresholds written in PHPStan's.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getVersionId'
            && $expr->var instanceof PropertyFetch
            && $this->identifierName($expr->var->name) === 'phpVersion'
            && $expr->getArgs() === []
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('the analysed PHP version, which only the PHP target carries', $line);
            }

            return ['rust' => self::PHP_ONLY, 'kind' => 'number', 'php' => 'Support::phpstanVersionId($context)'];
        }

        // `getMethods()` on the class-like under analysis — the methods written in its body, which is what a
        // rule looping them and reporting per method asks for.
        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getMethods') {
            $base = $this->resolve($expr->var, $line);
            if ($base['kind'] !== 'hook-node') {
                throw new Refusal("getMethods() on a {$base['kind']} rather than on the class-like", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('getMethods(), which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'method-members',
                'php' => 'Support::classMethods($context, $node)',
            ];
        }

        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getProperties') {
            $base = $this->resolve($expr->var, $line);
            if ($base['kind'] !== 'hook-node') {
                throw new Refusal('getProperties() on something other than the class-like', $line);
            }

            return [
                'rust' => 'support::class_properties(node)',
                'kind' => 'property-members',
                'php' => 'Support::classProperties($context, $node)',
            ];
        }

        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'getArgs') {
            // Asked of the hook's own node, or of a node a rule found: the arguments are the same thing either way,
            // and only the second needs saying which node.
            $of = $this->resolve($expr->var, $line);
            $path = $of['kind'] === 'hook-node'
                ? $this->argListPath($line)
                : $this->argListPath($line, $of);

            $args = ['rust' => $path, 'kind' => 'args'];
            if (Transpiler::$target === 'php') {
                $args['php'] = $path;
            }

            return $args;
        }

        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'toString') {
            return $this->resolve($expr->var, $line);
        }

        // `toLowerString()` is `toString()` plus a fold, which rules use so a comparison ignores how a name was
        // written — `TRUE` and `true` are the same constant.
        if ($expr instanceof MethodCall && $this->memberName($expr->name, $expr->getStartLine()) === 'toLowerString') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('toLowerString(), which only the PHP target carries', $line);
            }

            $subject = $this->resolve($expr->var, $line);

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::lowerBytes(' . $this->operand($subject) . ')',
            ];
        }

        // A string built at analysis time rather than known at transpile time. A configured namespace is
        // normalised before it is compared — `rtrim($namespace, '\\') . '\\'` — and the value only exists once
        // the plugin is running, so the trim and the concatenation are emitted rather than folded.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && in_array($expr->name->toString(), ['rtrim', 'ltrim', 'trim'], true)
            && count($expr->getArgs()) === 2
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal($expr->name->toString() . '() of an analysis-time value, which only the PHP target carries', $line);
            }

            $subject = $this->resolve($expr->getArgs()[0]->value, $line);
            if (! in_array($subject['kind'], ['bytes', 'class-name', 'config-bytes', 'resolved-name'], true)) {
                throw new Refusal($expr->name->toString() . "() of a {$subject['kind']}", $line);
            }

            $characters = $this->stringOperand($expr->getArgs()[1]->value, $line);
            $built = $expr->name->toString() . '(' . $this->operand($subject) . ', ' . $characters . ')';

            return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => $built];
        }

        if ($expr instanceof Concat) {
            // Two literals still fold, so emitted output stays what it was before this branch existed.
            try {
                $folded = $this->rawStringLiteral($expr, $line);

                return ['rust' => $this->context->backend->bytes($folded), 'kind' => 'bytes', 'php' => $this->context->backend->bytes($folded)];
            } catch (Refusal) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a string built at analysis time, which only the PHP target carries', $line);
                }
            }

            $built = $this->stringOperand($expr->left, $line) . ' . ' . $this->stringOperand($expr->right, $line);

            return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => '(' . $built . ')'];
        }

        // The attribute PHPStan marks a synthetic nullsafe dispatch with, which Mago has no equivalent of —
        // see the `NullsafeMethodCall` entry in {@see Vocabulary::HOOKS}. Never set, so never true.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getAttribute'
            && count($expr->getArgs()) === 1
            && $this->rawStringLiteral($expr->getArgs()[0]->value, $line) === 'virtualNullsafeMethodCall'
        ) {
            return ['rust' => 'false', 'kind' => 'never', 'php' => 'false'];
        }

        // `implode('", "', $values)` — a computed list joined into a message. The glue has to be written out:
        // a computed separator would put a value the plugin cannot see into the text a reader compares.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'implode'
            && count($expr->getArgs()) === 2
        ) {
            $glue = $expr->getArgs()[0]->value;
            $of = $this->resolve($expr->getArgs()[1]->value, $line);
            if ($glue instanceof String_ && (isset(Vocabulary::ITERABLES[$of['kind']]) || $of['kind'] === 'list')) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a joined list, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'php' => 'implode(' . $this->context->backend->bytes($glue->value) . ', ' . $this->operand($of) . ')',
                ];
            }
        }

        // `array_values(array_unique($names))` closing a helper that collected names. Both are re-shapings of the
        // list, and both are kept rather than dropped: a rule that only tests membership would not notice
        // either, but reasoning about which consumer a producer has is exactly the step that gets a port wrong.
        // PHP has both functions, so the honest translation is to emit them.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && in_array($expr->name->toString(), ['array_values', 'array_unique'], true)
            && count($expr->getArgs()) === 1
        ) {
            $subject = $this->resolve($expr->getArgs()[0]->value, $line);
            if (! isset(Vocabulary::ITERABLES[$subject['kind']]) && $subject['kind'] !== 'list') {
                throw new Refusal("{$expr->name->toString()}() over a {$subject['kind']}", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal("{$expr->name->toString()}(), which only the PHP target carries", $line);
            }

            // What the list holds is unchanged by re-shaping it, and it decides whether a later comparison
            // against one of its items folds case.
            return [
                'rust' => self::PHP_ONLY,
                'kind' => $subject['kind'],
                'php' => $expr->name->toString() . '(' . $this->operand($subject) . ')',
            ] + (isset($subject['as']) ? ['as' => $subject['as']] : []);
        }

        // count(<args>) as a value rather than as one side of a comparison, which {@see equality()} handles.
        // `count($args) - 1` is how a rule names the last argument's position.
        if ($expr instanceof FuncCall && $expr->name instanceof Name && $expr->name->toString() === 'count') {
            $subject = $this->resolve($expr->getArgs()[0]->value, $line);
            if ($subject['kind'] !== 'args') {
                // Not an argument list, so it is one of the plain lists this vocabulary produces, whose length is
                // just its length.
                $counted = $this->countable($expr, $line);

                return ['rust' => self::PHP_ONLY, 'kind' => 'int', 'php' => $counted];
            }

            $counted = $this->context->backend->call('arg_count', [$this->operand($subject)]);

            return ['rust' => $counted, 'kind' => 'int', 'php' => $counted];
        }

        // `count($args) - 1` and `count($found) + 1`: a count offset by a fixed amount, which is how a rule names
        // a position or reports a total that includes the node it started from.
        if ($expr instanceof Minus || $expr instanceof Plus) {
            $counted = $this->resolve($expr->left, $line);
            // `number` alongside `int`, because a position read out of a fixed table is one:
            // `$argumentPosition + 1` turns a zero-based index into the parameter number the message names.
            // Both kinds render as a PHP integer expression, so the arithmetic is the same either way.
            if (! in_array($counted['kind'], ['int', 'number'], true)) {
                throw new Refusal("arithmetic on a {$counted['kind']} rather than on a count", $line);
            }

            $value = $this->operand($counted)
                . ($expr instanceof Minus ? ' - ' : ' + ')
                . $this->intLiteral($expr->right, $line);

            return ['rust' => $value, 'kind' => 'int', 'php' => $value];
        }

        if ($expr instanceof PropertyFetch) {
            $property = $this->memberName($expr->name, $expr->getStartLine());
            $key = $this->exprKey($expr);

            $own = $this->resolveOwnProperty($expr, $property, $key, $line);
            if ($own !== null) {
                return $own;
            }

            // A narrowing binding for this exact path takes precedence.
            $baseKey = $this->exprKey($expr->var);
            if (isset($this->context->refinements[$baseKey][$property])) {
                $refined = $this->context->refinements[$baseKey][$property];
                [$rust, $kind] = $refined;
                if (isset($refined[2])) {
                    return ['rust' => $rust, 'kind' => $kind, 'key' => $key, 'php' => $refined[2]];
                }

                return ['rust' => $rust, 'kind' => $kind, 'key' => $key];
            }

            $base = $this->resolve($expr->var, $line);
            if (isset($base['fields'][$property])) {
                [$rust, $kind] = $base['fields'][$property];

                return ['rust' => $rust, 'kind' => $kind, 'key' => $key];
            }

            // Keyed on what the node *is*, not on what the hook fired for. A descriptor carries `as` when its
            // node kind is known from where it came — every node a subtree search found is of the kind that was
            // searched for — and the hook's own node is the kind the hook targets.
            $navigating = $base['kind'] === 'hook-node'
                ? $this->context->nodeKind
                : ($base['as'] ?? $this->context->narrowedKinds[$baseKey] ?? null);
            if ($navigating !== null && isset(Vocabulary::FIELDS[$navigating][$property])) {
                $field = Vocabulary::FIELDS[$navigating][$property];
                $descriptor = ['rust' => $field[0], 'kind' => $field[1], 'key' => $key];

                // A `Class.extends` has no PHP spelling, and refuses on that target when it is used.
                if (count($field) === 3) {
                    $descriptor['php'] = str_replace('{base}', $this->operand($base), $field[2]);
                }

                return $descriptor;
            }

            // `->value` on a plain expression is php-parser's `String_->value`, the quoted string's contents.
            // Null-tolerant for the same reason as `->name` below, and guarded the same way: the rule's own
            // `instanceof String_` is what makes sure this is only asked of a string.
            if ($base['kind'] === 'expr' && $property === 'value' && Transpiler::$target === 'php') {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'key' => $key,
                    'php' => 'Support::literalStringValue($context, ' . $this->operand($base) . ')',
                ];
            }

            // `->name` on a plain expression is php-parser's `ConstFetch->name`. Null-tolerant on purpose:
            // reading the name of something that is not a constant name has no answer, and the rule's own
            // `instanceof ConstFetch` guard is what makes sure it never asks.
            if ($base['kind'] === 'expr' && $property === 'name' && Transpiler::$target === 'php') {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'key' => $key,
                    'php' => 'Support::constantNameText(' . $this->operand($base) . ')',
                    // The node the name was read *off*, carried so a later question about the name can be
                    // answered about its owner. `$variable->name instanceof Expr` is that question: php-parser
                    // types a variable's name as `string|Expr` and the test asks whether it is computed, which
                    // in Mago is the owner's node kind rather than anything about the string. The `of`
                    // convention is already used this way for constant-string reads.
                    'of' => $this->operand($base),
                ];
            }

            // `->value` on an array element is the element itself. Probed: the `ArrayElement` category node
            // and the `ValueArrayElement` beneath it carry the same text and the same inferred type, so there
            // is nothing to navigate to.
            if ($base['kind'] === 'array-element' && $property === 'value') {
                return ['rust' => $base['rust'], 'kind' => 'expr', 'key' => $key, 'php' => $this->operand($base)];
            }

            if ($base['kind'] === 'arg' && $property === 'value') {
                // `->value` on an argument is the argument itself once bound, since the binding already
                // unwrapped it, so the rendering carries over unchanged.
                $value = ['rust' => $base['rust'], 'kind' => 'expr', 'key' => $key];
                if (isset($base['php'])) {
                    $value['php'] = $base['php'];
                }

                return $value;
            }

            if (isset(Vocabulary::KIND_FIELDS[$base['kind']][$property])) {
                [$template, $kind] = Vocabulary::KIND_FIELDS[$base['kind']][$property];
                $descriptor = ['rust' => str_replace('{base}', $base['rust'], $template), 'kind' => $kind, 'key' => $key];
                if (isset($base['php'])) {
                    // Read directly rather than through a fallback: every entry carries a PHP navigation, and
                    // reading it as if it might not means a future entry that omits one fails silently on the
                    // PHP target instead of being caught where it is written.
                    $descriptor['php'] = str_replace('{base}', $base['php'], Vocabulary::KIND_FIELDS[$base['kind']][$property][2]);
                }

                return $descriptor;
            }

            if ($base['kind'] === 'hint-option' && $property === 'types') {
                $parts = ['rust' => "support::hint_parts({$base['rust']})", 'kind' => 'hint-parts', 'key' => $key];
                if (isset($base['php'])) {
                    $parts['php'] = $this->context->backend->call('hint_parts', [$base['php']]);
                }

                return $parts;
            }

            if ($base['kind'] === 'const-item' && $property === 'name') {
                return [
                    'rust' => "support::constant_item_name({$base['rust']})",
                    'kind' => 'bytes',
                    'key' => $key,
                    'php' => $this->context->backend->call('constant_item_name', [$this->operand($base)]),
                ];
            }

            if ($base['kind'] === 'expr' && $property === 'name') {
                // The name of an as-yet-unnarrowed expression; only comparisons can use this.
                return ['rust' => $base['rust'], 'kind' => 'expr', 'key' => $key];
            }

            // `$node->name->name` on a Name node is its text, the same thing `->toString()` yields. Both
            // spellings appear in real rules, so both resolve to the name itself rather than a new kind.
            $declared = $this->resolvePropertyDeclaration($base, $property, $key, $line);
            if ($declared !== null) {
                return $declared;
            }

            if (in_array($base['kind'], ['name-expr', 'name-selector', 'local-name'], true) && $property === 'name') {
                return $base + ['key' => $key];
            }

            // `$tag->value` on a PHPDoc tag node. The port already holds the value as a string, so the
            // navigation is the identity — and the cast the rules write around it, `(string) $tag->value`,
            // is the identity too, the same way it is on every other path here. `bytes` rather than a kind
            // of its own, because from here on it is a string like any other: compared, split on `::`, and
            // asked of the codebase.
            if ($base['kind'] === 'doc-tag' && $property === 'value') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'key' => $key, 'php' => $this->operand($base)];
            }

            if (Transpiler::$survey) {
                $this->assume("a mapping for ->{$property} on a {$base['kind']}");

                return ['rust' => "node.{$property}", 'kind' => 'expr', 'key' => $key];
            }

            throw new Refusal("no mapping for ->{$property} on a {$base['kind']}", $line);
        }

        // `getName()` on a class handle is the name the handle already is.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getName'
            && $expr->args === []
        ) {
            $subject = $this->resolve($expr->var, $line);
            if ($subject['kind'] === 'named-class') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'class-name', 'php' => $this->operand($subject)];
            }

            if ($subject['kind'] === 'parameter') {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'bytes',
                    'php' => $this->parameterQuestion('parameter_name', $subject, $line),
                ];
            }
        }

        $looked = $this->resolveMethodLookup($expr, $line);
        if ($looked !== null) {
            return $looked;
        }

        // `getConstructor()` and `getMethod($name, $scope)` on a class handle. Mago has no reflection object,
        // and every question a rule asks of one — a parameter's name, whether it is variadic, which class
        // declares it — takes the class and the method name, so the handle is that pair.
        if ($expr instanceof MethodCall
            // `getNativeMethod()` alongside them: the handle it produces is the same pair of names, and what
            // separates the two lookups is whether a mixin can answer — which is a question about the
            // *predicate* beside it, not about the handle. {@see Runtime\Reflect::nativeMethodExists()}.
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['getConstructor', 'getMethod', 'getNativeMethod'], true)
        ) {
            $subject = $this->resolve($expr->var, $line);
            // A class name a loop bound stands for the class, exactly as a reflection handle does.
            if ($subject['kind'] === 'class-name') {
                $subject['kind'] = 'named-class';
            }

            // The declaration the hook fired for, asked about its own methods. The handle is a class name and a
            // method name, so the enclosing class supplies the first exactly as a written name would.
            if ($subject['kind'] === 'class-reflection' && Transpiler::$target === 'php') {
                $subject = [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'named-class',
                    'php' => 'Support::enclosingClassName($context, $node)',
                ];
            }

            if ($subject['kind'] === 'named-class') {
                $asked = $this->memberName($expr->name, $expr->getStartLine());
                $named = $asked === 'getConstructor'
                    ? $this->context->backend->bytes('__construct')
                    : $this->operand($this->methodNameArgument($expr->getArgs(), $asked, $line));

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'method-handle',
                    'php' => self::PHP_ONLY,
                    'classPhp' => $this->operand($subject),
                    'methodPhp' => $named,
                ];
            }
        }

        // `$type->getMethod($name, $scope)`  a handle on the method a *receiver type* resolves to, which is
        // the shape the two `DynamicCallOnStaticMethods*` rules use. The class comes from the type's sole
        // named object, so a union receiver answers null and the reads below answer nothing rather than
        // picking a member: PHPStan asks the narrowed type, and the narrowing already rejected a union it
        // could not reduce.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getMethod'
            && count($expr->getArgs()) === 2
        ) {
            $subject = $this->resolve($expr->var, $line);
            if (in_array($subject['kind'], ['type', 'type-without-null'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a method handle from a receiver type, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'method-handle',
                    'php' => self::PHP_ONLY,
                    'classPhp' => 'Support::soleObjectClass(' . $this->operand($subject) . ')',
                    'methodPhp' => $this->operand($this->methodNameArgument($expr->getArgs(), 'getMethod', $line)),
                ];
            }
        }

        // $reflectionProvider->getClass($className) — a handle on a class named at analysis time. Mago has no
        // reflection object to stand in for one, and needs none: every question a rule asks of it takes the
        // class name, so the handle *is* the name.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getClass'
            && count($expr->getArgs()) === 1
            && $this->serviceArgument($expr->var, $line) === 'reflectionProvider'
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('getClass(), which only the PHP target carries', $line);
            }

            $named = $this->resolve($expr->getArgs()[0]->value, $line);
            if (! in_array($named['kind'], ['resolved-name', 'class-name', 'bytes'], true)) {
                throw new Refusal("getClass() of a {$named['kind']} rather than of a class name", $line);
            }

            return ['rust' => self::PHP_ONLY, 'kind' => 'named-class', 'php' => $this->operand($named)];
        }

        // $scope->resolveName($node->class) — the written name with the file's imports and namespace applied
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'resolveName'
            && $expr->var instanceof Variable
            && $expr->var->name === 'scope'
            && count($expr->getArgs()) === 1
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('resolveName(), which only the PHP target carries', $line);
            }

            $written = $this->resolve($expr->getArgs()[0]->value, $line);
            if ($written['kind'] !== 'name-expr') {
                throw new Refusal('resolveName() over something other than a written name', $line);
            }

            return [
                'rust' => $this->unreachable('resolveName() is refused before this on the Rust targets'),
                'kind' => 'resolved-name',
                'php' => 'Support::resolvedName($context, ' . $this->operand($written) . ')',
            ];
        }

        return null;
    }

    /**
     * The descriptor for a PHP expression, carrying whatever an earlier `instanceof` established about it.
     *
     * Split from {@see resolveDescriptor()} so the stamp happens once. `as` says what node kind the
     * descriptor *is*, and the consumers that read it — the field navigation and the argument-list path —
     * ask the descriptor rather than the map, so a narrowing recorded by
     * {@see rememberNarrowedKind()} has to arrive on the descriptor to reach them.
     *
     * A descriptor that already knows its own kind keeps it: a node a subtree search returned is of the kind
     * that was searched for, which is a stronger fact than a test the rule wrote.
     *
     * @return Descriptor
     */
    private function resolve(Expr $expr, int $line): array
    {
        $descriptor = $this->resolveDescriptor($expr, $line);
        $narrowed = $this->context->narrowedKinds[$descriptor['key'] ?? ''] ?? null;

        return $narrowed !== null && ($descriptor['as'] ?? null) === null
            ? $descriptor + ['as' => $narrowed]
            : $descriptor;
    }

    /**
     * The descriptor for a PHP expression: how to say it in the target, and what kind of thing it is.
     *
     * `rust` and `php` are the same expression rendered for each target. A descriptor with no `php` key
     * has no navigation recipe yet, and {@see operand} refuses rather than guessing.
     *
     * @return Descriptor
     */
    /**
     * `->getNativeReflection()` on a class reflection, which is the identity for what a rule asks through it.
     *
     * PHPStan's hatch to the native `ReflectionClass`. For the questions the corpus asks past that hop —
     * `isInterface()`, `isAnonymous()`, `getName()` — the two objects answer the same thing, so the
     * descriptor passes through unchanged and the hop emits nothing.
     *
     * It removes no refusal, it moves one: a question the native object answers and the reflection does not
     * still refuses, one call later and under its own name, which is where a reader can act on it.
     * `RequireParentConstructCallRule` refused on the hop and now refuses 25 lines further in.
     *
     * @return Descriptor|null
     */
    private function nativeReflectionHop(Expr $expr, int $line): ?array
    {
        if (! $expr instanceof MethodCall
            || $this->memberName($expr->name, $expr->getStartLine()) !== 'getNativeReflection'
            || $expr->getArgs() !== []
        ) {
            return null;
        }

        $inner = $this->resolve($expr->var, $line);

        return $inner['kind'] === 'class-reflection' ? $inner : null;
    }

    /**
     * The descriptor for a PHP expression: how to say it in the target, and what kind of thing it is.
     *
     * `rust` and `php` are the same expression rendered for each target. A descriptor with no `php` key
     * has no navigation recipe yet, and {@see operand} refuses rather than guessing.
     *
     * @return Descriptor
     */
    private function resolveDescriptor(Expr $expr, int $line): array
    {
        if ($expr instanceof Variable && is_string($expr->name)) {
            // Locals first, then the hook's node. A helper is free to call its parameter `$node` —
            // `hasRouteAnnotationOrAttribute(ClassLike|ClassMethod $node)` does — and answering the hook's node
            // for it read the wrong subtree while looking perfectly reasonable in the emitted file.
            if (isset($this->context->listAccumulators[$expr->name])) {
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'list',
                    'php' => '$' . $expr->name,
                    'as' => $this->context->listItemKinds[$expr->name] ?? '',
                ];
            }

            if (isset($this->context->locals[$expr->name])) {
                return $this->context->locals[$expr->name];
            }

            if ($expr->name === 'node') {
                return ['rust' => 'node', 'kind' => 'hook-node', 'key' => '$node', 'php' => '$node'];
            }

            throw new Refusal("unknown local \${$expr->name}", $line);
        }

        $namespace = $this->resolveScopeNamespace($expr, $line);
        if ($namespace !== null) {
            return $namespace;
        }

        if ($expr instanceof MethodCall
            // `getNodes()` on the file node is the same handle: it hands back the file's statements, and a
            // search from the `Program` node covers exactly those, since the root itself is never a match for
            // anything a rule looks for in them.
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['getOriginalNode', 'getNodes'], true)
            && $expr->var instanceof Variable
            && $expr->var->name === 'node'
        ) {
            return ['rust' => 'node', 'kind' => 'hook-node', 'key' => '$node', 'php' => '$node'];
        }

        // `$scope->getMethodReflection(<a type>, <a name>)` — whether any class the type names has that
        // method. Reduced to the only thing the rule asking it reads, which is whether the answer is null:
        // the helper hands the *name* back rather than a bool, so the `!== null` at the call site stays the
        // test the original wrote instead of a negation this had to invent.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getMethodReflection'
            && $expr->var instanceof Variable
            && is_string($expr->var->name)
            && ($expr->var->name === 'scope'
                || ($this->context->locals[$expr->var->name]['kind'] ?? null) === 'scope')
            && count($expr->getArgs()) === 2
        ) {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a method lookup on a type, which only the PHP target carries', $line);
            }

            $type = $this->resolve($expr->getArgs()[0]->value, $line);
            $method = $this->resolve($expr->getArgs()[1]->value, $line);

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->context->backend->call('method_on_type', [
                    '$context',
                    $this->operand($type),
                    $this->operand($method),
                ]),
            ];
        }

        // `$node->getRightScope()` on a virtual boolean node — the scope after the left operand has been
        // evaluated and assumed truthy, which is what `BooleanAndHandler` constructs it with. Bound to the
        // *ordinary* scope, and that is a measured equivalence rather than a simplification: PHPStan stores
        // every expression result before emitting the virtual node, so `getType()` on the right operand
        // answers the type computed at its own position either way. Probed on both scopes in one rule over
        // three right operands — including a method call on a nullable receiver, where a pre-left scope has no
        // business answering — and the two agree on every one, with the handler's own comment saying why.
        //
        // Bound rather than mapped, because the whole use of the scope in this rule's path reduces to the type
        // of that one expression: `passesAsBoolean()` asks `getType()` and `findTypeToCheck()`, and the second
        // applies level flags held on the helper rather than on the scope.
        //
        // Bound: three shapes in one file. A right operand containing an assignment, a `yield`, or a side
        // effect on the left-narrowed variable was not measured.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getRightScope'
            && $expr->var instanceof Variable
            && $expr->var->name === 'node'
        ) {
            return ['rust' => 'context', 'kind' => 'scope', 'php' => '$context'];
        }

        // `getOperatorSigil()` on one of PHPStan's virtual boolean nodes — the operator as written, which the
        // rule interpolates into its message. Read from the source rather than canonicalised, because
        // `$a and $b` reports `and` and the message is compared character for character.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getOperatorSigil'
        ) {
            $of = $this->resolve($expr->var, $line);
            if ($of['kind'] !== 'hook-node') {
                throw new Refusal("getOperatorSigil() of a {$of['kind']}", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('an operator sigil, which only the PHP target carries', $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->context->backend->call('operator_sigil', ['$context', $this->operand($of)]),
            ];
        }

        // `$node->getName()`, `$node->getVar()` and `$node->getClass()` on one of PHPStan's virtual call
        // nodes. `MethodCallableNode` carries the same children an ordinary call does and exposes them
        // through getters where a `MethodCall` has properties, so the reading is the field table's under the
        // name the property would have had. Rewritten into that fetch rather than duplicated, so a field row
        // added for one shape is available to the other without a second table.
        if ($expr instanceof MethodCall
            && $expr->var instanceof Variable
            && $expr->var->name === 'node'
            && isset(self::VIRTUAL_NODE_GETTERS[$this->memberName($expr->name, $expr->getStartLine())])
            && isset(Vocabulary::FIELDS[$this->context->nodeKind][self::VIRTUAL_NODE_GETTERS[$this->memberName($expr->name, $expr->getStartLine())]])
        ) {
            $field = self::VIRTUAL_NODE_GETTERS[$this->memberName($expr->name, $expr->getStartLine())];

            return $this->resolve(new PropertyFetch($expr->var, new Identifier($field)), $line);
        }

        if ($expr instanceof MethodCall
            // `getFileDescription()` is the same path for our purposes: PHPStan uses it for messages, and a
            // rule that tests it against a suffix is asking about the file either way.
            && in_array($this->memberName($expr->name, $expr->getStartLine()), ['getFile', 'getFileDescription'], true)
            && $expr->var instanceof Variable
            && $expr->var->name === 'scope'
        ) {
            return ['rust' => 'context', 'kind' => 'file', 'php' => '$context'];
        }

        // Reflection, inferred types and the handles they produce — a block of its own so `resolve()` stays a
        // dispatch rather than growing a second one inside it.
        $reflected = $this->resolveReflection($expr, $line);
        if ($reflected !== null) {
            return $reflected;
        }

        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getClassReflection'
            && $expr->var instanceof Variable
            && in_array($expr->var->name, ['scope', 'node'], true)
        ) {
            return ['rust' => 'context', 'kind' => 'class-reflection'];
        }

        // PHPStan's argument normalisation, which on a positional call does nothing at all.
        // `ArgumentsNormalizer::reorderArgs()` returns `array_values($callArgs)` before it reads the
        // parameter list — phar `:214`, against `getParameters()` first touched at `:218` — so the acceptor
        // `selectFromArgs()` builds is never consulted unless an argument is named. The selector is a handle
        // nothing renders and the normaliser answers the call itself; the one shape where the normaliser has
        // work to do is refused at the guard the rule writes next.
        // {@see Runtime\Arguments::hasNamedArgument()} carries the measured bound.
        if ($expr instanceof StaticCall && $expr->class instanceof Name) {
            $helperClass = $this->resolveClassName($expr->class);
            $called = $this->memberName($expr->name, $line);
            if ($helperClass === 'PHPStan\\Reflection\\ParametersAcceptorSelector' && $called === 'selectFromArgs') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'acceptor', 'php' => 'node'];
            }

            if ($helperClass === 'PHPStan\\Analyser\\ArgumentsNormalizer' && $called === 'reorderFuncArguments') {
                return ['rust' => self::PHP_ONLY, 'kind' => 'normalised-call', 'php' => 'node'];
            }
        }

        // `$classReflection->getResolvedPhpDoc()` — a handle nothing renders, consumed only by a call that
        // asks it for a tag. PHPStan's version *resolves*, merging what a class inherits; the plugin reads
        // the declaration's own docblock through `Support::docblockText()`, and the two answer the same
        // question for an arbitrary tag because such a tag is reported only where it is written. Measured,
        // not assumed — {@see \Sandermuller\PhpstanToMago\Tests\Unit\AnnotationTagsAreNotInheritedTest}
        // holds the rows and fails if an upstream release starts resolving them.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getResolvedPhpDoc'
            && $this->resolve($expr->var, $line)['kind'] === 'class-reflection'
        ) {
            return ['rust' => self::PHP_ONLY, 'kind' => 'docblock', 'php' => 'node'];
        }

        $native = $this->nativeReflectionHop($expr, $line);
        if ($native !== null) {
            return $native;
        }

        // $node->get(SomeCollector::class)
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'get'
            && $expr->var instanceof Variable
            && $expr->var->name === 'node'
            && count($expr->getArgs()) === 1
        ) {
            $collector = $this->rawStringLiteral($expr->getArgs()[0]->value, $line);
            $short = substr($collector, (int) strrpos('\\' . $collector, '\\'));

            return ['rust' => "support::collected(\"{$short}\")", 'kind' => 'collected', 'collector' => $short];
        }

        // `$name->getLast()` — the last segment of a written name, which is what a rule comparing a function
        // name case-insensitively against `request` asks for: `\Acme\request` and `request` both answer
        // `request`.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $expr->getStartLine()) === 'getLast'
            && $expr->args === []
        ) {
            $of = $this->resolve($expr->var, $line);
            if (in_array($of['kind'], ['name-expr', 'name-selector', 'local-name', 'bytes', 'class-name'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('a name\u{2019}s last segment, which only the PHP target carries', $line);
                }

                $text = in_array($of['kind'], ['bytes', 'class-name'], true)
                    ? $this->operand($of)
                    : $this->context->backend->call('text_of', [$this->operand($of)]);

                return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => $this->context->backend->call('last_name_segment', [$text])];
            }
        }

        // `array_map(static fn (string $n) => strtolower($n), <a name list>)` -- a name list folded to lower
        // case before a membership test. Rendered as a call rather than dropped as redundant: a
        // `class-names` list already compares case-insensitively ({@see holdsMetadataNames()} says why), so
        // the fold *is* an identity for a comparison, and that is a fact about the consumer rather than about
        // the fold. A list that reached a message instead would print differently.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'array_map'
            && count($expr->getArgs()) === 2
        ) {
            $folded = $this->caseFoldedNameList($expr->getArgs(), $line);
            if ($folded !== null) {
                return $folded;
            }
        }

        // `array_filter(<a name list>, fn ($n) => $n !== A::class && $n !== B::class)` — the list without the
        // names the closure rules out. Only that shape: a filter whose body is anything but a conjunction of
        // `!==` comparisons against literals on the closure's own parameter is a different question, and
        // answering it here would be inventing one.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'array_filter'
            && count($expr->getArgs()) === 2
        ) {
            $without = $this->namesWithoutTheExcluded($expr->getArgs(), $line);
            if ($without !== null) {
                return $without;
            }
        }

        // `strtolower($x)` / `strtoupper($x)` as a *value*. Already in the pure set for a constructor
        // derivation; this is the same function reached at analysis time, where a rule folds a name's case
        // before looking it up in a table.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && in_array($expr->name->toString(), ['strtolower', 'strtoupper'], true)
            && count($expr->getArgs()) === 1
        ) {
            $of = $this->resolve($expr->getArgs()[0]->value, $line);
            // `resolved-name` is a string like the two beside it -- `$scope->resolveName()` answers the name a
            // relative one denotes, which is what a rule folds before looking it up in a list of parents.
            if (! in_array($of['kind'], ['bytes', 'class-name', 'resolved-name', 'name-selector', 'local-name', 'name-expr'], true)) {
                throw new Refusal("{$expr->name->toString()}() of a {$of['kind']}", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('a case fold as a value, which only the PHP target carries', $line);
            }

            $text = in_array($of['kind'], ['name-selector', 'local-name', 'name-expr'], true)
                ? $this->context->backend->call('text_of', [$this->operand($of)])
                : $this->operand($of);

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->context->backend->call($expr->name->toString() === 'strtolower' ? 'lower_bytes' : 'upper_bytes', [$text]),
            ];
        }

        // `dirname($scope->getFile())` — the directory the analysed file sits in, which a rule building an
        // absolute path from a relative one needs. Only of the file: `dirname()` of anything else is a value
        // this has no rendering for.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'dirname'
            && count($expr->getArgs()) === 1
        ) {
            $of = $this->resolve($expr->getArgs()[0]->value, $line);
            if ($of['kind'] !== 'file') {
                throw new Refusal("dirname() of a {$of['kind']} rather than of the analysed file", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('the analysed file’s directory, which only the PHP target carries', $line);
            }

            return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => 'Support::fileDirectory($context)'];
        }

        // `basename($scope->getFile(), '.php')` — the analysed file's own name, which two config rules
        // compare against something the file declares about itself. Only of the file, and only with a
        // literal suffix or none: `basename()` of a computed path is a value this has no rendering for, the
        // same boundary `dirname()` above draws.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'basename'
            && count($expr->getArgs()) <= 2
            && $expr->getArgs() !== []
        ) {
            $of = $this->resolve($expr->getArgs()[0]->value, $line);
            if ($of['kind'] !== 'file') {
                throw new Refusal("basename() of a {$of['kind']} rather than of the analysed file", $line);
            }

            if (Transpiler::$target !== 'php') {
                throw new Refusal('the analysed file’s name, which only the PHP target carries', $line);
            }

            $suffix = '';
            if (isset($expr->getArgs()[1])) {
                $suffix = $this->bytesValue($expr->getArgs()[1]->value, $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::fileBaseName($context' . ($suffix === '' ? '' : ', ' . $suffix) . ')',
            ];
        }

        // `$array->items[0]` — an element by position. Null when the literal has fewer, which is what the
        // rule's own `instanceof ArrayItem` guard then tests.
        // `$this->table[$key]` or `self::TABLE[$key]` where the table is fixed at transpile time. Reached
        // from the assignment path as well as from the arithmetic one, because a rule that reads a position
        // out of such a table binds it to a local first: `$argumentPosition =
        // $this->functionArguments[$functionName];`.
        $mapped = $this->constantMapValue($expr, $line);
        if ($mapped !== null) {
            return $mapped;
        }

        if ($expr instanceof ArrayDimFetch && $expr->dim instanceof Int_) {
            $list = $this->resolve($expr->var, $line);
            if ($list['kind'] === 'array-items') {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('an array element by position, which only the PHP target carries', $line);
                }

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'array-element',
                    'php' => '(' . $this->operand($list) . '[' . $expr->dim->value . '] ?? null)',
                ];
            }
        }

        // `$matches['name']` — the group's value, or null when the match did not catch it.
        if ($expr instanceof ArrayDimFetch
            && $expr->var instanceof Variable
            && is_string($expr->var->name)
            && ($this->context->locals[$expr->var->name]['kind'] ?? null) === 'captures'
            && $expr->dim instanceof Expr
        ) {
            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => $this->capturedGroup(
                    $this->context->locals[$expr->var->name],
                    $this->stringLiteral($expr->dim, $line),
                    $line,
                ),
            ];
        }

        // <args>[<a computed index>] — a literal index is folded into a binding earlier; this is the case
        // where the position itself is computed, which `$args[$lastIndex]` is.
        if ($expr instanceof ArrayDimFetch && $expr->dim instanceof Expr) {
            $list = $this->resolve($expr->var, $line);
            $index = $this->resolve($expr->dim, $line);
            // `number` alongside `int` for the same reason the arithmetic above accepts it: a position read
            // out of a fixed table is an index, and `$node->getArgs()[$argumentPosition]` is how a rule
            // reaches the argument it was told to check.
            if ($list['kind'] === 'args' && in_array($index['kind'], ['int', 'number'], true)) {
                if (Transpiler::$target !== 'php') {
                    throw new Refusal('an argument read at a computed index, which only the PHP target carries', $line);
                }

                // Wrapped rather than unwrapped, because a rule asks how the argument was *written* — named,
                // spread — before it asks what it holds. `->value` unwraps it from there.
                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'argument',
                    'php' => 'Support::argumentAt(' . $this->operand($list) . ', ' . $this->operand($index) . ')',
                ];
            }
        }

        // A configuration getter with a literal default: `return $this->parameters['k'] ?? [];`. Answering
        // with the left alone is exact rather than lenient, and only because of where the default comes from:
        // the emitted plugin carries the package's own declared value for that parameter as a constructor
        // default, so the fallback has nothing left to fire on. {@see ConfigurationObject} states the same
        // reasoning for the aggregate path, which reached this shape first.
        //
        // Restricted to a configured read, because for anything else the fallback is load-bearing and
        // dropping it would answer a different question. The refusal names what the left turned out to be, so
        // the next shape to reach here says so instead of reading as a missing table row.
        if ($expr instanceof MethodCall) {
            $computed = $this->resolveCollaboratorCall($expr, $line);
            if ($computed !== null) {
                return $computed;
            }

            // Reached from here as well as from the predicate path: a threshold rule reads its limit inside a
            // comparison, which resolves operands rather than building a condition.
            $configured = $this->resolveValueObjectGetter($expr, $this->memberName($expr->name, $line), $line);
            if ($configured !== null) {
                return $configured;
            }
        }

        if ($expr instanceof Coalesce && $this->isLiteralDefault($expr->right)) {
            return $this->resolveConfiguredDefault($expr, $line);
        }

        // `$type->describe(VerbosityLevel::typeOnly())` — the rendering 27 rule classes interpolate into a
        // message. Rendered from the atomics rather than from `Type::__toString()`, and the difference is
        // measured rather than argued: over 243822 types at the positions those rules read from, 9.38 % come
        // out differently — a generic without its parameters, an intersection collapsed to its first member,
        // a nullable scalar reversed. {@see Describe} carries the counts and the fallback.
        //
        // Only `typeOnly()`. `value()` prints literals the shorter form collapses, and one rule asks for it;
        // refused by the verbosity it named rather than translated into the wrong one.
        if ($expr instanceof MethodCall && $this->memberName($expr->name, $line) === 'describe') {
            if (Transpiler::$target !== 'php') {
                throw new Refusal('a rendered type, which only the PHP target carries', $line);
            }

            $verbosity = $this->verbosityLevel($expr);
            if ($verbosity !== 'typeOnly') {
                throw new Refusal("describe(VerbosityLevel::{$verbosity}()), where only typeOnly() is rendered", $line);
            }

            $of = $this->resolve($expr->var, $line);
            if (! in_array($of['kind'], ['type', 'type-without-null'], true)) {
                throw new Refusal("describe() of a {$of['kind']} rather than of a type", $line);
            }

            return [
                'rust' => self::PHP_ONLY,
                'kind' => 'bytes',
                'php' => 'Support::describeType(' . $this->operand($of) . ')',
            ];
        }

        // An integer literal. Not a path to anything, which is why it had none — but the shapes that reach
        // here hand one to something that indexes: `$node->getArgs()[0]->value` inside `$scope->getType(..)`
        // is the whole of what ten census entries name, and the branch that reads an argument at a computed
        // index was already written and waiting for a subject of kind `int`.
        //
        // A literal index elsewhere is folded into a binding by the statement path, so this only reaches
        // positions where the index is read as a value rather than bound.
        if ($expr instanceof Int_) {
            return ['rust' => (string) $expr->value, 'kind' => 'int', 'php' => (string) $expr->value];
        }

        // A class constant whose value is a string literal this transpiler can read — `SymfonyClass::
        // ROUTE_ATTRIBUTE` and the like, where a package keeps the names it matches on in one holder class.
        // `resolveClassConstant()` already finds them for a message or a comparison; the only thing missing
        // was a value position, which is where a mapped collaborator's arguments are resolved. Last, so no
        // shape that already had a reading loses it, and still a refusal when the constant is not a literal.
        if ($expr instanceof ClassConstFetch) {
            $literal = $this->resolveClassConstant($expr, $line);

            return ['rust' => self::PHP_ONLY, 'kind' => 'bytes', 'php' => $this->context->backend->bytes($literal)];
        }

        // A call the vocabulary does not answer may be standing on a configured value the *package* never
        // supplies, and then the accessor's name is the shallower of two answers.
        // `ForbiddenFuncCallRule` reads
        // `$this->requiredWithMessageFormatter->normalizeConfig($this->forbiddenFunctions)`, where the
        // argument is a parameter the package's auto-included neon never wires: a permanent answer about the
        // package, against a to-do about this transpiler.
        //
        // Only that argument, and only those three property sets. Resolving *every* argument was written
        // first and made three other rules worse — a `$scope` argument answers "unknown local $scope", which
        // names this transpiler's state rather than any obstacle, and a string literal answers with its node
        // kind. The deeper refusal is not automatically the better one, so the set it may come from is named
        // rather than trusted.
        // `(string) <a path>` — the cast is the identity here, as it already is on the assignment path and
        // inside `stringValue()`. `PreferAutowireAttributeOverConfigParamRule` writes
        // `str_contains((string) $reflection->getFileName(), '/vendor/')`, where the cast only silences a
        // nullable return: the helper answers false for null, which is what `(string) null` then
        // `str_contains('', ..)` answers too, so the two agree without the cast being rendered.
        if ($expr instanceof Expr\Cast\String_) {
            return $this->resolve($expr->expr, $line);
        }

        if ($expr instanceof MethodCall || $expr instanceof StaticCall) {
            foreach ($expr->getArgs() as $argument) {
                if ($this->readsAnUnsuppliedProperty($argument->value)) {
                    $this->resolve($argument->value, $line);
                }
            }
        }

        // `$type->generalize(GeneralizePrecision::lessSpecific())` — widening a literal to its general type,
        // which on mago's side has already happened. **Measured on six casts, three of them over literals:**
        // `(int) 5` reports its type as `int` and not `5`, `(string) 'already'` as `string`, `(bool) true` as
        // `bool`. PHPStan's `getType()` answers the literal there and needs the widening; mago never produces
        // one in this position, so the call is the identity rather than a capability this port is missing.
        //
        // Only `lessSpecific()`, and the other precisions refuse -- the same shape
        // {@see describeType()} uses for verbosity, and for the same reason: a precision nobody measured
        // would fold to the identity here and be wrong somewhere nothing in the corpus reaches.
        if ($expr instanceof MethodCall
            && $this->memberName($expr->name, $line) === 'generalize'
            && $this->generalizesLessSpecifically($expr, $line)
        ) {
            $of = $this->resolve($expr->var, $line);
            if ($of['kind'] === 'type') {
                return $of;
            }
        }

        // `array_shift(<a tag list>)` — the first value written for that tag, or null. The original takes the
        // head of a list it has; the port asks the question directly, so no list is built for a shift to
        // mutate. Only a tag list: shifting anything else would be shifting something nobody has established
        // is a list.
        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $expr->name->toString() === 'array_shift'
        ) {
            $shifted = $expr->getArgs()[0] ?? null;
            $subject = $shifted instanceof Arg ? $this->resolve($shifted->value, $line) : ['kind' => ''];
            if ($subject['kind'] === 'doc-tags' && is_string($subject['tag'] ?? null)) {
                $this->context->runtimeHelpers['DocblockTags'] = true;

                return [
                    'rust' => self::PHP_ONLY,
                    'kind' => 'doc-tag',
                    'php' => 'DocblockTags::first($context, $node, ' . var_export($subject['tag'], true) . ')',
                ];
            }
        }

        // `$tag->value` — a PHPDoc tag node's value, which is the string the port already holds. The cast the
        // rules write around it, `(string) $tag->value`, is the identity on this path the same way it is on
        // the assignment one.
        if ($expr instanceof PropertyFetch
            && $this->memberName($expr->name, $line) === 'value'
            && ($subject = $this->resolve($expr->var, $line))['kind'] === 'doc-tag'
        ) {
            return $subject;
        }

        // `<cond> ? 'a' : 'b'` — one value picked by a condition. Last, because a ternary is also how several
        // narrower shapes are written and each of those has its own reading above; this is the general form.
        // `BooleanInBooleanAndRule` writes it to choose between the identifiers `booleanAnd` and
        // `logicalAnd`, which PHPStan tells apart by node class and mago by the operator written.
        if ($expr instanceof Ternary) {
            $chosen = $this->chosenValue($expr, $line);
            if ($chosen !== null) {
                return $chosen;
            }
        }

        throw new Refusal('access path outside the vocabulary: ' . $this->describe($expr), $line);
    }

    /**
     * A configured read behind a `??` default, or a refusal naming what the left turned out to be.
     *
     * @return Descriptor
     */
    private function resolveConfiguredDefault(Coalesce $expr, int $line): array
    {
        $left = $this->resolve($expr->left, $line);
        if (str_starts_with($left['kind'], 'config-')) {
            return $left;
        }

        throw new Refusal(
            "a `??` default over a {$left['kind']}, where only a configured value carries its own default",
            $line,
        );
    }

    /**
     * Whether an expression is the empty literal standing in for "nothing configured".
     *
     * Only `[]`, because that is the only literal default the two packages carrying this shape actually
     * write — the other four getters in them fall back to a *second parameter*, which
     * {@see ConfigurationObject} handles as an alias. A wider set would be generality nothing asked for, and
     * a fallback that computes something is a second answer the getter can give: dropping it would make the
     * port always give the first.
     */
    private function isLiteralDefault(Expr $expr): bool
    {
        return $expr instanceof Array_ && $expr->items === [];
    }

    private function stringLiteral(Node $expr, int $line): string
    {
        if ($expr instanceof String_) {
            return addcslashes($expr->value, '"\\');
        }

        if ($expr instanceof ClassConstFetch) {
            return addcslashes($this->resolveClassConstant($expr, $line), '"\\');
        }

        // A helper's parameter that the call site bound to a literal. `isMethodName($node->name, 'class')`
        // compares against `$name`, and the value is known here — the same table {@see rawStringLiteral()}
        // already reads. Only that table: a variable holding anything the plugin computes is not a literal
        // and still refuses, which is the difference between knowing a value and hoping for one.
        if ($expr instanceof Variable && is_string($expr->name) && isset($this->context->literals[$expr->name])) {
            return addcslashes($this->context->literals[$expr->name], '"\\');
        }

        throw new Refusal('expected a string literal', $line);
    }

    /** Like a string literal, but escaped for a Rust byte string holding a class name. */
    private function classLiteral(Node $expr, int $line): string
    {
        return str_replace('\\', '\\\\', $this->rawStringLiteral($expr, $line));
    }

    private function rawStringLiteral(Node $expr, int $line): string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof ClassConstFetch) {
            return $this->resolveClassConstant($expr, $line);
        }

        // A literal built at transpile time from other literals. `ChecksNamespace` writes its prefix as
        // `rtrim($namespace, '\\') . '\\'`, where `$namespace` is a literal the caller bound, and folding
        // that is what lets the prefix be compared at all. Only these three trims and concatenation, and only
        // over things that are already literals — anything else stays a refusal.
        if ($expr instanceof Concat) {
            return $this->rawStringLiteral($expr->left, $line) . $this->rawStringLiteral($expr->right, $line);
        }

        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && in_array($expr->name->toString(), ['trim', 'rtrim', 'ltrim'], true)
            && count($expr->getArgs()) === 2
        ) {
            $subject = $this->rawStringLiteral($expr->getArgs()[0]->value, $line);
            $characters = $this->rawStringLiteral($expr->getArgs()[1]->value, $line);

            return match ($expr->name->toString()) {
                'trim' => trim($subject, $characters),
                'ltrim' => ltrim($subject, $characters),
                default => rtrim($subject, $characters),
            };
        }

        if ($expr instanceof Variable && is_string($expr->name) && isset($this->context->literals[$expr->name])) {
            return $this->context->literals[$expr->name];
        }

        $returned = $this->literalReturnedBy($expr);
        if ($returned !== null) {
            return $returned;
        }

        $formatted = $this->constantSprintf($expr, $line);
        if ($formatted !== null) {
            return $formatted;
        }

        throw new Refusal('expected a string literal', $line);
    }

    /**
     * A `sprintf()` whose format and every argument are literals, folded at transpile time.
     *
     * `->identifier(sprintf('%s.nonNumeric', $this->getIdentifier()))` is the shape: an abstract rule builds
     * the identifier its four subclasses report under, and each of them supplies the one word. The
     * identifier has to be a literal — it is what a reader checks the port against — so the fold happens
     * here or the rule is refused.
     *
     * Only all-`%s` formats with exactly as many arguments as placeholders. A width, a precision or a
     * positional argument would need this to reproduce `sprintf`'s own parsing, and every one of those is
     * still a refusal.
     */
    private function constantSprintf(Node $expr, int $line): ?string
    {
        if (! $expr instanceof FuncCall || ! $expr->name instanceof Name || $expr->name->toString() !== 'sprintf') {
            return null;
        }

        $arguments = $expr->getArgs();
        if ($arguments === []) {
            return null;
        }

        $format = $this->rawStringLiteral($arguments[0]->value, $line);
        $values = [];
        foreach (array_slice($arguments, 1) as $argument) {
            $values[] = $this->rawStringLiteral($argument->value, $line);
        }

        return substr_count($format, '%') === count($values) && substr_count($format, '%s') === count($values)
            ? vsprintf($format, $values)
            : null;
    }

    /**
     * The literal a `$this->m()` call returns, where that is the whole of the method.
     *
     * How an abstract rule lets each subclass fill in one word of a message it builds for all of them:
     * `sprintf('Only numeric types are allowed in %s, %s given.', $this->describeOperation(), ..)`, with
     * `return 'pre-increment';` in each of the four rules that extend it. The identifier is the same shape
     * one line down, which is why both literal readers ask this.
     *
     * Resolved through {@see declaringOf()}, so the *concrete* class answers: an abstract declaration is
     * skipped by {@see Hierarchy::declaring()} and the rule's own override is what is found. A method with
     * anything else in it answers null, and the caller refuses as it did before.
     */
    private function literalReturnedBy(Node $expr): ?string
    {
        if (! $expr instanceof MethodCall || ! $this->isThis($expr->var) || $expr->getArgs() !== []) {
            return null;
        }

        $declaring = $this->declaringOf($this->memberName($expr->name, $expr->getStartLine()));
        if ($declaring === null) {
            return null;
        }

        $method = $this->memberName($expr->name, $expr->getStartLine());
        foreach ($declaring['class']->getMethods() as $candidate) {
            if ($candidate->name->toString() !== $method) {
                continue;
            }

            $statements = $candidate->stmts ?? [];

            return count($statements) === 1
                && $statements[0] instanceof Return_
                && $statements[0]->expr instanceof String_
                    ? $statements[0]->expr->value
                    : null;
        }

        return null;
    }

    /**
     * Whether an expression reads a constructor property the package supplies no value for.
     *
     * The three sets a property read refuses from: wired to a container parameter the package does not
     * declare, computed in the constructor from something outside the pure set, or not wired at all. Each is
     * a fact about the package rather than a gap in this transpiler, which is what makes it worth surfacing
     * over the accessor that was reaching for it.
     *
     * `conflicting` is deliberately not a fourth, and that was measured rather than reasoned. Adding it
     * changed no refusal in the corpus, because a property two neons disagree about is in `unwired` as well:
     * `SeeAnnotationToTestRule`'s `requiredSeeTypes` is in both, so the test was dead the moment it was
     * written. {@see resolveOwnProperty()} then reads `conflicting` before `unwired`, which is what makes the
     * message name the disagreement rather than the absence.
     *
     * Asked of the property sets rather than of the refusal's text, so a reworded message cannot silently
     * stop matching.
     */
    private function readsAnUnsuppliedProperty(Expr $expr): bool
    {
        if (! $expr instanceof PropertyFetch || ! $this->isThis($expr->var)) {
            return false;
        }

        $property = $this->memberName($expr->name, $expr->getStartLine());

        return isset($this->context->unresolvedParameters[$property])
            || isset($this->context->derived[$property])
            || isset($this->context->unwired[$property]);
    }

    private function intLiteral(Node $expr, int $line): int
    {
        if ($expr instanceof Int_) {
            return $expr->value;
        }

        // A threshold a rule names rather than spells: `self::MAX_NESTED_FOREACHES`. Known at transpile time, so
        // it folds to the number, which is what the rule compares against.
        if ($expr instanceof ClassConstFetch
            && $expr->class instanceof Name
            && in_array($expr->class->toString(), ['self', 'static'], true)
        ) {
            $name = $this->memberName($expr->name, $line);
            if (isset($this->context->intConstants[$name])) {
                return $this->context->intConstants[$name];
            }
        }

        throw new Refusal('expected an integer literal', $line);
    }

    /** `Foo::class` -> the FQCN; `Foo::BAR` -> the constant's literal value, read from source. */
    private function resolveClassConstant(ClassConstFetch $expr, int $line): string
    {
        if (! $expr->class instanceof Name) {
            throw new Refusal('dynamic class constant', $line);
        }

        $alias = $expr->class->getFirst();
        $written = $expr->class->toString();
        $fqcn = $this->context->useMap[$alias] ?? $written;

        // An unimported `Foo::class` in a namespaced file is `<namespace>\Foo`, and PHP resolves it that way
        // whether or not the rule wrote an import. Taking the short name instead emits a comparison against a
        // name no ancestor has, so the rule loads, runs and matches nothing — the failure mode that looks like
        // coverage. Only for a name that is neither imported nor already qualified.
        // Asked of the import map rather than by comparing the two strings. A root-namespace import maps an
        // alias to itself -- `use Attribute;` gives `Attribute => Attribute` -- so the value comparison read
        // it as unimported and prefixed the rule's own namespace, emitting
        // `Symplify\PHPStanRules\Rules\Attribute` for PHP's own `Attribute`. The rule then loaded, ran and
        // matched nothing, which is the failure this branch exists to prevent, produced by the branch itself.
        if (! isset($this->context->useMap[$alias])
            && $this->context->ruleNamespace !== null
            && ! $expr->class instanceof FullyQualified
            && ! str_contains($written, '\\')
            && ! in_array($written, ['self', 'static', 'parent'], true)
        ) {
            $fqcn = $this->context->ruleNamespace . '\\' . $written;
        }

        $constant = $this->memberName($expr->name, $expr->getStartLine());

        if ($constant === 'class') {
            return $fqcn;
        }

        // The rule's own constants first: they are already parsed, and `self::` cannot be found by
        // searching the vendor tree for a file named after the class.
        if (in_array($expr->class->toString(), ['self', 'static'], true)) {
            if (isset($this->context->constants[$constant])) {
                return $this->context->constants[$constant];
            }

            throw new Refusal("self::{$constant} is not a string constant of this rule", $line);
        }

        $short = substr($fqcn, (int) strrpos('\\' . $fqcn, '\\'));
        foreach ($this->context->index->paths($short, $this->file) as $path) {
            $source = (string) file_get_contents($path);
            if (preg_match('/const\s+(?:string\s+)?' . preg_quote($constant, '/') . '\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $match) === 1) {
                // The capture is source text, so it still carries whatever the author escaped. PHP's single
                // quotes undo exactly two sequences, and a class name is where it shows: `'A\\B'` and `'A\B'`
                // are the same value, and returning the first as written emitted a name with a doubled
                // separator — which resolves to nothing and makes the rule silent rather than wrong.
                return str_replace(['\\\\', "\\'"], ['\\', "'"], $match[1]);
            }
        }

        throw new Refusal("could not resolve {$alias}::{$constant}", $line);
    }

    /**
     * Hook kinds whose receiver does *not* arrive under `ReceiverType`.
     *
     * The shortcut above is right for an ordinary call and wrong for a first-class callable: probed on
     * `$o->run(...)` and `$o->$n(...)`, `$context->receiverType` is null there with the requirement declared,
     * while `Support::expressionType()` on the same child answers the receiver's class. Taking the shortcut
     * anyway rendered the message as the description of nothing, which is a plugin that reports on the right
     * line and tells the reader the wrong type.
     *
     * The two unary kinds are here for the same reason and were measured the same way, in
     * `internal/probe-unary-receiver-type.php`: `++$count` and `$count--` carry a null `receiverType` with
     * the requirement declared, and `expressionType()` on the operand answers `int`. They reach the shortcut
     * at all because php-parser calls a unary operand `->var`, the same name it gives a call's receiver — so
     * the match is on a name rather than on a receiver, and the list is what says so.
     *
     * @var list<string>
     */
    private const array KINDS_WITHOUT_A_RECEIVER_TYPE = ['MethodPartialApplication', 'UnaryPrefix', 'UnaryPostfix'];

    /**
     * The field a virtual node's getter stands for.
     *
     * PHPStan's `MethodCallableNode` and `StaticMethodCallableNode` hold what an ordinary call holds and hand
     * it back through getters rather than properties. The names are the only difference, so they are a
     * mapping rather than a second reading.
     *
     * @var array<string, string>
     */
    private const array VIRTUAL_NODE_GETTERS = [
        'getName' => 'name',
        'getVar' => 'var',
        'getClass' => 'class',
    ];

    /** Node kinds that carry an argument list. */
    private const array ARGUMENT_LIST_KINDS = ['MethodCall', 'FunctionCall', 'StaticMethodCall', 'NullSafeMethodCall', 'Instantiation'];

    /** Hook kinds that are a class-like declaration, where the node under analysis is always named. */
    private const array CLASS_LIKE_HOOK_KINDS = ['Class', 'Interface', 'Trait', 'Enum'];

    /**
     * The Mago node kind each php-parser class-like declaration stands for.
     *
     * The values are `NodeKind`'s own, read from the enum: `Class_` is spelled `Class` there because `::class`
     * would otherwise yield the class-name string, and the other three are declared bare.
     *
     * @var array<class-string, string>
     */
    private const array DECLARATION_KINDS = [
        Class_::class => 'Class',
        Interface_::class => 'Interface',
        Trait_::class => 'Trait',
        Enum_::class => 'Enum',
    ];

    /**
     * Hook kinds whose scope always carries a class reflection, so `=== null` on one cannot hold.
     *
     * A class-like hook fires on the class itself; a `Method` hook fires on a class member, which by
     * definition has one. `Function`, `Closure` and `ArrowFunction` are absent because those genuinely may sit
     * outside a class, and folding the check there would drop a guard the rule needs.
     */
    private const array HOOK_KINDS_ALWAYS_IN_A_CLASS = ['Class', 'Interface', 'Trait', 'Enum', 'Method', 'AnonymousClass'];

    /** Node predicates only the PHP runtime carries; the Rust backends have no counterpart. */
    /**
     * Descriptor kinds whose reading answers null where PHPStan's equivalent throws.
     *
     * What {@see bindsThroughACatch()} is allowed to rewrite a `catch` into a null guard for, and which
     * exceptions that rewrite may consume. One entry so far, and it earns its place by measurement rather
     * than by looking safe: `Support::calledFunctionName()` returns null for a name the codebase does not
     * know, which is the `FunctionNotFoundException` the rules reaching this shape catch. `Throwable` and
     * `Exception` are listed because a rule catching either also catches that one.
     */
    private const array NULL_ON_LOOKUP_FAILURE = [
        'function-reflection' => ['FunctionNotFoundException', 'Throwable', 'Exception'],
    ];

    private const array PHP_ONLY_PREDICATES = ['is_concatenation',
        'is_dir_constant', 'is_literal_string', 'is_class_constant_declaration', 'is_property_declaration',
        'is_instanceof', 'is_expression_statement',
    ];

    /**
     * Statement kinds that leave the hook, which is why an inlined predicate cannot hoist one.
     *
     * {@see refuseAHoistedExit()} names them rather than testing the rendered text, so a backend free to
     * spell `return` differently cannot make the check pass by accident.
     */
    private const array EXITING_STATEMENTS = ['guard', 'bail', 'bind-arg', 'bind-adapter'];

    /** Node predicates that answer from the node's kind, and so have to look it up. */
    private const array CONTEXT_PREDICATES = [
        'is_concatenation', 'is_literal_string', 'is_instanceof', 'is_expression_statement',
        // The four operator spellings. Each reads the operator child's text, which needs the source, and
        // omitting them here emitted `Support::isBooleanAndOperator($node)` against a two-parameter
        // signature -- a plugin that parses, loads, and fatals on the first `&&` it sees. Nothing before
        // execution catches an arity mismatch, which is why the emitted file was read rather than counted.
        'is_boolean_and_operator', 'is_logical_and_operator', 'is_boolean_or_operator', 'is_logical_or_operator',
    ];

    /**
     * Descriptor kinds an `instanceof` test narrows, so later field reads navigate the tested kind.
     *
     * An `expr` is the general case. A `class-member` is the mixed one: the list a class-like body gives holds
     * methods, constants, properties and trait uses, and a rule walking it asks each what it is before
     * reading anything off it — so the test is the only thing that says which fields the member has.
     */
    private const array NARROWABLE_KINDS = ['expr', 'class-member'];
}
