<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\AccountAndPrivilegeProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\ClauseModifierProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\ReplicationProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\SessionAndMaintenanceProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\ShowAndExplainProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\StatementDispatchProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\TransactionAndLockProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\AlterTableAndConstraintProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\PartitionProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\SchemaAndIndexDdlProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\StorageAndServerDdlProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\StoredProgramAndEventProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\TableDefinitionProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\ViewAndTriggerProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Dml\DmlAndLoadProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\DataTypeAndCharsetProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\IdentifierAndContextKeywordProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\LiteralAndConstantProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\StoredProgramKeywordProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\UnambiguousCoreKeywordProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\UnambiguousExtendedKeywordProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\ExpressionAndPredicateProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\FromJoinAndClauseProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\FunctionAndAggregateProductions;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\SelectAndCteProductions;

/**
 * Exhaustive production ledger claiming all shipped MySQL 5.6–9.1 grammar productions.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class ProductionLedger
{
    /**
     * @var array<string, true>|null
     */
    private static ?array $index = null;

    /**
     * Returns every MySQL grammar production signature claimed by this platform across 5.6–9.1.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            ...AccountAndPrivilegeProductions::RULES,
            ...ClauseModifierProductions::RULES,
            ...ReplicationProductions::RULES,
            ...SessionAndMaintenanceProductions::RULES,
            ...ShowAndExplainProductions::RULES,
            ...StatementDispatchProductions::RULES,
            ...TransactionAndLockProductions::RULES,
            ...AlterTableAndConstraintProductions::RULES,
            ...PartitionProductions::RULES,
            ...SchemaAndIndexDdlProductions::RULES,
            ...StorageAndServerDdlProductions::RULES,
            ...StoredProgramAndEventProductions::RULES,
            ...TableDefinitionProductions::RULES,
            ...ViewAndTriggerProductions::RULES,
            ...DmlAndLoadProductions::RULES,
            ...DataTypeAndCharsetProductions::RULES,
            ...IdentifierAndContextKeywordProductions::RULES,
            ...LiteralAndConstantProductions::RULES,
            ...StoredProgramKeywordProductions::RULES,
            ...UnambiguousCoreKeywordProductions::RULES,
            ...UnambiguousExtendedKeywordProductions::RULES,
            ...ExpressionAndPredicateProductions::RULES,
            ...FromJoinAndClauseProductions::RULES,
            ...FunctionAndAggregateProductions::RULES,
            ...SelectAndCteProductions::RULES,
        ];
    }

    /**
     * Returns true when a MySQL production signature is claimed in the ledger.
     */
    public static function isClaimed(string $signature): bool
    {
        if (self::$index === null) {
            self::$index = array_fill_keys(self::all(), true);
        }

        return isset(self::$index[$signature]);
    }

    /**
     * Verifies at runtime that every CST node in `$tree` maps to a claimed MySQL grammar production.
     *
     * @throws RuntimeException When any CST node references an unknown or unclaimed production
     */
    public static function verifyTree(Node $tree, Productions $productions): void
    {
        $stack = [$tree];
        while ($stack !== []) {
            $node = array_pop($stack);
            $signature = $productions->signature($node);
            if (!self::isClaimed($signature)) {
                throw new RuntimeException('Unclaimed MySQL grammar production: ' . $signature);
            }
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    $stack[] = $child;
                }
            }
        }
    }
}
