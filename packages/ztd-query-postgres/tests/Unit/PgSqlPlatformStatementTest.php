<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\Postgres\PgSqlPlatform;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Pins statements that the platform read as text and misread, through the rewriter the platform creates.
 */
#[CoversNothing]
final class PgSqlPlatformStatementTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: QueryKind, 2?: string}>
     */
    public static function providerStatements(): iterable
    {
        yield '#459 TABLE statement' => ['TABLE items', QueryKind::READ];
        yield 'TABLE ONLY statement' => ['TABLE ONLY items', QueryKind::READ];
        yield 'TABLE statement in a derived table' => ['SELECT * FROM (TABLE items) AS t', QueryKind::READ];
        yield 'standalone VALUES' => ["VALUES (1, 'a')", QueryKind::READ, "VALUES (1, 'a')"];
        yield 'unquoted table name folded to lower case' => ['SELECT * FROM ITEMS', QueryKind::READ];
        yield 'WITH inside a subquery' => ['SELECT * FROM items WHERE EXISTS (WITH c AS (SELECT 1) SELECT * FROM c)', QueryKind::READ];
        yield 'INSERT with a dollar-quoted value holding a row separator' => ['INSERT INTO items (id, label) VALUES (4, $$a), (b$$)', QueryKind::WRITE_SIMULATED];
        yield 'upsert reading the target through its alias' => ["INSERT INTO items AS t VALUES (1, 1, 'dup') ON CONFLICT (id) DO UPDATE SET label = t.label || '!'", QueryKind::WRITE_SIMULATED];
        yield 'UPDATE to DEFAULT' => ['UPDATE items SET value = DEFAULT WHERE id = 1', QueryKind::WRITE_SIMULATED];
    }

    #[DataProvider('providerStatements')]
    public function testRewritesTheStatementAgainstTheSession(string $sql, QueryKind $kind, string $reads = 'first'): void
    {
        $plan = $this->rewriter()->rewrite($sql);

        self::assertSame($kind, $plan->kind());
        self::assertStringContainsString($reads, $plan->sql());
    }

    public function testRefusesAnUpdateOfAnUnknownColumn(): void
    {
        $this->expectException(InvalidStatementException::class);

        $this->rewriter()->rewrite('UPDATE items SET nope = 1');
    }

    /**
     * Returns a rewriter of a session holding the table items and one of its rows.
     */
    private function rewriter(): SqlRewriter
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('items', new TableDefinition(
            ['id', 'value', 'label'],
            ['id' => 'INTEGER', 'value' => 'INTEGER', 'label' => 'VARCHAR(80)'],
            ['id'],
            ['id'],
            [],
            [
                'id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'),
                'value' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'),
                'label' => new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR(80)'),
            ],
        ));
        $store = new ShadowStore();
        $store->set('items', [['id' => 1, 'value' => -2, 'label' => 'first']]);

        return (new PgSqlPlatform())->createRewriter($store, $registry, new ViewDefinitionSet());
    }
}
