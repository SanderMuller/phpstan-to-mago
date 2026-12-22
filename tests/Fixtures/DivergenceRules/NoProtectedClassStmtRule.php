<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago\Tests\Fixtures\DivergenceRules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The rule `class-declared-twice` runs, kept here because its package stopped shipping it.
 *
 * `symplify/phpstan-rules` removed `NoProtectedClassStmtRule` after 14.12. The case is about how both engines
 * treat a class name declared twice and only needs *a* rule that reports a member of each declaration, so the
 * part that does that is what is kept: protected methods of a concrete class, under the same identifier.
 *
 * @implements Rule<InClassNode>
 */
final class NoProtectedClassStmtRule implements Rule
{
    public const string ERROR_MESSAGE = 'Avoid protected class stmts as they yield unexpected behavior. Use clear interface contract instead';

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @param InClassNode $node
     *
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $classLike = $node->getOriginalNode();
        if (! $classLike instanceof Class_) {
            return [];
        }

        if ($classLike->isAbstract()) {
            return [];
        }

        $ruleErrors = [];
        foreach ($classLike->stmts as $classStmt) {
            if (! $classStmt instanceof ClassMethod) {
                continue;
            }

            if (! $classStmt->isProtected()) {
                continue;
            }

            $ruleErrors[] = RuleErrorBuilder::message(self::ERROR_MESSAGE)
                ->line($classStmt->getStartLine())
                ->identifier('symplify.noProtectedClassStmt')
                ->build();
        }

        return $ruleErrors;
    }
}
