<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\IndexHints;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\IndexMutationResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(IndexHints::class)]
#[UsesClass(IndexMutationResolver::class)]
#[UsesClass(MutationTableLookup::class)]
#[UsesClass(TableIndex::class)]
final class IndexHintsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerKnown(): iterable
    {
        yield 'index of the table' => ['SELECT * FROM t INDEXED BY T_U WHERE u = 1'];
        yield 'NOT INDEXED' => ['SELECT * FROM t NOT INDEXED'];
        yield 'no hint' => ['SELECT * FROM t'];
        yield 'index of the table after a join' => ['SELECT * FROM s, t INDEXED BY t_u'];
        yield 'a table the session does not hold' => ['WITH c AS (SELECT 1 AS a) SELECT * FROM c INDEXED BY x'];
    }

    #[DataProvider('providerKnown')]
    public function testAssertKnownAcceptsAHintSqliteAccepts(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', (new TableDefinition(['id', 'u'], [], ['id'], [], []))->withIndexes(['t_u' => new TableIndex('t_u', ['u'], false)]));
        $registry->register('s', (new TableDefinition(['id', 'v'], [], ['id'], [], []))->withIndexes(['s_v' => new TableIndex('s_v', ['v'], false)]));

        $this->expectNotToPerformAssertions();

        (new IndexHints($registry))->assertKnown(AnalyzedSql::against($sql, $registry), $sql);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerUnknown(): iterable
    {
        yield 'no index of the name' => ['SELECT * FROM t INDEXED BY missing', 'no such index: missing'];
        yield 'index of another table' => ['SELECT * FROM t INDEXED BY s_v', 'no such index: s_v'];
        yield 'quoted name' => ['SELECT * FROM t INDEXED BY "Missing"', 'no such index: Missing'];
        yield 'update' => ['UPDATE t INDEXED BY missing SET u = 1', 'no such index: missing'];
        yield 'delete' => ['DELETE FROM t INDEXED BY missing', 'no such index: missing'];
    }

    #[DataProvider('providerUnknown')]
    public function testAssertKnownRefusesAHintNamingNoIndexOfItsTable(string $sql, string $message): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', (new TableDefinition(['id', 'u'], [], ['id'], [], []))->withIndexes(['t_u' => new TableIndex('t_u', ['u'], false)]));
        $registry->register('s', (new TableDefinition(['id', 'v'], [], ['id'], [], []))->withIndexes(['s_v' => new TableIndex('s_v', ['v'], false)]));

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage($message);

        (new IndexHints($registry))->assertKnown(AnalyzedSql::against($sql, $registry), $sql);
    }
}
