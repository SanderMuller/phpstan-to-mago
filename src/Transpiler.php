<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Finally_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PHPStan\Collectors\Collector;
use PHPStan\Collectors\CollectorWithPaths;
use Sandermuller\PhpstanToMago\Runtime\TypeCoverage;

/**
 * @phpstan-type Descriptor array{rust: string, kind: string, local?: bool, key?: string, php?: string, of?: string, tag?: string, fields?: array<string, array{0: string, 1: string, 2?: string}>, collector?: string, service?: string, classPhp?: string, methodPhp?: string, indexPhp?: string, listPhp?: string, patternPhp?: string, subjectPhp?: string, reason?: string, as?: string, record?: array<string, array{rust: string, kind: string, php?: string, reason?: string, as?: string, local?: bool}>}
 * @phpstan-type Declaration array{class: ClassLike, uses: array<string, string>, namespace: string|null}
 * @phpstan-type RecordField array{rust: string, kind: string, php?: string, reason?: string, as?: string, local?: bool}
 * @phpstan-type RecordFields array<string, array{rust: string, kind: string, php?: string, reason?: string, as?: string, local?: bool}>
 */
final class Transpiler
{
    /** Survey mode: keep walking past gaps that are not about the body, to find the body gaps. */
    public static bool $survey = false;

    /**
     * Collect *every* obstacle a rule's body meets, rather than stopping at the first.
     *
     * The census records what stops a rule first, and sizing work from that is wrong by construction. It
     * has been wrong three times: the type renderer looked like one customer where 27 rules need it, a
     * five-rule family looked like one missing navigation where it needs that *and* the renderer, and a
     * whole corpus looked absent because the package that would have read it refused for an unrelated
     * reason. A first blocker says what to fix next; it never says what a fix is worth.
     *
     * Statement by statement, because that is the granularity a refusal can be resumed from: a statement
     * that refuses is skipped, the statements it encloses are read in its place, and the next one is
     * translated. Obstacles inside one *expression* still stop at the first, because an expression has no
     * position to resume from, so the list is a *lower bound* on what a rule needs and says so.
     *
     * Survey mode only, and never during emission: skipping a statement is exactly the approximation the
     * generator refuses to make.
     *
     * Off by default: it changes what a survey *reports*, because a rule whose statements are stepped over
     * translates to the end and looks emitted. A caller asking for needs asks for the list, not the verdict.
     */
    public static bool $collectNeeds = false;

    /** @var list<string> every obstacle this rule's body met, in the order it met them */
    private array $needs = [];

    /**
     * How many statements the survey stepped over, which is the size of what it could not look inside.
     *
     * Distinct from the number of needs, and the distinction is the whole point. Needs are deduplicated and
     * an obstacle inside a single *expression* has no position to resume from, so a statement that refuses
     * contributes one label and hides the rest of its own expression -- and every helper only that statement
     * would have entered. `SlowMigrationDdlRule` is the case that forced this: three consecutive statements
     * refuse, the list shows two labels after dedup, and its four collaborators are never reached. Two labels
     * on one of the largest rules in the corpus reads as nearly done.
     */
    private int $steppedOver = 0;

    /** Which tier to emit for: 'analyzer' (a plugin) or 'linter' (a lint rule). */
    public static string $target = 'php';

    /**
     * Whether to emit a rule whose numbers do not yet agree with the original.
     *
     * Off by default, and nothing is withheld today: the parameter aggregate is emitted with a stated bound
     * instead — see {@see Vocabulary::ACCEPTED_DIVERGENCE}. The flag stays because it is what a *new*
     * aggregate is exercised and measured behind, without the default being a rule that reports 95 % where the
     * original reports 49 %. {@see Vocabulary::unverifiedAggregate()} is the table it reads.
     *
     * A rule-level counterpart existed briefly, for `CombinedMethodCallRule` reporting 33 findings on a real
     * project that the original did not. It is gone because the disagreement is: 26 were a real defect
     * (`Support::declaringClassName()` reading a flattened `usedTraits` list) and 7 were the consumer's own
     * phpstan-ignore comments, which the differential now accounts for separately.
     */
    public static bool $allowUnverified = false;

    /**
     * Where to read the good and bad examples a linter rule embeds in its metadata.
     *
     * Used by the linter target only. It used to be a path relative to this file, which meant a
     * sibling directory that ships with nothing: the examples came out empty and said so nowhere.
     */
    public static ?string $examplesDir = null;

    /**
     * The project this run was pointed at with `--from-config`, or null for a run over paths.
     *
     * A rule the shipping package registers nowhere has no neon to read its wiring from, and refuses on the
     * first constructor parameter it cannot answer. A consumer that wants such a rule registers *and*
     * configures it in their own config, so under `--from-config` the values exist — in the container that
     * already told this run which rules to carry across.
     *
     * Only for that case. Where the package wires a rule, {@see PackageConfiguration} stays the source, so
     * a plugin generated from a package alone still carries the package's defaults and stands on its own.
     * Reading a consumer's overrides there would make two projects generate two different plugins from one
     * rule and call both the port of it.
     */
    public static ?RegisteredRules $consumerConfiguration = null;

    /**
     * The functions a constructor derivation may call and still be copied verbatim.
     *
     * Closed on purpose, and every entry is a pure array or string operation with no dependency on state
     * beyond its arguments. Adding to it is adding to what the generated plugin promises to reproduce.
     *
     * @var list<string>
     */
    private const array PURE_FUNCTIONS = [
        'array_combine', 'array_fill_keys', 'array_filter', 'array_flip', 'array_keys', 'array_map',
        'array_merge', 'array_unique', 'array_values', 'count', 'explode', 'implode', 'in_array',
        'ltrim', 'rtrim', 'sprintf', 'str_replace', 'strtolower', 'strtoupper', 'trim',
    ];

    /** One rule's translation state, which every job below reads and writes. */
    private readonly TranslationContext $context;

    /** The fourth job, which turns finished state into a file. */
    private readonly Emitter $emitter;

    /** The middle two, which are one job because they are mutually recursive. */
    private readonly Translator $translator;

    public function __construct(private readonly string $file)
    {
        $this->context = new TranslationContext(
            self::$target === 'php' ? new PhpBackend() : new RustBackend(),
            new SourceIndex(),
        );
        $this->emitter = new Emitter($this->context);
        $this->translator = new Translator($this->context, $this->emitter, $file);
    }

    /**
     * @return array{name: string, trait: string, node: string|null, kind: string, module: string, rust: string, identifier: string|null, identifiers: list<string>, arguments: array<string, mixed>, messages: list<string>} the emitted rule, plus what the caller needs to register and attribute it
     */
    /**
     * What this rule would emit, or a refusal naming what stops it.
     *
     * In survey mode two checks are deliberately relaxed so the report can say what a rule needs *in total*
     * rather than stopping at its first structural blocker: a node type with no hook is assumed to have one,
     * and a property with no field mapping is assumed to resolve. Both are useful and both were silent, and a
     * silent assumption is how a ranking goes wrong: on 143 vendored rules, 25 named a different first
     * obstacle here than an emit run does, and every one of those was a body-level gap sitting *behind* a
     * blocker the survey had walked past. Closing such a gap moves nothing.
     *
     * So the assumptions travel with the answer. A refusal raised under one says which one.
     *
     * @return array{name: string, trait: string, node: string|null, kind: string, module: string, rust: string, identifier: string|null, identifiers: list<string>, arguments: array<string, mixed>, messages: list<string>} the emitted rule, plus what the caller needs to register and attribute it
     */
    public function transpile(): array
    {
        try {
            return $this->translate();
        } catch (Refusal $refusal) {
            throw $this->context->assumed === []
                ? $refusal
                : new Refusal($refusal->getMessage() . ', assuming ' . implode(' and ', $this->context->assumed));
        }
    }

