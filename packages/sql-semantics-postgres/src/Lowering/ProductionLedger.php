<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\DatabaseAndReplicationProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\PrivilegeAndRoleProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\SessionAndMaintenanceProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\StatementDispatchAndExplainProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\TransactionAndCursorProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Ddl\RoutineAndMetadataDdlProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Ddl\SchemaObjectDdlProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Ddl\TableDdlProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Dml\DmlAndCopyProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\IdentifierAndKeywordProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\RestrictedBareLabelProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\TypeAndLiteralProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\UnreservedBareLabelProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\UnreservedKeywordProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Query\ExpressionProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Query\FunctionAndXmlJsonProductions;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Query\SelectAndFromProductions;

/**
 * Explicit 100% production coverage ledger for all shipped PostgreSQL grammar releases.
 *
 * @visibility SqlSemantics\Platform\PostgreSql
 */
final class ProductionLedger
{
    /**
     * @var array<string, ProductionRole>|null
     */
    private static ?array $cache = null;

    /**
     * Returns the complete map from every PostgreSQL grammar production signature to its semantic role.
     *
     * @return array<string, ProductionRole>
     */
    public static function roles(): array
    {
        return self::$cache ??= [
            ...DatabaseAndReplicationProductions::ROLES,
            ...PrivilegeAndRoleProductions::ROLES,
            ...SessionAndMaintenanceProductions::ROLES,
            ...StatementDispatchAndExplainProductions::ROLES,
            ...TransactionAndCursorProductions::ROLES,
            ...RoutineAndMetadataDdlProductions::ROLES,
            ...SchemaObjectDdlProductions::ROLES,
            ...TableDdlProductions::ROLES,
            ...DmlAndCopyProductions::ROLES,
            ...IdentifierAndKeywordProductions::ROLES,
            ...RestrictedBareLabelProductions::ROLES,
            ...TypeAndLiteralProductions::ROLES,
            ...UnreservedBareLabelProductions::ROLES,
            ...UnreservedKeywordProductions::ROLES,
            ...ExpressionProductions::ROLES,
            ...FunctionAndXmlJsonProductions::ROLES,
            ...SelectAndFromProductions::ROLES,
        ];
    }

    /**
     * Returns the assigned role for a single production signature, or null if unclaimed.
     */
    public static function roleOf(string $signature): ?ProductionRole
    {
        return self::roles()[$signature] ?? null;
    }

    /**
     * Verifies that every CST node in `$tree` is explicitly claimed by the 4-role production ledger.
     *
     * @throws RuntimeException When an unclaimed grammar production is encountered
     */
    public static function verifyTree(Node $tree, Productions $productions): void
    {
        $roles = self::roles();
        $stack = [$tree];
        while ($stack !== []) {
            $node = array_pop($stack);
            $sig = $productions->signature($node);
            if (!isset($roles[$sig])) {
                throw new RuntimeException('Unclaimed PostgreSQL production: ' . $sig);
            }
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    $stack[] = $child;
                }
            }
        }
    }
}
