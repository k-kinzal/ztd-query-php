<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart01;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart02;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart03;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart04;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart05;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart06;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart07;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart08;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart09;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart10;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart11;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart12;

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
            ...LedgerPart01::ROLES,
            ...LedgerPart02::ROLES,
            ...LedgerPart03::ROLES,
            ...LedgerPart04::ROLES,
            ...LedgerPart05::ROLES,
            ...LedgerPart06::ROLES,
            ...LedgerPart07::ROLES,
            ...LedgerPart08::ROLES,
            ...LedgerPart09::ROLES,
            ...LedgerPart10::ROLES,
            ...LedgerPart11::ROLES,
            ...LedgerPart12::ROLES,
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