    /** @return array{name: string, trait: string, node: string|null, kind: string, module: string, rust: string, identifier: string|null, identifiers: list<string>, arguments: array<string, mixed>, messages: list<string>} */
    private function translate(): array
    {
        // Tested for rather than suppressed, and refused by name. `file_get_contents()` on a path that
        // names nothing raises a warning and returns false, and the refusal that followed said `no class
        // found` -- which names neither the file nor the reason, and sent a consumer looking at their rule
        // instead of at their `--out` argument. The warning matters on its own: an emitted plugin talks to
        // mago over a binary protocol on stdout, and a worker that printed one failed with `invalid
        // extension frame magic: 0a576172`, the first bytes of `Warning:`.
        if (! is_file($this->file)) {
            throw new Refusal('no file at ' . $this->file);
        }

        $code = (string) file_get_contents($this->file);
        $ast = SourceIndex::parse($code);
        if ($ast === null) {
            throw new Refusal('could not parse');
        }

        $this->collectUses($ast);
        $class = $this->findClass($ast);
        $className = (string) $class->name;

        $this->context->currentClass = $class;
        $this->context->ruleClass = $class;
        $this->context->ruleUses = $this->context->useMap;
        $this->context->ruleNamespace = SourceIndex::namespaceOf($ast, $className);

        $this->translator->collectConstants($class);

        $this->refuseWhatNoBodyCouldFix($class);

        if (self::$target === 'php') {
            $aggregate = AggregateRule::from($class, $this->file, PackageConfiguration::forRuleFile($this->file));
            if ($aggregate instanceof AggregateRule) {
                return $this->emitAggregate($className, $aggregate);
            }
        }

        $this->collectConfiguration($class, $this->qualified($className, $ast));
        $this->context->isCollector = $this->implementsCollector($class);
        $this->context->collectorName = $className;

        $nodeType = $this->findNodeType($class);
        if (! isset(Vocabulary::HOOKS[$nodeType])) {
            if (! self::$survey) {
                if (in_array($nodeType, self::MULTI_KIND_NODE_TYPES, true)) {
                    throw new Refusal($this->multiKindRefusal($nodeType, $class));
                }

                throw new Refusal("no hook mapping for node type $nodeType");
            }

            // Survey: assume the hook exists, to see what the body would need.
            //
            // The assumption has to travel with the answer. On 143 vendored rules, 25 reported a different
            // first obstacle here than an emit run does, and in every one of those the emit run named a
            // missing hook while the survey named something in the body *behind* it. A ranking built from
            // survey output then counts body-level gaps for rules that no body-level fix can move: closing
            // `unknown local $this` for `FetchingDeprecatedConstRule` buys nothing while `Expr_ConstFetch`
            // has no hook. So a refusal raised under the assumption says it was raised under it.
            $short = substr($nodeType, (int) strrpos('\\' . $nodeType, '\\'));

            $this->context->nodeKind = $short;
            $processNode = $this->inheritedRuleMethod($class, 'processNode');
            $this->translator->assume("a hook for {$nodeType}");
            foreach ($processNode->stmts ?? [] as $stmt) {
                $this->translateOrCollect($stmt);
            }

            return [
                'name' => $className,
                'trait' => 'SurveyHook',
                'arguments' => [],
                'node' => $short,
                'kind' => $short,
                'module' => Emitter::snake($className),
                'rust' => '',
                'identifier' => $this->context->identifier,
                'identifiers' => array_values(array_unique($this->context->identifiers)),
                'messages' => [],
            ];
        }

        $hook = Vocabulary::HOOKS[$nodeType];

        // A hook Mago answers only through the PHP SDK. Refused by name rather than registered against a
        // guessed Rust trait, which `ModuleEmitter` would turn into a crash instead of a refusal.
        if (($hook['phpOnly'] ?? false) && self::$target !== 'php') {
            throw new Refusal("a {$hook['kind']} hook, which only the PHP target carries");
        }

        $this->context->nodeKind = $hook['kind'];
        $this->context->classFrom = $hook['classFrom'] ?? 'scope';

        $this->context->nodeType = $nodeType;
        $this->context->hookKinds = $this->emitter->targetKinds($hook);
        if (count($this->context->hookKinds) < 2) {
            $this->context->hookKinds = [];
        }

        $processNode = $this->inheritedRuleMethod($class, 'processNode');
        $this->context->currentMethod = $processNode;
        $this->context->checksWhoseAnswerIsRead = $this->answersReadByTheRule($processNode);
        $this->context->checkMode = self::$target === 'php' && $this->independentChecks($processNode) >= 2;
        foreach ($processNode->stmts ?? [] as $stmt) {
            $this->translateOrCollect($stmt);
        }

        $this->refuseStatementsOutsideTheirLoop();

        $rust = match (self::$target) {
            'php' => $this->emitter->emitPhp($className, $hook),
            'linter' => $this->emitter->emitLint($className, $hook),
            default => $this->emitter->emit($className, $hook),
        };

        return [
            'name' => $className,
            'trait' => $hook['trait'],
            'node' => $hook['node'],
            'kind' => $hook['kind'],
            'module' => Emitter::snake($className),
            'rust' => $rust,
            'identifier' => $this->context->identifier,
            // Every identifier, not only the last: a harness comparing the two tools has to look for all of
            // them, or a merged rule's other checks pass by being ignored rather than by agreeing.
            'identifiers' => array_values(array_unique($this->context->identifiers)),
            // The configured values the generated plugin carries as constructor defaults, read from the
            // package's own neon. Handed back so a harness can register the *original* rule with the same
            // values: a rule whose two sides are configured differently is not a comparison.
            'arguments' => array_map(static fn (array $configured): mixed => $configured['default'], $this->context->configured),
            'messages' => array_values($this->context->constants === [] ? [] : array_filter(
                $this->context->constants,
                static fn (string $name): bool => str_contains($name, 'MESSAGE'),
                ARRAY_FILTER_USE_KEY,
            )),
        ];
    }

    /** Whether this class is a PHPStan Collector, i.e. the per-file half of a cross-file rule. */
    private function implementsCollector(Class_ $class): bool
    {
        foreach ($class->implements as $interface) {
            // `CollectorWithPaths` extends `Collector`, and a collector declaring it names only that one.
            if (in_array($this->translator->resolveClassName($interface), [Collector::class, CollectorWithPaths::class], true)) {
                return true;
            }
        }

        return false;
    }

    /** A written class name, as the FQCN the rule file's `use` list makes it mean. */

    /**
     * @param Stmt[] $ast
     */
    /**
     * The rule's fully qualified name, which is how the package's neon wires it.
     *
     * @param Stmt[] $ast
     */
    private function qualified(string $className, array $ast): string
    {
        foreach ($ast as $stmt) {
            if ($stmt instanceof Namespace_ && $stmt->name instanceof Name) {
                return $stmt->name->toString() . '\\' . $className;
            }
        }

        return $className;
    }

    /**
     * @param Stmt[] $ast
     */
    private function collectUses(array $ast): void
    {
        $this->context->useMap = [...$this->context->useMap, ...Uses::collect($ast)];
    }

    /**
     * @param Stmt[] $ast
     */
    private function findClass(array $ast): Class_
    {
        foreach ($ast as $stmt) {
            if ($stmt instanceof Namespace_) {
                foreach ($stmt->stmts as $inner) {
                    if ($inner instanceof Class_) {
                        return $inner;
                    }
                }
            }

            if ($stmt instanceof Class_) {
                return $stmt;
            }
        }

        throw new Refusal('no class found');
    }

    /**
     * Every string constant the rule declares, by name.
     *
     * Not just `ERROR_MESSAGE`: a rule may declare several and pick between them at the report site
     * (`NoMissnamedDocTagRule` has one each for methods, properties and constants), which is why the
     * message cannot be hoisted to the class level.
     */
    /**
     * The plugin for a collector-and-consumer pair: one after-analysis hook over the whole project.
     *
     * The counting lives in {@see TypeCoverage}, whose numbers were
     * brought into agreement with the original rule on a real project. This is only the shape around it: the
     * configured threshold as a constructor default, the rule's own message and code, and one finding per
     * declaration that is missing a type, anchored where the declaration is.
     *
     * @return array{name: string, trait: string, node: string|null, kind: string, module: string, rust: string, identifier: string|null, identifiers: list<string>, arguments: array<string, mixed>, messages: list<string>}
     */
    private function emitAggregate(string $className, AggregateRule $aggregate): array
    {
        $identifier = 'transpiled/' . str_replace('_', '-', Emitter::snake($className));
        $threshold = rtrim(rtrim(sprintf('%.1f', $aggregate->default), '0'), '.');
        $message = $this->context->backend->bytes($aggregate->message);
        $code = $this->context->backend->bytes($aggregate->identifier);
        $metric = $aggregate->metric;

        $template = <<<'PHP_WRAP'
        <?php

        declare(strict_types=1);

        // GENERATED by phpstan-to-mago from {CLASS}. Do not edit by hand.

        namespace Transpiled;

        use Mago\Sdk\Analyzer\AfterAnalysisContext;
        use Mago\Sdk\Analyzer\AfterAnalysisHook;
        use Mago\Sdk\Analyzer\Plugin;
        use Mago\Sdk\Analyzer\PluginDefinition;
        use Mago\Sdk\Analyzer\PluginRegistry;
        use Mago\Sdk\Reporting\Issue;
        use Mago\Sdk\Reporting\Level;
        use Sandermuller\PhpstanToMago\Runtime\TypeCoverage;

        {DIVERGENCE}final class {CLASS} implements AfterAnalysisHook, Plugin
        {
            /**
             * @param float $required PHPStan's `%{THRESHOLD_PARAMETER}%`
             */
            public function __construct(public readonly float $required = {THRESHOLD}) {}

            public function getDefinition(): PluginDefinition
            {
                return new PluginDefinition(
                    identifier: {PLUGIN},
                    name: {NAME},
                    description: {DESCRIPTION},
                );
            }

            public function register(PluginRegistry $registry): void
            {
                $registry->registerAfterAnalysisHook($this);
            }

            /** @return list<never> */
            public function getTargets(): array
            {
                return [];
            }

            /** @return list<never> */
            public function getRequirements(): array
            {
                return [];
            }

            public function afterAnalysis(AfterAnalysisContext $context): void
            {
                $coverage = TypeCoverage::{METRIC}($context);
                if ($coverage->total === 0 || $coverage->percentage() >= $this->required) {
                    return;
                }

                $message = sprintf(
                    {MESSAGE},
                    $coverage->total,
                    $coverage->typed,
                    $coverage->percentage(),
                    $this->required,
                );

                foreach ($coverage->missing as $location) {
                    $context->report(Level::Error, {CODE}, Issue::at($message, $location));
                }
            }
        }
        PHP_WRAP;

        $rust = strtr($template, [
            '{CLASS}' => $className,
            '{THRESHOLD}' => $threshold,
            // The parameters the threshold came from, kept beside the argument that carries it. The default
            // is the *package's*, so a consumer running at their own threshold has to pass one — and without
            // the names written here they have no way to know which of their options this argument is.
            //
            // Plural where the rule's getter falls back: `constant ?? constant_type`. The default comes from
            // whichever has one, and a consumer who sets either has set this argument.
            '{THRESHOLD_PARAMETER}' => implode('%` or `%', $aggregate->thresholds),
            '{PLUGIN}' => $this->context->backend->bytes($identifier),
            '{NAME}' => $this->context->backend->bytes($className),
            '{DESCRIPTION}' => $this->context->backend->bytes("Transpiled from PHPStan's {$className}."),
            '{METRIC}' => $metric,
            '{MESSAGE}' => $message,
            '{CODE}' => $code,
            '{DIVERGENCE}' => $this->divergenceNote($metric),
        ]);

        return [
            'name' => $className,
            'trait' => 'AnalysisHook',
            'node' => null,
            'kind' => 'CollectedData',
            'module' => Emitter::snake($className),
            'rust' => $rust,
            // The threshold is this plugin's one knob, and it was absent here while the emitted constructor
            // carried it — so a consumer reading the manifest could not see that the value existed, let alone
            // what it defaulted to.
            'arguments' => ['required' => $aggregate->default],
            'identifier' => $aggregate->identifier,
            'identifiers' => [$aggregate->identifier],
            'messages' => [$aggregate->message],
        ];
    }

