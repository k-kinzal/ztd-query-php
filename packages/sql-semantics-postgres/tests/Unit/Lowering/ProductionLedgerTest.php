<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use function count;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\ProductionLedger;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;

#[CoversClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
final class ProductionLedgerTest extends TestCase
{
    public function testRolesCoversEveryProduction(): void
    {
        $roles = ProductionLedger::roles();

        self::assertGreaterThan(3000, count($roles));
        self::assertContainsOnlyInstancesOf(ProductionRole::class, $roles);
    }

    public function testRoleOfLooksUpKnownAndUnknownSignatures(): void
    {
        $roles = ProductionLedger::roles();
        $first = array_key_first($roles);

        self::assertNotNull($first);
        self::assertSame($roles[$first], ProductionLedger::roleOf($first));
        self::assertNull(ProductionLedger::roleOf('nonexistent -> production'));
    }

    public function testVerifyTreeSucceedsForParsedStatement(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');
        $tree = $parser->parse('SELECT 1');
        $productions = Productions::load(dirname(__DIR__, 3) . '/resources/productions/pg-17.2.php');

        ProductionLedger::verifyTree($tree, $productions);
        self::assertSame('SELECT 1', $tree->toString());
    }
}
