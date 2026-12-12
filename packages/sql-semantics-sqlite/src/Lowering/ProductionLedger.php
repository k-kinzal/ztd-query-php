<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\ExpressionAndIdentifierProductions;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\QueryAndDmlProductions;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\SchemaAndControlProductions;

/**
 * Closed 4-role ledger claiming 100% of shipped SQLite grammar productions.
 *
 * @visibility SqlSemantics\Platform\Sqlite
 */
final class ProductionLedger
{
    /**
     * @var array<string, ProductionRole>|null
     */
    private static ?array $roles = null;

    /**
     * Returns the complete signature-to-role map across all grammar domains.
     *
     * @return array<string, ProductionRole>
     */
    public static function all(): array
    {
        return self::$roles ??= QueryAndDmlProductions::ROLES
            + ExpressionAndIdentifierProductions::ROLES
            + SchemaAndControlProductions::ROLES;
    }

    /**
     * Returns the semantic role for an exact production signature.
     *
     * @throws RuntimeException When the production signature is not claimed in the ledger
     */
    public static function roleOf(string $signature): ProductionRole
    {
        $all = self::all();
        if (!isset($all[$signature])) {
            throw new RuntimeException('Unclaimed SQLite grammar production: ' . $signature);
        }

        return $all[$signature];
    }

    /**
     * Verifies that every CST node in the parse tree maps to a claimed production role.
     *
     * @throws RuntimeException When any CST node references an unknown or unclaimed production
     */
    public static function verifyTree(Node $tree, Productions $productions): void
    {
        $stack = [$tree];
        while ($stack !== []) {
            $node = array_pop($stack);
            self::roleOf($productions->signature($node));
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    $stack[] = $child;
                }
            }
        }
    }
}