    /**
     * The docblock an aggregate carries when it is emitted with a known divergence, or nothing when it is not.
     *
     * The number belongs next to the rule, not only in this repository: someone reading a generated plugin has
     * no reason to know a bound was measured, and a coverage percentage that is quietly 1% off is exactly the
     * plausible-but-wrong shape to design against.
     *
     * @see Vocabulary::ACCEPTED_DIVERGENCE
     */
    private function divergenceNote(string $metric): string
    {
        $accepted = Vocabulary::ACCEPTED_DIVERGENCE[$metric] ?? null;
        if ($accepted === null) {
            return '';
        }

        $lines = explode("\n", wordwrap($accepted['note'], 110));

        return "/**\n * " . implode("\n * ", $lines) . "\n */\n";
    }

    /**
     * Why a rule naming an abstract php-parser class is refused, saying what this rule actually does.
     *
     * A rule returning one of those asks PHPStan for every node beneath it and narrows in the body —
     * `NoDynamicNameRule` says so in a comment, calling `return Expr::class` "a trick to allow multiple node
     * types". Mago's hooks are per node kind and a plugin may register several, so the shape is reachable in
     * principle and this is not a missing table row.
     *
     * What it *is* differs per rule, and this refusal used to assert one answer for all of them: that each
     * branch would have to rebind which child the body reads. That is raised from `getNodeType()` alone,
     * before the body is read, and reading the four rules in the corpus that reach it found the claim true of
     * one. `PreferredClassRule` does dispatch each kind to a different helper. `NoReferenceRule` and
     * `NewWithFollowingSettersCollector` test seven kinds each and read the *same* child in every branch —
     * `->byRef` and `->stmts` — so rebinding is not their obstacle and they are closer to portable than the
     * message said. `ForbiddenNodeRule` is further from it: its `instanceof` is against a *configured* list of
     * class names, so its target set is a runtime value and no static `getTargets()` can express it.
     *
     * So the message names the kinds the rule tests, and states the condition a body has to meet without
     * claiming to have checked it. A refusal that asserts something about a body it never read is how work
     * gets sized wrongly, which is the whole reason this one was rewritten.
     */
    private function multiKindRefusal(string $nodeType, ClassLike $class): string
    {
        // `processNode`'s own body, and only tests against the variable it takes. Both narrowings were forced
        // by getting the number wrong: walking the whole class counted `instanceof` tests inside helpers on
        // *sub*-nodes and made `NewWithFollowingSettersCollector` sixteen kinds, and matching the variable by
        // name alone still made it nine, because one of its helpers names its own parameter `$node` too. It
        // dispatches on seven. A message whose point is accuracy cannot be loose about the number it prints.
        $entry = $class->getMethod('processNode');
        $subject = $entry?->params[0]->var ?? null;
        $hookVariable = $subject instanceof Variable && is_string($subject->name) ? $subject->name : null;

        $kinds = [];
        foreach ((new NodeFinder())->findInstanceOf($entry instanceof ClassMethod ? [$entry] : [$class], Instanceof_::class) as $test) {
            if ($hookVariable !== null
                && (! $test->expr instanceof Variable || $test->expr->name !== $hookVariable)
            ) {
                continue;
            }

            if (! $test->class instanceof Name) {
                return "{$nodeType} covers several node kinds, and this rule narrows to them with `instanceof` "
                    . 'against a value rather than a written class name — a configured list of node classes. A '
                    . "plugin declares its targets statically, so there is no shape to register: the rule's "
                    . 'target set is only known at analysis time';
            }

            $kinds[$test->class->toString()] = true;
        }

        if ($kinds === []) {
            return "{$nodeType} covers several node kinds and this rule narrows to none of them, so there is no "
                . 'target set to derive';
        }

        return sprintf(
            '%s covers several node kinds, and this rule narrows to %d of them with `instanceof`: %s. A plugin '
            . 'can register several targets, so the shape is reachable — what it needs is a hook and a field '
            . 'mapping for each kind, and a body that reads the same child in every branch, because the field '
            . 'table is keyed by one kind per rule. Whether this body does has not been checked here',
            $nodeType,
            count($kinds),
            implode(', ', array_map(static fn (string $name): string => substr($name, (int) strrpos('\\' . $name, '\\')), array_keys($kinds))),
        );
    }

    /**
     * The shapes no hook, table row or body translation can make portable.
     *
     * Both are checked before anything reads the body, because reading it would refuse on whichever construct
     * it happened to trip on first — and that construct is not the obstacle. A refusal naming the wrong
     * obstacle is worse than none: it sizes the work wrongly for whoever reads it next.
     */
    private function refuseWhatNoBodyCouldFix(Class_ $class): void
    {
        // A collector-and-consumer pair has no per-file body to translate, so it is recognised and re-emitted
        // rather than walked.
        //
        // The one contingent `permanent` of the three. The other two are permanent by their own body — one
        // writes a file, one hands a node back to an analysis mago has no equivalent for, and nothing outside
        // those rules changes it. This one is permanent by what *currently* consumes the collector: add a
        // consumer that reports and the pair becomes portable.
        //
        // Which would be the dangerous kind of mark, except that it cannot go stale.
        // {@see AggregateRule::onlyFeedsAWriter()} re-reads every consumer on every run and answers false the
        // moment one of them builds a rule error, so the mark disappears by itself and the census drift alarm
        // fires on the line that changed. Recorded because a reader who does not know that would either
        // distrust the mark or try to make it derived, and it already is.
        if (self::$target === 'php' && $this->implementsCollector($class) && AggregateRule::onlyFeedsAWriter($this->file)) {
            throw new Refusal(
                'every rule that consumes this collector reports nothing and writes a file instead, so the '
                . 'pair cannot become a plugin whatever the collector body does',
                permanent: true,
            );
        }

        $this->refuseASubsumedCollector($class);

        if ($this->feedsBackIntoPhpstan($class)) {
            throw new Refusal(
                'this rule reports nothing: its whole output is $scope->invokeNodeCallback(), which synthesises '
                . "a node with inferred argument types and hands it back to PHPStan's own analysis so that "
                . "*other* rules fire on it. An analyzer plugin's only output is report(), and there is no "
                . 'equivalent of feeding a node back into Mago, so no node hook and no vocabulary entry can '
                . 'make this one portable',
                permanent: true,
            );
        }
    }

    /**
     * Refuses a collector whose paired rule this transpiler already emits whole.
     *
     * The opposite collector case to the writer one above: the pair *does* port, and porting it leaves the
     * collector with nothing to be. A `CollectedDataNode` consumer this transpiler recognises emits as a
     * single after-analysis hook that counts in the runtime -- all five type-coverage rules emit as
     * `AfterAnalysisHook` calling `Runtime\TypeCoverage::*`, verified against the emitted files, and not one
     * emitted plugin references a collector. So the collector has no output a plugin could carry: an analyzer
     * plugin's only output is `report()`, and a collector reports nothing.
     *
     * The five were refused on whichever construct their bodies tripped on first -- a missing hook for
     * `ClassConstantsNode`, an unmapped iteration over `getNodes()`. Each reads as a gap to close, and closing
     * any of them would emit a plugin that collects into nothing. Four of the five are also the smallest live
     * bodies in the corpus by line count, so the wrong reason was pointing at the cheapest work available.
     *
     * Derived rather than tabulated, like the writer mark: the condition is that the collector's name is one
     * {@see Vocabulary::AGGREGATES} maps, which is the same table the aggregate emission reads. Drop the
     * aggregate and the mark goes with it.
     */
    private function refuseASubsumedCollector(Class_ $class): void
    {
        if (self::$target !== 'php'
            || ! $this->implementsCollector($class)
            || ! isset(Vocabulary::AGGREGATES[basename($this->file, '.php')])
        ) {
            return;
        }

        throw new Refusal(
            'this collector has nothing to emit as: the rule that consumes it emits as a single '
            . 'after-analysis hook that counts in the runtime, so no collected data passes between them. '
            . "An analyzer plugin's only output is report(), and a collector reports nothing",
            permanent: true,
        );
    }

    /**
     * Whether a rule's only output is a node it hands back to PHPStan rather than a finding.
     *
     * `DataProviderDataRule` is the one in the corpus: it returns `[]` on every path and calls
     * `$scope->invokeNodeCallback()` with a `MethodCall` it builds out of inferred argument types, so PHPStan's
     * own argument-type rules report on a call that does not exist in the source. Nothing in Mago receives a
     * synthesised node, so the rule is unportable for a reason no hook or table row touches.
     *
     * Traced rather than inferred from the name: the whole body was read, and the refusal it produced before
     * this check named a missing node predicate — a construct that was never the obstacle. Same class of
     * misdirection as an unwired configured list refusing on `in_array()`.
     *
     * The call alone is enough; whether the rule also builds findings is not asked. A rule doing both is not
     * half portable — emitting the reporting half and dropping the callback would be narrower than the
     * original with nothing saying so, which is the failure mode to design against. Nothing in any installed
     * package does both, so no branch here pretends to handle it.
     *
     * Paired with {@see AggregateRule::reportsNothing()}, which answers the same question for a rule that
     * writes a file instead.
     */
    private function feedsBackIntoPhpstan(ClassLike $class): bool
    {
        foreach ((new NodeFinder())->findInstanceOf([$class], MethodCall::class) as $call) {
            if ($call->name instanceof Identifier && $call->name->toString() === 'invokeNodeCallback') {
                return true;
            }
        }

        return false;
    }

    /**
     * Notes that the package wires this parameter twice, differently, so the refusal can say so.
     *
     * Only the neons `composer.json` auto-includes reach {@see PackageConfiguration::argumentsFor()}, which is
     * the right default -- those are the configuration a consumer gets by installing the package. A rule
     * configured only in a file a consumer includes by hand therefore reads as one nobody wires, and where
     * two such files disagree that sentence is false: the wiring is in the package, twice.
     *
     * Recorded *beside* the unwired mark rather than instead of it, so the property read refuses in exactly
     * the place it refused before and only the sentence changes.
     */
    private function recordConflictingWiring(
        ?PackageConfiguration $configuration,
        string $className,
        string $name,
    ): void {
        $conflicting = $configuration instanceof PackageConfiguration
            ? $configuration->conflictingWirings($className)
            : [];

        if ($conflicting !== []) {
            $this->context->conflicting[$name] = array_keys($conflicting);
        }
    }

