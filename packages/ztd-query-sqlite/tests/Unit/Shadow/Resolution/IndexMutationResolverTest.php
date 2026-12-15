<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\IndexMutationResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\IndexNames;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\ColumnNames;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinition;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\Table\CreateIndexMutation;
use ZtdQuery\Shadow\Mutation\Table\DropIndexMutation;
use ZtdQuery\Shadow\Mutation\Table\UnchangedSchemaMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(IndexMutationResolver::class)]
#[UsesClass(ColumnNames::class)]
#[UsesClass(IndexNames::class)]
#[UsesClass(MutationTableLookup::class)]
#[UsesClass(TableIndex::class)]
#[UsesClass(CreateIndexMutation::class)]
#[UsesClass(DropIndexMutation::class)]
#[UsesClass(UnchangedSchemaMutation::class)]
final class IndexMutationResolverTest extends TestCase
{
    public function testResolveCreateIndexDeclaresTheIndexOverTheColumnsAsTheTableSpellsThem(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'Code', 'v'], [], ['id'], [], []));
        [, $effect] = AnalyzedSql::effect('CREATE UNIQUE INDEX t_code ON T ("CODE" DESC, v)');

        $mutation = (new IndexMutationResolver($registry))->resolveCreateIndex($effect, 'sql');
        $mutation->apply(new ShadowStore(), []);

        self::assertInstanceOf(CreateIndexMutation::class, $mutation);
        self::assertEquals(new TableIndex('t_code', ['Code', 'v'], true), $registry->get('t')?->index('t_code'));
    }

    public function testResolveCreateIndexIfNotExistsOfAnIndexThatExistsChangesNothingWhateverItsColumns(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', (new TableDefinition(['id', 'u'], [], ['id'], [], []))->withIndexes(['i' => new TableIndex('i', ['u'], false)]));
        [, $effect] = AnalyzedSql::effect('CREATE INDEX IF NOT EXISTS I ON t (missing)');

        self::assertInstanceOf(UnchangedSchemaMutation::class, (new IndexMutationResolver($registry))->resolveCreateIndex($effect, 'sql'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerRefusals(): iterable
    {
        yield 'no table, even with IF NOT EXISTS' => ['CREATE INDEX IF NOT EXISTS j ON missing (u)', 'no such table: main.missing'];
        yield 'index of the name' => ['CREATE INDEX i ON t (u)', 'index i already exists'];
        yield 'table of the name' => ['CREATE INDEX IF NOT EXISTS T ON t (u)', 'there is already a table named T'];
        yield 'view of the name' => ['CREATE INDEX v ON t (u)', 'there is already a table named v'];
        yield 'reserved name' => ['CREATE INDEX sqlite_j ON t (u)', 'object name reserved for internal use: sqlite_j'];
        yield 'virtual table' => ['CREATE INDEX j ON f (a)', 'virtual tables may not be indexed'];
        yield 'view' => ['CREATE INDEX j ON V (a)', 'views may not be indexed'];
        yield 'view, after the names' => ['CREATE INDEX i ON v (a)', 'index i already exists'];
        yield 'no column' => ['CREATE INDEX j ON t (missing)', 'no such column: missing'];
        yield 'rowid' => ['CREATE INDEX j ON t (rowid)', 'no such column: rowid'];
    }

    #[DataProvider('providerRefusals')]
    public function testResolveCreateIndexRefusesWhatSqliteRefuses(string $sql, string $message): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', (new TableDefinition(['id', 'u'], [], ['id'], [], []))->withIndexes(['i' => new TableIndex('i', ['u'], false)]));
        $registry->register('f', new TableDefinition(['a'], [], [], [], [], virtual: true));
        $views = new ViewDefinitionSet();
        $views->register('v', new ViewDefinition('SELECT 1', []));
        [, $effect] = AnalyzedSql::effect($sql);

        try {
            (new IndexMutationResolver($registry, $views))->resolveCreateIndex($effect, $sql);
            self::fail('The index was resolved.');
        } catch (InvalidStatementException $refusal) {
            self::assertSame($message, $refusal->databaseError()?->message);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerNotSimulated(): iterable
    {
        yield 'expression' => ['CREATE INDEX j ON t (lower(u))'];
        yield 'collation' => ['CREATE INDEX j ON t (u COLLATE NOCASE)'];
        yield 'partial' => ['CREATE UNIQUE INDEX j ON t (u) WHERE u > 0'];
        yield 'schema-qualified' => ['CREATE INDEX main.j ON t (u)'];
    }

    #[DataProvider('providerNotSimulated')]
    public function testResolveCreateIndexRefusesAsNotSimulatedAnIndexItCannotModel(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'u'], [], ['id'], [], []));
        [, $effect] = AnalyzedSql::effect($sql);

        $this->expectException(UnsupportedSqlException::class);

        (new IndexMutationResolver($registry))->resolveCreateIndex($effect, $sql);
    }

    public function testResolveDropIndexDropsItFromTheTableThatHoldsIt(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', (new TableDefinition(['id', 'u'], [], ['id'], [], []))->withIndexes(['i' => new TableIndex('i', ['u'], false)]));
        [, $effect] = AnalyzedSql::effect('DROP INDEX I');

        $mutation = (new IndexMutationResolver($registry))->resolveDropIndex($effect, 'sql');

        self::assertInstanceOf(DropIndexMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveDropIndexIfExistsOfNoIndexChangesNothing(): void
    {
        [, $effect] = AnalyzedSql::effect('DROP INDEX IF EXISTS i');

        self::assertInstanceOf(UnchangedSchemaMutation::class, (new IndexMutationResolver(new TableDefinitionRegistry()))->resolveDropIndex($effect, 'sql'));
    }

    public function testResolveDropIndexRefusesNoIndex(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id'], [], ['id'], [], []));
        [, $effect] = AnalyzedSql::effect('DROP INDEX t');

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage('no such index: t');

        (new IndexMutationResolver($registry))->resolveDropIndex($effect, 'sql');
    }

    public function testResolveDropIndexRefusesASchemaQualifiedNameAsNotSimulated(): void
    {
        [, $effect] = AnalyzedSql::effect('DROP INDEX main.i');

        $this->expectException(UnsupportedSqlException::class);

        (new IndexMutationResolver(new TableDefinitionRegistry()))->resolveDropIndex($effect, 'sql');
    }

    public function testIndexIsNotUniqueUnlessDeclaredSo(): void
    {
        $definition = new TableDefinition(['id', 'u'], [], ['id'], [], []);
        [, $effect] = AnalyzedSql::effect('CREATE INDEX j ON t (U)');
        self::assertNotNull($effect->index);

        self::assertEquals(new TableIndex('j', ['u'], false), (new IndexMutationResolver(new TableDefinitionRegistry()))->index($effect->index, $definition, 'sql'));
    }

    public function testNamesTableOrViewComparesNamesInAnyCase(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('Users', new TableDefinition(['id'], [], [], [], []));
        $views = new ViewDefinitionSet();
        $views->register('Active', new ViewDefinition('SELECT 1', []));
        $resolver = new IndexMutationResolver($registry, $views);

        self::assertTrue($resolver->namesTableOrView('users'));
        self::assertTrue($resolver->namesTableOrView('ACTIVE'));
        self::assertFalse($resolver->namesTableOrView('orders'));
    }

    public function testRefusalCarriesSqlitesMessage(): void
    {
        $refusal = IndexMutationResolver::refusal('sql', 'unknown_index', 'no such index: i');

        self::assertSame('unknown_index', $refusal->getReason());
        $error = $refusal->databaseError();
        self::assertNotNull($error);
        self::assertSame('HY000', $error->sqlState);
        self::assertSame('no such index: i', $error->message);
    }
}
