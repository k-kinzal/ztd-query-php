<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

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
}