    /**
     * Sorts the rule's constructor properties into configured values and PHPStan services.
     *
     * A property is only configured if the package's neon says so. When the package declares no neon there
     * is nothing to read, so a constructor property stays unknown and the rule is refused when it reads
     * one — which is the honest outcome: a default nobody declared would be a guess.
     */
    private function collectConfiguration(ClassLike $class, string $className): void
    {
        $constructor = $this->constructorOf($class);
        if (! $constructor instanceof ClassMethod) {
            return;
        }

        // A declared service type is evidence on its own, so it is read whether or not the package ships a
        // neon. Without this, a rule in a package that wires nothing had every constructor property come back
        // as an unknown local, which named neither the obstacle nor what to do about it.
        $configuration = PackageConfiguration::forRuleFile($this->file);
        $wired = $configuration instanceof PackageConfiguration ? $configuration->argumentsFor($className) : [];
        foreach ($constructor->getParams() as $position => $param) {
            if (! $param->var instanceof Variable || ! is_string($param->var->name)) {
                continue;
            }

            // Matched by name where the neon names the argument, by position where it wires positionally.
            $name = $param->var->name;
            $argument = null;
            foreach ($wired as $index => $candidate) {
                if ($candidate['name'] === $name || $candidate['name'] === (string) $index && $index === $position) {
                    $argument = $candidate;

                    break;
                }
            }

            if ($argument === null) {
                // php-parser's `NodeFinder` is stateless, so a rule that takes one in its constructor is not
                // carrying configuration and not holding a PHPStan service — it just did not want to write `new`
                // twice. Classified here or the property read refuses as an unwired configured value, which points
                // at the package's neon for something the neon has no business wiring.
                if ($param->type instanceof Name && $param->type->getLast() === 'NodeFinder') {
                    $this->context->finders[$name] = true;

                    continue;
                }

                // The package may not wire this rule at all. A declared type is still evidence: nothing but a
                // PHPStan service is spelled `ReflectionProvider`, and classifying it says what would have to
                // be translated instead of calling the property unknown.
                $service = $this->serviceTypeOf($param);
                if ($service !== null) {
                    $this->context->injected[$name] = $service;

                    continue;
                }

                // Two more places an unwired parameter can be answered from, in that order: an object the
                // rule builds for itself, and — under `--from-config` — the project that registered it,
                // whose container holds the values it was built with.
                if ($this->takeOwnObject($name, $param, $configuration) || $this->takeConsumerValue($name, $className)) {
                    continue;
                }

                // A constructor parameter the neon does not wire, whose type names no service, and which no
                // project supplied. Recorded so that reading it refuses by naming *that* —
                // `hihaho/phpstan-rules` registers only the constructor and nullsafe variants of its
                // positional-flag family, and the two it leaves to a combined rule refused with
                // `unknown local $this`, which points at nothing.
                $this->recordConflictingWiring($configuration, $className, $name);
                $this->context->unwired[$name] = $className;
                $this->context->ruleIsUnregistered = $this->isUnregistered($configuration, $className);

                continue;
            }

            if ($argument['kind'] === 'service') {
                $this->context->injected[$name] = $argument['reference'];

                continue;
            }

            // A `%parameter%` the package's own neon does not declare. PHPStan's core declares
            // `universalObjectCratesClasses`, so the value exists at analysis time and nowhere this
            // transpiler can read — and the fallback below would take the *parameter's name* as the default,
            // emitting a rule whose `string[]` option is the string `'universalObjectCratesClasses'`. That
            // rule loads, runs, and iterates the characters of its own parameter name.
            if (! $configuration instanceof PackageConfiguration || ! $configuration->hasParameter($argument['reference'])) {
                $this->takeCoreParameter($name, $argument['reference']);

                continue;
            }

            $default = $configuration->defaultFor($argument['reference']);

            $this->context->configured[$name] = [
                'parameter' => $argument['reference'],
                'default' => $default,
                'kind' => $this->translator->configKind($default),
            ];
        }

        $this->traceConstructorBody($constructor, $className);
    }

    /**
     * Records what the project registering this rule built the property with, or false when it did not.
     *
     * Only reachable under `--from-config`, where the container this run already asked which rules to carry
     * across is holding the constructed rule objects. The value is recorded as an ordinary configured one,
     * so the generated constructor names the parameter and defaults it exactly as it would a package's.
     *
     * The package's neon stays the source wherever it wires a rule; see {@see PackageConfiguration}. This
     * is for the rules a package registers nowhere, where the consumer is the only place values exist.
     */
    private function takeConsumerValue(string $property, string $className): bool
    {
        $supplied = self::$consumerConfiguration?->argumentsFor($className) ?? [];
        if (! array_key_exists($property, $supplied)) {
            return false;
        }

        $this->context->configured[$property] = [
            'parameter' => $className . '::$' . $property,
            'default' => $supplied[$property],
            'kind' => $this->translator->configKind($supplied[$property]),
        ];

        return true;
    }

    /**
     * Follows what the constructor body derives, so a derived property is refused for the right reason.
     *
     * Every rule in the corpus that has a constructor also has a body. Some derive a lookup table from
     * configured values and constants, which is translatable; one resolves a class through
     * `ReflectionProvider` and stores the reflection, which is not. Both used to read back as
     * `unknown local $this`, which named neither. Tracing the assignments lets the refusal say which it is.
     */
    private function traceConstructorBody(ClassMethod $constructor, string $className): void
    {
        foreach ($constructor->stmts ?? [] as $statement) {
            if (! $statement instanceof Expression || ! $statement->expr instanceof Assign) {
                continue;
            }

            $target = $statement->expr->var;
            if (! $target instanceof PropertyFetch
                || ! $target->var instanceof Variable
                || $target->var->name !== 'this'
            ) {
                continue;
            }

            $property = $this->translator->memberName($target->name, $statement->getStartLine());

            // `$this->nodeFinder = new NodeFinder();` — a stateless helper the rule constructs once rather than
            // per call. Not a derivation of anything: the same handle `new NodeFinder()` produces inline.
            $constructed = $statement->expr->expr;
            if ($constructed instanceof New_
                && $constructed->class instanceof Name
                && $constructed->class->getLast() === 'NodeFinder'
            ) {
                $this->context->finders[$property] = true;

                continue;
            }

            $handled = $this->classHandleBehind($statement->expr->expr);
            if ($handled !== null) {
                $this->context->classHandles[$property] = $handled;

                continue;
            }

            $service = $this->serviceBehind($statement->expr->expr);
            if ($service !== null) {
                $this->context->injected[$property] = $service;

                continue;
            }

            // `$this->x = $x;` — a constructor that assigns its parameter straight through derives nothing.
            // It reached `isPureDerivation()` below, which answers true for a bare variable, and the property
            // was then emitted *twice*: once promoted on the constructor with the parameter's own type and
            // once as the `private readonly array` every derived value gets. PHP refuses the file with
            // "Cannot redeclare", so the rule emitted and could not load — the failure the refusal invariant
            // exists to prevent, reached through a fold rather than through a missing check.
            //
            // Traced from `DisallowedLooseComparisonRule`, whose `bool` flag is assigned exactly this way.
            // The promoted parameter already carries the value, so there is nothing to record here.
            if ($this->isPassThrough($constructor, $statement->expr->expr)) {
                continue;
            }

            if ($this->isPureDerivation($statement->expr->expr)) {
                $this->context->pure[$property] = $statement->expr->expr;

                continue;
            }

            // A pass that only validates the configured names and rewrites them to their declared spelling.
            // The plugin carries the configured map itself and folds case where it compares — see
            // {@see canonicalisingPass()} for why that is the same question rather than an approximation.
            $aliased = $this->canonicalisingPass($statement->expr->expr);
            if ($aliased !== null) {
                // Through `foldedKeys()`, not as the raw value: the pass being dropped keyed its map by each
                // name's declared spelling, so two configured keys naming one trait in different cases became a
                // single entry. Carrying the map as written kept both, and the case-insensitive match at the use
                // site then found both — the same finding reported twice.
                $this->context->pure[$property] = new StaticCall(
                    new Name('Support'),
                    'foldedKeys',
                    [new Arg(new Variable($aliased))],
                );

                continue;
            }

            // A derivation this cannot follow, of a property the consumer's own container already computed.
            // Reading the answer rather than the recipe: `array_fill_keys(array_map(strtolower(...), ..))`
            // is not a shape the generated constructor can carry, and the lookup table it produces is. Only
            // reachable because the parameter it derives from is not promoted, so there is no property
            // holding it and nothing to derive from on this side either.
            if ($this->takeConsumerValue($property, $className)) {
                continue;
            }

            // Two different obstacles, and the refusal has to say which. Either the package wires nothing
            // for this rule, so there is no configured value to derive from, or it wires values and the
            // derivation still reaches outside the pure set. Only the second is a transpiler gap.
            $this->context->derived[$property] = $this->context->configured === []
                ? 'the package wires no configured values for this rule, so there is nothing to derive from'
                : 'the derivation reaches outside the set the generated constructor can carry';
        }
    }

    /**
     * Refuses a call whose receiver is a property holding a PHPStan service, naming the service.
     *
     * The method is a symptom; the service behind it is what would have to be translated onto Mago's
     * codebase. Saying `->hasClass() is outside the vocabulary` points at the wrong thing to fix.
     */

    /**
     * The PHPStan service a constructor parameter's declared type names, if it names one.
     *
     * Only for a rule the package's neon does not wire, where the type is the only evidence there is. Kept to
     * the services the corpus actually injects rather than guessing from any unknown class: an unrecognised
     * type stays unknown, which is the honest answer.
     */
    private function serviceTypeOf(Param $param): ?string
    {
        $type = $param->type;
        if (! $type instanceof Name) {
            return null;
        }

        $short = $type->getLast();

        return match ($short) {
            'ReflectionProvider' => 'reflectionProvider',
            'Parser' => 'parser',
            'RuleLevelHelper' => 'ruleLevelHelper',
            default => null,
        };
    }

    /**
     * Whether a constructor derivation touches nothing but configured values, literals and pure functions.
     *
     * The PHP target can carry such a derivation verbatim: the generated plugin is PHP, the rule's own
     * constructor parameters are in scope there under the same names, and every function below is a pure
     * array or string operation. That is a copy, not an approximation — which is why the allowlist is closed
     * and anything else is refused. A method call, a `$this->` read, a `new`, a class constant, or a function
     * nobody vouched for all make it impure: any of them could depend on state the plugin does not have, and a
     * class constant provably does — the generated plugin carries no constants.
     */
    /**
     * A `%parameter%` the package does not declare: carried when PHPStan's core default is known, else
     * recorded as unresolved so the rule refuses by name.
     *
     * {@see Vocabulary::CORE_PARAMETER_DEFAULTS} says which parameters qualify and where each default was
     * read from. Everything else stays refused, because the fallback would take the parameter's own *name*
     * as the value.
     */
    private function takeCoreParameter(string $property, string $reference): void
    {
        $core = Vocabulary::CORE_PARAMETER_DEFAULTS[$reference] ?? null;
        if ($core === null) {
            $this->context->unresolvedParameters[$property] = $reference;

            return;
        }

        $this->context->configured[$property] = [
            'parameter' => $reference,
            'default' => $core,
            'kind' => $this->translator->configKind($core),
        ];
    }

    /**
     * `$this->x = $x;` — a constructor assigning its own parameter through, which derives nothing.
     *
     * It reached {@see isPureDerivation()}, which answers true for a bare variable, so the property was
     * recorded as derived. `DisallowedLooseComparisonRule` then refused, because a derived value resolves as
     * a list and its `bool` flag is read as a condition; and had that refusal been lifted alone, the emitter
     * would have written the property twice — promoted on the constructor with the parameter's type, and
     * again as the `private readonly array` every derived value gets, which PHP rejects with "Cannot
     * redeclare". The promoted parameter already carries the value, so there is nothing to record.
     */
    private function isPassThrough(ClassMethod $constructor, Expr $assigned): bool
    {
        return $assigned instanceof Variable
            && is_string($assigned->name)
            && $this->constructorTakes($constructor, $assigned->name);
    }

    /** Whether the constructor declares a parameter of this name, promoted or not. */
    private function constructorTakes(ClassMethod $constructor, string $name): bool
    {
        foreach ($constructor->params as $parameter) {
            if ($parameter->var instanceof Variable && $parameter->var->name === $name) {
                return true;
            }
        }

        return false;
    }

    private function isPureDerivation(Expr $expr): bool
    {
        foreach ((new NodeFinder())->find([$expr], static fn (Node $node): bool => true) as $node) {
            if (! $this->isPureNode($node)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The configured value a constructor derivation is a canonicalising pass over, or null.
     *
     * `TraitRequiresInterfaceRule` derives its trait => interface map by walking the configured one, throwing
     * on a name that is not an existing trait or interface, and storing each name as the reflection reports
     * it. Neither half survives translation, and neither needs to:
     *
     * - The validation throws at construction for a misconfigured pair. A plugin that does not throw is not
     *   wider in what it *reports*: a trait that does not exist is used by no class, so the pair matches
     *   nothing either way.
     * - The rewriting exists so a configured name spelled in a different case still matches. Mago's metadata
     *   lowercases every name it holds, so a case-insensitive comparison at the use site asks exactly that
     *   question. Probed, not assumed — `usedTraits` came back lowercased, and transitive.
     *
     * So the property is an alias for the configured value, recorded as a derivation whose expression *is*
     * that value. Everything downstream then works unchanged: the constructor assigns it, and a read of it
     * resolves like any other carried configuration.
     *
     * One divergence, and it is the configured spelling that causes it: where a configured name differs in
     * case from the declaration, the original's message names the declared spelling and the port names the
     * configured one. Mago's class store answers nothing for a trait name, so there is no declared spelling
     * to recover at the use site.
     */
    private function canonicalisingPass(Expr $expr): ?string
    {
        if (! $this->translator->isOwnMethodCall($expr) || count($expr->getArgs()) !== 1) {
            return null;
        }

        $over = $expr->getArgs()[0]->value;
        if (! $over instanceof Variable || ! is_string($over->name) || ! isset($this->context->configured[$over->name])) {
            return null;
        }

        $declaring = $this->translator->declaringOf($expr->name->toString());
        if ($declaring === null) {
            return null;
        }

        return $this->rewritesNamesOnly($this->translator->findMethod($declaring['class'], $expr->name->toString()), $over->name)
            ? $over->name
            : null;
    }

    /**
     * Whether a helper walks one map and builds another holding the same names, and does nothing else.
     *
     * `$out = []; foreach ($configured as $k => $v) { <guards that throw> $out[<k>] = <v>; } return $out;`
     * where each side of the assignment is the loop variable itself or that variable put through the
     * reflection lookup that yields its declared spelling.
     */
    private function rewritesNamesOnly(ClassMethod $helper, string $parameter): bool
    {
        $statements = $helper->stmts ?? [];
        if (count($statements) !== 3
            || ! $statements[0] instanceof Expression
            || ! $statements[0]->expr instanceof Assign
            || ! $statements[0]->expr->var instanceof Variable
            || ! is_string($statements[0]->expr->var->name)
            || ! $statements[0]->expr->expr instanceof Array_
            || $statements[0]->expr->expr->items !== []
            || ! $statements[1] instanceof Foreach_
            || ! $statements[2] instanceof Return_
        ) {
            return false;
        }

        $built = $statements[0]->expr->var->name;
        [, $loop, $return] = $statements;

        if (! $return->expr instanceof Variable || $return->expr->name !== $built) {
            return false;
        }

        if (! $loop->expr instanceof Variable
            || $loop->expr->name !== $parameter
            || ! $loop->keyVar instanceof Variable
            || ! is_string($loop->keyVar->name)
            || ! $loop->valueVar instanceof Variable
            || ! is_string($loop->valueVar->name)
        ) {
            return false;
        }

        return $this->storesBothNames($loop->stmts, $built, $loop->keyVar->name, $loop->valueVar->name);
    }

    /**
     * The loop body: guards that only throw, then one assignment carrying both names into the built map.
     *
     * @param array<Stmt> $body
     */
    private function storesBothNames(array $body, string $built, string $key, string $value): bool
    {
        $stored = null;
        foreach ($body as $statement) {
            if ($statement instanceof If_ && $this->throwsOnly($statement)) {
                continue;
            }

            if ($stored instanceof Assign || ! $statement instanceof Expression || ! $statement->expr instanceof Assign) {
                return false;
            }

            $stored = $statement->expr;
        }

        if (! $stored instanceof Assign
            || ! $stored->var instanceof ArrayDimFetch
            || ! $stored->var->var instanceof Variable
            || $stored->var->var->name !== $built
            || ! $stored->var->dim instanceof Expr
        ) {
            return false;
        }

        return $this->isDeclaredSpellingOf($stored->var->dim, $key)
            && $this->isDeclaredSpellingOf($stored->expr, $value);
    }

    /** A guard whose only job is to reject a misconfiguration, which the generated plugin does not carry. */
    private function throwsOnly(If_ $guard): bool
    {
        return $guard->elseifs === []
            && ! $guard->else instanceof Else_
            && count($guard->stmts) === 1
            && $guard->stmts[0] instanceof Expression
            && $guard->stmts[0]->expr instanceof Throw_;
    }

    /** `$name`, or the reflection lookup that rewrites `$name` to the spelling its declaration uses. */
    private function isDeclaredSpellingOf(Expr $expr, string $name): bool
    {
        if ($expr instanceof Variable && $expr->name === $name) {
            return true;
        }

        if (! $expr instanceof MethodCall
            || $this->translator->memberName($expr->name, $expr->getStartLine()) !== 'getName'
            || ! $expr->var instanceof MethodCall
            || $this->translator->memberName($expr->var->name, $expr->var->getStartLine()) !== 'getClass'
            || count($expr->var->getArgs()) !== 1
        ) {
            return false;
        }

        $argument = $expr->var->getArgs()[0]->value;

        return $argument instanceof Variable
            && $argument->name === $name
            && $this->serviceBehind($expr->var->var) !== null;
    }

    /** One node of a derivation, judged on its own; see {@see isPureDerivation()} for what that means. */
    private function isPureNode(Node $node): bool
    {
        if ($node instanceof MethodCall || $node instanceof StaticCall || $node instanceof New_) {
            return false;
        }

        // `$this->earlier` where `earlier` is a property this same constructor already derived: the generated
        // constructor assigns them in order, so the copy reads exactly what the original read. Any other
        // property read is state the plugin does not have.
        if ($node instanceof PropertyFetch) {
            return $node->var instanceof Variable
                && $node->var->name === 'this'
                && isset($this->context->pure[$this->translator->memberName($node->name, $node->getStartLine())]);
        }

        // A class constant used to make a derivation impure, because the generated plugin carried no constants
        // and copying the derivation emitted a reference to nothing. The plugin can carry it instead, so the
        // constant is *taken* here and declared alongside the constructor.
        if ($node instanceof ClassConstFetch) {
            return $this->takeDerivedConstant($node);
        }

        if ($node instanceof FuncCall) {
            return $node->name instanceof Name && in_array($node->name->toString(), self::PURE_FUNCTIONS, true);
        }

        // `$this` is not a value the derivation reads, it is the receiver of a property read judged above.
        if ($node instanceof Variable && $node->name === 'this') {
            return true;
        }

        return ! $node instanceof Variable || ! is_string($node->name) || isset($this->context->configured[$node->name]);
    }

    /**
     * Records a class constant a derivation reads, so the generated plugin can declare it.
     *
     * Only `self::` or `static::` naming an array constant this class or its hierarchy declares: a constant on
     * *another* class is that class's business, and a scalar has not been needed. False leaves the derivation
     * impure, which is the safe answer.
     */
    private function takeDerivedConstant(ClassConstFetch $fetch): bool
    {
        if (self::$target !== 'php'
            || ! $fetch->class instanceof Name
            || ! in_array($fetch->class->toString(), ['self', 'static'], true)
            || ! $fetch->name instanceof Identifier
        ) {
            return false;
        }

        $name = $fetch->name->toString();
        $value = $this->context->currentClass instanceof ClassLike ? $this->constantValue($this->context->currentClass, $name) : null;
        if (! $value instanceof Array_) {
            return false;
        }

        $this->context->carriedConstants[$name] = $value;

        return true;
    }

    /** A constant's value expression, looked up the way `self::` resolves it: this class, then its ancestry. */
    private function constantValue(ClassLike $class, string $name): ?Expr
    {
        foreach ($this->translator->hierarchy()->selfAndAncestors($class) as $declaring) {
            foreach ($declaring->getConstants() as $const) {
                foreach ($const->consts as $candidate) {
                    if ($candidate->name->toString() === $name) {
                        return $candidate->value;
                    }
                }
            }
        }

        return null;
    }

    /** The PHPStan service an expression reaches for, if any. */
    /**
     * The class a constructor property holds a reflection handle for, or null when it holds something else.
     *
     * `$provider->getClass(Foo::class)`, with or without the `$provider->hasClass(Foo::class) ? .. : null`
     * around it. {@see serviceBehind()} answers before this could: it finds any injected service anywhere in
     * the expression, and the provider is in the expression, so the property was recorded as the provider —
     * which is why `CombinedStaticCallRule` refused with *ClassReflection test on a service*. The service is
     * how the handle was obtained; the handle is a class name.
     *
     * Only a literal class constant. A computed name is not a name this can carry, and a second argument or
     * a different method is a different question.
     */
    private function classHandleBehind(Expr $expr): ?string
    {
        if ($expr instanceof Ternary && $expr->if instanceof Expr) {
            $expr = $expr->if;
        }

        if (! $expr instanceof MethodCall
            || ! $expr->name instanceof Identifier
            || $expr->name->toString() !== 'getClass'
            || count($expr->getArgs()) !== 1
        ) {
            return null;
        }

        $argument = $expr->getArgs()[0]->value;

        return $argument instanceof ClassConstFetch
            && $argument->class instanceof Name
            && $argument->name instanceof Identifier
            && $argument->name->toString() === 'class'
            ? $this->translator->resolveClassName($argument->class)
            : null;
    }

    private function serviceBehind(Expr $expr): ?string
    {
        foreach ((new NodeFinder())->findInstanceOf([$expr], Variable::class) as $variable) {
            if (is_string($variable->name) && isset($this->context->injected[$variable->name])) {
                return $this->context->injected[$variable->name];
            }
        }

        foreach ((new NodeFinder())->findInstanceOf([$expr], PropertyFetch::class) as $fetch) {
            if ($fetch->var instanceof Variable && $fetch->var->name === 'this') {
                $name = $this->translator->memberName($fetch->name, $expr->getStartLine());
                if (isset($this->context->injected[$name])) {
                    return $this->context->injected[$name];
                }
            }
        }

        return null;
    }

    /**
     * What one level of an "any of them" loop tests: a guard, or a further loop.
     *
     * php-parser models attributes in two levels — a declaration has attribute *groups*, each holding attributes
     * — so `foreach ($groups as $group) { foreach ($group->attrs as $attr) { if (..) return true; } }` is the only
     * way to ask "does it carry this attribute". One level cannot express that, and flattening the two into one
     * would be inventing a shape the source does not have.
     */

    /**
     * The constructor the rule actually runs, which may be one it inherits.
     *
     * A rule declaring none used to come back with nothing to sort, and the collaborator it was handed then
     * read as an unknown property: the four increment and decrement rules in `phpstan-strict-rules` are one
     * class each, holding a node type and two strings, and the `OperatorRuleHelper` they all delegate to is
     * a parameter of the abstract parent's constructor. The refusal said "method call outside the
     * vocabulary", which named the call rather than the reason it could not be resolved.
     *
     * The parent is looked up by written name in the same index the inliner uses for a parent's *methods*,
     * so a rule whose helper and whose constructor both come from a base class needs no second mechanism.
     * The neon lookup keeps the concrete rule's name, because that is what a package wires.
     */
    private function constructorOf(ClassLike $class): ?ClassMethod
    {
        $constructor = $class->getMethod('__construct');
        if ($constructor instanceof ClassMethod) {
            return $constructor;
        }

        if (! $class instanceof Class_ || ! $class->extends instanceof Name) {
            return null;
        }

        $parent = $this->context->index->find($class->extends->getLast(), $this->file);

        return $parent === null ? null : $this->constructorOf($parent['class']);
    }

    /**
     * Records a parameter holding an object of this package's own, and says whether it did.
     *
     * Two kinds, and only one of them has its methods inlined. A **configuration value object** resolves its
     * getters to the neon parameters they read — inlining one instead reached `$this->parameters[...]` on an
     * object the plugin does not have, and refused as `unknown local $this`, a message about the receiver
     * rather than about the shape. A **collaborator** is anything else the rule delegates to, whose methods
     * are inlined like a trait's or a parent's, so a package that keeps a small analyzer on its own class does
     * not become a vocabulary gap.
     *
     * The value object is checked first: both are "an object from this package", and the wrong order would
     * inline the one that must not be.
     */
    private function takeOwnObject(string $name, Param $param, ?PackageConfiguration $configuration): bool
    {
        $valueObject = $this->valueObjectFor($param, $configuration);
        if ($valueObject instanceof ConfigurationObject) {
            $this->context->valueObjects[$name] = $valueObject;

            return true;
        }

        if ($param->type instanceof Name) {
            $this->context->collaborators[$name] = $param->type->getLast();
        }

        return false;
    }

    /**
     * The configuration value object a constructor parameter declares, or null when it declares something else.
     *
     * Recognised the same way the aggregate path recognises it: the neon builds the class from exactly one
     * parameter root, which is what {@see PackageConfiguration::valueObjectRoot()} answers, and the class sits
     * beside the rules one directory up from `Rules/` — where every package checked puts it.
     */
    private function valueObjectFor(Param $param, ?PackageConfiguration $configuration): ?ConfigurationObject
    {
        if (! $param->type instanceof Name || ! $configuration instanceof PackageConfiguration) {
            return null;
        }

        $candidate = dirname($this->file, 2) . '/' . $param->type->getLast() . '.php';
        if (! is_file($candidate)) {
            return null;
        }

        $namespace = SourceIndex::namespaceOf(
            SourceIndex::parse((string) file_get_contents($candidate)) ?? [],
            $param->type->getLast(),
        );
        if ($namespace === null) {
            return null;
        }

        $root = $configuration->valueObjectRoot($namespace . '\\' . $param->type->getLast());

        return $root === null ? null : ConfigurationObject::fromFile($candidate, $root);
    }

    /**
     * `$classReflection->getParentClassesNames()` — the ancestry, parents only.
     *
     * `ClassLikeMetadata` keeps that list under `parentClasses`, which is not `getClassAncestors()`: that one
     * folds in interfaces and traits, and a rule walking parents to find an overridden method means parents.
     *
     * @return Descriptor|null
     */

    /**
     * One branch of a choice, as a PHP string expression.
     *
     * An interpolation is the interesting case: `"request('{$firstArg->value}')"` is a label built around
     * something read off the node, and it becomes a concatenation of the literal parts with the value between
     * them. Only the PHP target, which is where a produced value is a PHP string in the first place.
     */

    /**
     * How many independent checks the rule's body asks of one node.
     *
     * A check is `$x = $this->someError(..)` where the helper builds a rule error: the rule keeps whatever
     * came back, and moves on to ask the next one. Counted before translation because the answer decides how
     * the whole body is emitted, and a rule asking one check must emit what it emits today.
     */
    private function independentChecks(ClassMethod $processNode): int
    {
        // Every assignment in the method, not only the ones at its top level. A rule that asks its check once
        // per item of a list writes the call inside the `foreach`, and reading only the top level counted
        // `MockMethodCallRule`'s two checks as none -- so it fell to the single-check path, where the guards
        // land in the loop and the one report is appended after it, which is the shape
        // {@see refuseStatementsOutsideTheirLoop()} exists to refuse.
        //
        // The predicate is unchanged, which is what keeps this from moving anything else: the assignment
        // still has to be a `$this->` call whose declaration builds a rule error. Of the 13 corpus rules that
        // assign a `$this->` call inside a loop, four reach two by this count; two are permanently unportable
        // and `ServicesExcludedDirectoryMustExistRule` -- the only one of the four that emits today -- assigns
        // `resolveDirectoryPath()`, which builds no error. So the emit-all diff for this is the seven
        // check-method plugins and nothing else.
        $answered = $this->answersReadByTheRule($processNode);

        $checks = 0;
        foreach ((new NodeFinder())->findInstanceOf($processNode->stmts ?? [], Assign::class) as $assign) {
            $call = $assign->expr;
            if (! $assign->var instanceof Variable || ! $this->translator->isOwnMethodCall($call)) {
                continue;
            }

            // A nested assignment counts only where the rule *acts* on the answer. Counting every one of
            // them turned check mode on for `DynamicCallOnStaticMethodsRule`, which asks no check method for
            // anything -- the only effect was to move which branch `emitHelperReports()` takes, and with it
            // the emitted bytes of a rule that needed nothing. Top-level assignments count as they always
            // did, so this widens the count exactly as far as the shape it was added for.
            $nested = ! in_array($assign, array_map(
                static fn (Stmt $stmt): ?Expr => $stmt instanceof Expression ? $stmt->expr : null,
                $processNode->stmts ?? [],
            ), true);
            if ($nested && (! is_string($assign->var->name) || ! isset($answered[$assign->var->name]))) {
                continue;
            }

            $method = $call->name->toString();
            $declaring = $this->translator->declaringOf($method);
            if ($declaring !== null && $this->translator->buildsRuleError($this->translator->findMethod($declaring['class'], $method))) {
                ++$checks;
            }
        }

        return $checks + $this->branchChecks($processNode);
    }

    /**
     * The names a rule assigns a check's answer to and then acts on, beyond collecting it.
     *
     * The pairing is with the statement *after* the assignment, which is why this is computed here over the
     * whole method rather than in the translator, which sees one statement at a time. A block that only
     * appends the name to a list is bookkeeping; one that also `continue`s, `break`s or returns is using the
     * answer to decide what happens next, and the check has to give it one.
     *
     * @return array<string, true>
     */
    private function answersReadByTheRule(ClassMethod $processNode): array
    {
        $read = [];
        foreach ($this->statementLists($processNode->stmts ?? []) as $statements) {
            $statements = array_values($statements);
            foreach ($statements as $index => $statement) {
                if (! $statement instanceof Expression
                    || ! $statement->expr instanceof Assign
                    || ! $statement->expr->var instanceof Variable
                    || ! is_string($name = $statement->expr->var->name)
                    || ! $this->translator->isOwnMethodCall($statement->expr->expr)
                ) {
                    continue;
                }

                $next = $statements[$index + 1] ?? null;
                if ($next instanceof If_ && $this->actsOnTheAnswer($next, $name)) {
                    $read[$name] = true;
                }
            }
        }

        return $read;
    }

    /**
     * Whether an `if` testing `$name` does more with it than collect it.
     */
    private function actsOnTheAnswer(If_ $stmt, string $name): bool
    {
        $tested = $stmt->cond;
        $subject = match (true) {
            $tested instanceof NotIdentical, $tested instanceof Identical => $tested->left,
            default => null,
        };

        if (! $subject instanceof Variable || $subject->name !== $name) {
            return false;
        }

        foreach ($stmt->stmts as $inner) {
            if ($inner instanceof Continue_ || $inner instanceof Break_ || $inner instanceof Return_) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every statement list in a method, so a pairing can be made inside a loop or a branch as well as at the
     * top level.
     *
     * @param array<Stmt> $statements
     *
     * @return iterable<array<Stmt>>
     */
    private function statementLists(array $statements): iterable
    {
        yield $statements;

        foreach ($statements as $statement) {
            if ($statement instanceof Foreach_ || $statement instanceof If_ || $statement instanceof While_ || $statement instanceof For_) {
                yield from $this->statementLists($statement->stmts);
            }
        }
    }

    /**
     * How many of the rule's checks are written as a branch rather than a helper call.
     *
     * `if (<this is my case>) { <guards> return [$error]; }`, twice over, is how a rule registered for several
     * node kinds handles each of them — `NoDynamicNameRule` has one branch for the two static accesses and one
     * for the four calls. Each is a check in the same sense a helper is: its guards decline that case, not the
     * rule, and `return []` inside one has to mean "not this branch" rather than "not this node".
     */
    private function branchChecks(ClassMethod $processNode): int
    {
        $checks = 0;
        foreach ($processNode->stmts ?? [] as $statement) {
            if ($statement instanceof If_ && $this->translator->isBranchCheck($statement)) {
                ++$checks;
            }
        }

        return $checks;
    }

    /**
     * Whether the package ships no neon naming this rule, which is why nothing wires it.
     *
     * Its own method so {@see collectConfiguration()} keeps the complexity it had; the answer itself is one
     * question asked of the package configuration.
     */
    private function isUnregistered(?PackageConfiguration $configuration, string $className): bool
    {
        return $configuration instanceof PackageConfiguration && ! $configuration->registers($className);
    }

    /**
     * The node type a rule registers for, from the rule itself or from what it inherits.
     *
     * The inherited half is not decoration. `phpat/phpat` writes all but two of its rules as a two-line class —
     * `extends ShouldNotDepend implements Rule`, plus a `use` for an extractor — and declares `getNodeType()`
     * in none of them. The other two state even less: no `implements` clause either. Read from the rule's own methods alone, every one of them refused as though it had no
     * node type at all, which is a refusal that names the wrong thing about the rule.
     *
     * `Hierarchy::declaring()` is the same walker a static helper reference already resolves through, so a
     * base class or a trait is found the way one is anywhere else.
     */
    private function findNodeType(Class_ $class): string
    {
        $method = $this->inheritedRuleMethod($class, 'getNodeType');
        foreach ($method->stmts ?? [] as $stmt) {
            if ($stmt instanceof Return_
                && $stmt->expr instanceof ClassConstFetch
                && $stmt->expr->class instanceof Name
            ) {
                return $this->translator->resolveClassName($stmt->expr->class);
            }
        }

        throw new Refusal('getNodeType() is not a simple `return X::class`');
    }

    /** @return list<string> every obstacle this rule's body met, once collection was asked for */
    public function needs(): array
    {
        return $this->needs;
    }

    /** @see $steppedOver for why this is not the same as the number of needs */
    public function steppedOver(): int
    {
        return $this->steppedOver;
    }

    /**
     * One statement of `processNode()`, or — in survey mode — its obstacle, recorded and stepped over.
     *
     * {@see $needs} says why. Outside survey mode the refusal propagates, because a generator that skips
     * what it cannot translate emits a rule that runs and answers a different question.
     */
    private function translateOrCollect(Stmt $stmt): void
    {
        if (! self::$survey || ! self::$collectNeeds) {
            $this->translator->translateStatement($stmt);

            return;
        }

        try {
            $this->translator->translateStatement($stmt);
        } catch (Refusal $refusal) {
            ++$this->steppedOver;

            $reason = trim((string) preg_replace('/ \(line \d+\)/', '', $refusal->getMessage()));
            if (! in_array($reason, $this->needs, true)) {
                $this->needs[] = $reason;
            }

            foreach ($this->bodyOf($stmt) as $nested) {
                $this->translateOrCollect($nested);
            }
        }
    }

    /**
     * The statements a refusing statement encloses, so the survey reads them instead of stopping at it.
     *
     * The census called its list a lower bound for two reasons, and this closes one of them. A rule whose
     * whole body sits inside one `if` or one `foreach` used to contribute exactly one entry — the shape of
     * the wrapper — and nothing about the work inside it. 26 of 80 refused rules said only what their emit
     * run already said, which is the survey reporting that it ran rather than what it found. The five
     * `OperandsInArithmetic*` rules are the clearest case: each refuses on the same `if` shape, so each
     * described a family of one obstacle that measurement had already shown to be six.
     *
     * A clause that holds a body is not a statement this transpiler translates, so `else`, `elseif`, `catch`,
     * `finally` and a `switch` case are descended through rather than handed over. Translating one would add
     * `statement outside the vocabulary: Stmt_Else` to every branching rule — a line about php-parser's
     * class hierarchy, not about the rule.
     *
     * The other reason the bound stays a bound: a second obstacle inside a single *expression* still does not
     * appear, because an expression has no position to resume from.
     *
     * @return list<Stmt>
     */
    private function bodyOf(Node $node): array
    {
        $found = [];
        // Through `get_object_vars()` rather than `$node->{$name}`: php-parser publishes the sub-node names
        // and nothing that reads one by name, and a variable property access is a hole in the type checker's
        // view of this class as much as in a reader's. The two agree on every node — `getSubNodeNames()`
        // returns exactly the public properties that are not `attributes`.
        $properties = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $name) {
            $value = $properties[$name] ?? null;
            foreach (is_array($value) ? $value : [$value] as $child) {
                if (! $child instanceof Node || $child instanceof Expr) {
                    continue;
                }

                if ($child instanceof Stmt && ! $this->holdsABody($child)) {
                    $found[] = $child;

                    continue;
                }

                $found = [...$found, ...$this->bodyOf($child)];
            }
        }

        return $found;
    }

    /**
     * Whether a statement is a branch of an enclosing one rather than a statement of its own.
     *
     * {@see bodyOf} says why these are descended through instead of translated. All five are `Stmt`
     * subclasses in php-parser — `Case_` included, which is why the test is `instanceof` on the class rather
     * than a check that something is not a `Stmt`.
     */
    private function holdsABody(Stmt $stmt): bool
    {
        return $stmt instanceof Else_
            || $stmt instanceof ElseIf_
            || $stmt instanceof Catch_
            || $stmt instanceof Finally_
            || $stmt instanceof Case_;
    }

    /**
     * One of the rule's two required methods, as it declares it or as it inherits it.
     *
     * The rule's own class first, because that is where all but one package writes both. The hierarchy after,
     * through the walker a static helper reference already resolves by — and only then, so a rule declaring
     * the method keeps behaving exactly as it did.
     *
     * **The import map moves with the method.** A name in an inherited body resolves through the *base's*
     * imports, not the rule's, and reading it the other way is silent rather than loud: the fixture's
     * `instanceof Identifier` resolved to a class in the rule's own namespace, which exists nowhere, and the
     * refusal blamed the member selector. {@see Uses} records the same trap from the helper-inlining side.
     */
    private function inheritedRuleMethod(Class_ $class, string $name): ClassMethod
    {
        try {
            return $this->translator->findMethod($class, $name);
        } catch (Refusal $refusal) {
            $declaring = $this->translator->declaringOf($name);
            if ($declaring === null) {
                throw $refusal;
            }

            $this->context->useMap = $declaring['uses'];
            $this->context->ruleNamespace = $declaring['namespace'];
            $this->context->currentClass = $declaring['class'];

            return $this->translator->findMethod($declaring['class'], $name);
        }
    }

    // -----------------------------------------------------------------------
    // Statements
    // -----------------------------------------------------------------------

    /** The report, as a statement at the current indentation. */

    /**
     * The report as an emitted statement.
     *
     * Rust keeps the finished text, so its output stays byte-identical; PHP carries the pieces and lets
     * the backend format them, since the two languages do not agree on how a report is written.
     */

    // -----------------------------------------------------------------------
    // Local bindings
    // -----------------------------------------------------------------------

    /** `$node->getArgs()[N]`, `$args[N]`, and either of those with `->value`. */

    // -----------------------------------------------------------------------
    // Conditions
    // -----------------------------------------------------------------------

    /**
     * A question about an expression's inferred type.
     *
     * The two callers differ only in the helper and how the argument is read, so the part that matters,
     * which position the SDK will answer for, is written once.
     */

    /**
     * A predicate that cannot be false in Mago's model, with the proof that says so.
     *
     * The mirror of {@see unreachable()}. Both record why; which one applies depends on whether the rule asks the
     * question straight or negated, and a guard is dropped when the *bail* folds to false either way.
     */

    // -----------------------------------------------------------------------
    // Paths
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Literals
    // -----------------------------------------------------------------------

    /**
     * basename -> paths, over every vendor tree the rules seen so far live in.
     *
     * Merged and keyed by root rather than cached from the first rule: a rule file outside any
     * vendor directory would otherwise poison the cache with an empty index, and which rule that is
     * depends on argument order.
     */
    /** Node-kind names PHP reserves, which the SDK spells with a trailing underscore. */
    /**
     * Node kinds the SDK renames because PHP will not let the case be referenced.
     *
     * Exactly one, checked against the enum rather than assumed from a list of reserved words: PHP allows a
     * reserved word after `::`, so `NodeKind::Foreach` is legal and is declared bare. `class` is the exception,
     * because `::class` yields the class-name string instead — which is why the SDK spells that one case `Class_`.
     *
     * This list used to hold twenty-six words. Nothing was wrong while `Class` was the only reserved kind any hook
     * targeted; the first other one, `Foreach`, emitted `NodeKind::Foreach_` and the enum has no such case.
     */
    /**
     * php-parser classes that stand for a family rather than a node.
     *
     * A rule returning one of these from `getNodeType()` is asking PHPStan for every node beneath it. Listed so
     * the refusal can say that, instead of reporting a missing hook mapping for something no single hook covers.
     *
     * `ClassLike` was briefly listed here and is not, because listing it was the wrong repair. It is a family
     * the same as the three roots, but `HOOK_KINDS` already knew its four kinds and the PHP target already
     * registers a plugin for each, so what it wanted was a `HOOKS` row rather than a better refusal. A hook
     * row wins over this list: the family check runs only where `HOOKS` has nothing.
     *
     * @var list<class-string>
     */
    private const array MULTI_KIND_NODE_TYPES = [
        'PhpParser\Node\Expr',
        'PhpParser\Node',
        'PhpParser\Node\Stmt',
    ];

    // -----------------------------------------------------------------------
    // Emission
    // -----------------------------------------------------------------------

    /**
     * The good and bad examples a generated linter rule documents itself with.
     *
     * Taken from the differential corpus rather than written by hand, because the corpus already says
     * which construct makes a rule fire and which near miss must leave it quiet, and those statements
     * are checked against PHPStan on every run. Inventing a second set of examples would mean
     * maintaining an unverified copy of the same claim.
     *
     * The unit extracted is the top-level declaration containing the annotation, with the file's
     * header, so the snippet parses on its own. `Mago`'s own example test lints it with only this rule
     * enabled, so other rules' annotations inside the same unit do not matter.
     *
     * @return array{string, string} good, bad
     */

    /**
     * The PHP target's wrapper: a Mago SDK analyzer plugin.
     *
     * `getTargets()` does in PHP what the Rust adapter does by narrowing `Expression`, because the
     * hook table's `kind` already names the Mago node kind the SDK's `NodeKind` uses.
     * @param array<string, string>|array<string, null>|array<string, bool> $hook
     */

    /**
     * Refuse a statement that reads a loop variable after that loop has closed.
     *
     * A guard chain and one report is the emitted shape everything here assumes, and a rule whose report is
     * the *rule's* trailing one while its guards are inlined inside a `foreach` breaks it in two ways at
     * once: {@see Translator} emits the bail for a helper's trailing `return null` whenever `loopDepth > 0`
     * -- right for a `return []` that really is an exit -- and the report then lands after `block-close`,
     * reading the name the loop bound. `MockMethodCallRule` and a hand-written probe both produce it.
     *
     * Neither half announces itself. The file parses, every `Support::` helper it calls exists, no Rust
     * leaks into it. On the php target the escaped read is `$name` with its sigil, so the plugin loads and
     * then reports under a variable no path bound -- a PHP 8 warning that evaluates as `null`; on the Rust
     * targets the same read is written bare, where it is a constant lookup instead. Either way the report
     * fires under a name that is not there, and either way the file passes every syntactic check this
     * project makes of its output.
     *
     * `mago analyze` does report both halves, which is the instrument this project does not yet run over
     * its own output -- see VERIFICATION.md. It is not what makes the check unnecessary: a refusal at
     * generation time is what stops the plugin being written, and an analyser run over the tree is a second
     * net rather than the same one.
     *
     * No rule in the corpus reaches the shape, so no snapshot could ever have covered it, which is why this
     * ships with a fixture of its own.
     *
     * Measured before it was relied on. Over the 193 plugins the seven packages plus `tests/Fixtures/Rules`
     * emit, this refuses none; a probe rule written to reach the shape is refused. The corpus figure says
     * the check narrows nothing, and the probe says it is not silent -- neither claim stands without both.
     */
    private function refuseStatementsOutsideTheirLoop(): void
    {
        /** @var list<list<string>> one entry per open block, holding the loop names it binds */
        $blocks = [];

        /** @var array<string, true> names whose binding loop has closed */
        $escaped = [];

        foreach ($this->context->lines as $statement) {
            if ($statement->unused) {
                continue;
            }

            foreach ($this->readsEscapedName($statement, $escaped, $this->bindsRatherThanReads($statement)) as $name) {
                throw new Refusal(sprintf(
                    'a %s statement reads `%s` after the loop that binds it has closed: the guards were '
                    . 'inlined inside the loop and the report belongs to the rule after it, so the two '
                    . 'cannot be one shape',
                    $statement->kind,
                    $name,
                ));
            }

            // A binding shadows an earlier one of the same name, which is how a rule that walks two lists
            // with one variable name stays legal -- `TraitRequiresInterfaceRule` does exactly that, and
            // reading its second loop's own binding as an escape of its first was the first false positive
            // this was measured against. `for-open` destructures and declares its names separately, so it
            // binds none here: an escape of one of those is outside what this reads.
            $named = static fn (?string ...$names): array => array_values(
                array_filter($names, static fn (?string $name): bool => $name !== null && $name !== ''),
            );

            $bound = match ($statement->kind) {
                'foreach-open' => $named($statement->args['variable'] ?? null),
                'foreach-keyed-open' => $named(
                    $statement->args['key'] ?? null,
                    $statement->args['variable'] ?? null,
                ),
                'if-open', 'for-open' => [],
                default => null,
            };

            if ($bound !== null) {
                foreach ($bound as $name) {
                    unset($escaped[$name]);
                }

                $blocks[] = $bound;

                continue;
            }

            if ($statement->kind !== 'block-close' && $statement->kind !== 'else') {
                continue;
            }

            foreach (array_pop($blocks) ?? [] as $name) {
                $escaped[$name] = true;
            }

            if ($statement->kind === 'else') {
                $blocks[] = [];
            }
        }

        // A report the translator placed itself is covered by the walk above, wherever it landed. Only where
        // the emitter still owes one does it append it from the context, and only that one can escape a loop.
        // {@see TranslationContext::owesATrailingReport()} is the same question {@see Emitter::emitPhp()}
        // asks before appending, so the two cannot disagree about whether there is a trailing report.
        //
        // `UppercaseConstantRule` reports from inside its own `foreach` and its message reads that loop's
        // binding, which is correct. It was the false positive measured first, and it is also why the gate
        // is this method rather than "did a `report` statement appear": on the analyzer target the same
        // in-place report is a `raw` statement carrying the rendered text, so counting kinds missed it and
        // the rule stopped emitting on two of the three targets while still emitting on the third.
        if (! $this->context->owesATrailingReport()) {
            return;
        }

        // The rule's own trailing report is not in the statement list -- {@see Emitter::reportStatement()}
        // composes it from the context when the file is rendered -- so the escape that matters most is the
        // one this walk cannot see. Its operands are the rendered message and the span it anchors on.
        $trailing = new Stm('report', array_filter([
            'message' => $this->context->message,
            'span' => $this->context->reportSpan,
        ], static fn (?string $operand): bool => $operand !== null));

        foreach ($this->readsEscapedName($trailing, $escaped) as $name) {
            throw new Refusal(sprintf(
                'the rule reports after a loop, reading `%s` which only that loop binds: the guards were '
                . 'inlined inside the loop and the report belongs to the rule after it, so the two cannot '
                . 'be one shape',
                $name,
            ));
        }
    }

    /**
     * The operand keys by which a statement names what it *binds*, rather than what it reads.
     *
     * A `foreach` that reopens a name its own earlier loop closed is legal shadowing, and its header carries
     * that name in `variable` (and `key`) — so reading the header's operands as reads makes every such loop
     * look like an escape of itself. `TraitRequiresInterfaceRule` walks two lists with one name and was
     * refused exactly that way, while the shadowing logic below it was already correct: the defect was that
     * the read check ran on the binding statement before the binding was recorded.
     *
     * @return list<string>
     */
    private function bindsRatherThanReads(Stm $statement): array
    {
        return match ($statement->kind) {
            'foreach-open' => ['variable'],
            'foreach-keyed-open' => ['key', 'variable'],
            default => [],
        };
    }

    /**
     * The escaped loop names a statement's operands read.
     *
     * Operands arrive already rendered for the target, so this reads text rather than structure. Both
     * spellings are matched because one statement list serves every target: PHP writes `$name` and Rust
     * writes the bare binding, and matching only the sigil would leave the two Rust targets unchecked.
     *
     * @param array<string, true> $escaped
     * @param list<string>        $binding operand keys that name what the statement binds, not what it reads
     *
     * @return list<string>
     */
    private function readsEscapedName(Stm $statement, array $escaped, array $binding = []): array
    {
        if ($escaped === []) {
            return [];
        }

        $found = [];
        foreach (array_diff_key($statement->args, array_flip($binding)) as $operand) {
            // Quoted text is not a read. The bare-word half of the match below has to be there for the two
            // Rust targets, where a binding is written without a sigil -- and that is exactly what makes a
            // message literal dangerous: `NoMockOnlyTestRule` reports the words "non-mocked property" and
            // iterates `$property`, so matching inside the literal refused a rule whose emitted output is
            // correct. It was the second false positive measured here, and the more instructive one: the
            // first came from reading structure wrongly, this one from reading prose as code.
            $operand = (string) preg_replace('/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/', "''", $operand);

            foreach (array_keys($escaped) as $name) {
                if (preg_match('/\\b' . preg_quote($name, '/') . '\\b/', $operand) === 1) {
                    $found[$name] = true;
                }
            }
        }

        return array_keys($found);
    }
}

/** Assembles the emitted rules into one plugin module, so the whole output is generated. */
