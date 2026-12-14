<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlterActions;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlteredTable;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\DropTablesMutation;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\MySql\Shadow\Resolution\TableMutationResolver;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\Table\CreateTableAsSelectMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableLikeMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableMutation;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(TableMutationResolver::class)]
#[UsesClass(MutationTableLookup::class)]
#[UsesClass(AlterActions::class)]
#[UsesClass(AlteredTable::class)]
#[UsesClass(AlterTableMutation::class)]
#[UsesClass(DropTablesMutation::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(MySqlIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlteredChecks::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
#[UsesClass(\ZtdQuery\Exception\TableAlreadyExistsException::class)]
final class TableMutationResolverTest extends TestCase
{
    public function testResolveCreateTableDeclaresTheTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'CREATE TABLE orders (id INT PRIMARY KEY, total DECIMAL(10,2))';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::assertEquals(
            new CreateTableMutation('orders', (new MySqlSchemaParser())->parse($sql), $registry, $sql),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql),
        );
    }

    public function testResolveCreateTableIfNotExistsAcceptsATableThatExists(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'CREATE TABLE IF NOT EXISTS users (id INT, name TEXT)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::assertEquals(
            new CreateTableMutation('users', (new MySqlSchemaParser())->parse($sql), $registry, $sql, true),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql),
        );
    }

    public function testResolveCreateTableRejectsATableThatExists(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $sql = 'CREATE TABLE users (id INT)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(\ZtdQuery\Exception\TableAlreadyExistsException::class);
        self::expectExceptionMessage("Table 'users' already exists.");

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
    }

    public function testResolveCreateTableLikeCopiesTheSourceTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'CREATE TABLE users_copy LIKE users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        $mutation = (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
        self::assertInstanceOf(CreateTableLikeMutation::class, $mutation);
        $mutation->apply(new ShadowStore(), []);

        self::assertSame('users_copy', $mutation->tableName());
        self::assertSame($definition->columns, $registry->get('users_copy')->columns ?? null);
        self::assertSame($definition->primaryKeys, $registry->get('users_copy')->primaryKeys ?? null);
    }

    public function testResolveCreateTableLikeRejectsAnUnknownSource(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $sql = 'CREATE TABLE users_copy LIKE missing';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('missing');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
    }

    #[TestWith(['CREATE TABLE users LIKE missing'])]
    #[TestWith(['CREATE TABLE IF NOT EXISTS users LIKE missing'])]
    public function testResolveCreateTableLikeRejectsAnUnknownSourceBeforeATargetThatExists(string $sql): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectExceptionObject(new UnknownSchemaException($sql, 'missing', 'table'));

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
    }

    public function testResolveCreateTableAsSelectDeclaresTheColumnsTheQueryReturns(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'CREATE TABLE names AS SELECT id, name AS label FROM users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::assertEquals(
            new CreateTableAsSelectMutation('names', ['id', 'label'], $registry, new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR')),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql),
        );
    }

    public function testResolveCreateTableAsSelectRefusesColumnDefinitions(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'CREATE TABLE ids (extra INT) AS SELECT id FROM users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('CREATE TABLE ... AS SELECT with column definitions');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
    }

    public function testResolveDropTableOfOneTableDropsIt(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $sql = 'DROP TABLE users';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::assertEquals(
            new DropTableMutation('users', $registry, $sql),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql),
        );
    }

    public function testResolveDropTableOfSeveralTablesDropsEachInOrder(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $registry->register('orders', $definition);
        $sql = 'DROP TABLE IF EXISTS orders, missing, users';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::assertEquals(
            new DropTablesMutation([
                new DropTableMutation('orders', $registry, $sql, true),
                new DropTableMutation('missing', $registry, $sql, true),
                new DropTableMutation('users', $registry, $sql, true),
            ]),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql),
        );
    }

    public function testResolveDropTableRejectsAnUnknownTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $sql = 'DROP TABLE users, missing';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('missing');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql);
    }

    public function testResolveDropTableRejectsATableDroppedEarlier(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $registry->markRemoved('users');
        $sql = 'DROP TABLE users';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Table was removed from the virtual schema');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql);
    }

    public function testResolveTruncateEmptiesTheTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'TRUNCATE users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        self::assertEquals(
            new TruncateMutation('users'),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveTruncate($statement, $sql),
        );
    }

    public function testResolveTruncateRejectsATableDroppedEarlier(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $registry->markRemoved('users');
        $sql = 'TRUNCATE TABLE users';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Table was removed from the virtual schema');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveTruncate($statement, $sql);
    }

    public function testResolveTruncateRejectsAStatementWithoutATable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT 1');
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Cannot resolve table name');

        (new TableMutationResolver(new TableDefinitionRegistry(), $analyzer, new MySqlCastRenderer()))->resolveTruncate($statement, 'SELECT 1');
    }

    public function testResolveAlterTableReadsTheRowsTheChangedTableHolds(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE users ADD COLUMN age INT NOT NULL, RENAME COLUMN name TO full_name';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        $mutation = (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);

        self::assertSame('users', $mutation->tableName());
        self::assertSame(
            'SELECT `id` AS `id`, `name` AS `full_name`, CAST((0) AS SIGNED) AS `age` FROM `users` ORDER BY `users`.`id`',
            $mutation->resultSelect(),
        );
    }

    public function testResolveAlterTableRenamesTheTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $context = (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE users RENAME TO members';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        $mutation = (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
        $mutation->apply($store, [['id' => 1]]);

        self::assertSame('SELECT `id` AS `id` FROM `users` ORDER BY `users`.`id`', $mutation->resultSelect());
        self::assertSame(['members'], array_keys($registry->getAll()));
        self::assertSame(['members' => [['id' => 1]]], $store->getAll());
    }

    public function testResolveAlterTableRejectsAnUnknownTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE missing ADD COLUMN age INT';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('missing');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
    }

    public function testResolveAlterTableRejectsATableDroppedEarlier(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $registry->register('teams', $definition);
        $registry->markRemoved('users');
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE users ADD COLUMN age INT';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Table was removed from the virtual schema');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
    }

    public function testResolveAlterTableRefusesAnActionZtdDoesNotSimulate(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE users ADD INDEX idx_id (id)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Unsupported ALTER TABLE operation');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
    }

    public function testResolveAlterTableRejectsDroppingEveryColumn(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE solo (id INT)');
        self::assertNotNull($definition);
        $registry->register('solo', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE solo DROP COLUMN id';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('ALTER TABLE would remove every column');

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
    }

    public function testResolveAlterTableNumbersAnAddedCheckAfterTheHighestNumberTheTableHolds(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT, b INT, CONSTRAINT t_chk_2 CHECK (a > 0), CHECK (b > 0))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE t ADD CHECK (a < 100)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        $mutation = (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
        $mutation->apply(new ShadowStore(), []);

        self::assertSame(['t_chk_2', 't_chk_1', 't_chk_3'], array_map(static fn (\ZtdQuery\Schema\CheckConstraint $check): ?string => $check->name, $registry->get('t')->checkConstraints ?? []));
    }

    public function testResolveAlterTableRefusesRenamingAColumnACheckReads(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT CHECK (a > 0))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE t RENAME COLUMN a TO b';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(InvalidStatementException::class);
        self::expectExceptionMessage("Check constraint 't_chk_1' uses column 'a', hence column cannot be dropped or renamed.");

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql);
    }

    public function testResolveCreateTableRefusesAGeneratedCheckNameADeclaredOneTakes(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'CREATE TABLE t (a INT CHECK (a > 0), CONSTRAINT t_chk_1 CHECK (a < 9))';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        self::expectException(InvalidStatementException::class);
        self::expectExceptionMessage("Duplicate check constraint name 't_chk_1'.");

        (new TableMutationResolver(new TableDefinitionRegistry(), $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
    }

    public function testResolveCreateTableIfNotExistsOfATableThatExistsLeavesItsCheckNamesUnchecked(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $sql = 'CREATE TABLE IF NOT EXISTS t (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a < 9))';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql)->apply(new ShadowStore(), []);

        self::assertSame(['a'], $registry->get('t')?->columns);
    }

    public function testResolveCreateTableLikeRenamesTheCopiedChecksAfterTheNewTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT CHECK (a > 0), CONSTRAINT named CHECK (a < 9))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $sql = 'CREATE TABLE t2 LIKE t';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql)->apply(new ShadowStore(), []);

        self::assertSame(['t2_chk_1', 't2_chk_2'], array_map(static fn (\ZtdQuery\Schema\CheckConstraint $check): ?string => $check->name, $registry->get('t2')->checkConstraints ?? []));
        self::assertSame(['a < 9', 'a > 0'], array_map(static fn (\ZtdQuery\Schema\CheckConstraint $check): string => $check->expression, $registry->get('t2')->checkConstraints ?? []));
    }

    public function testResolveAlterTableRenamesTheGeneratedCheckNamesWithTheTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT CHECK (a > 0), CONSTRAINT kept CHECK (a < 9))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);
        $sql = 'ALTER TABLE t RENAME TO u';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveAlterTable($statement, $effect, $context, $sql)->apply(new ShadowStore(), []);

        self::assertSame(['u_chk_1', 'kept'], array_map(static fn (\ZtdQuery\Schema\CheckConstraint $check): ?string => $check->name, $registry->get('u')->checkConstraints ?? []));
    }

    #[TestWith(['CREATE TEMPORARY TABLE scratch (id INT)', true])]
    #[TestWith(['CREATE TEMPORARY TABLE IF NOT EXISTS scratch (id INT)', true])]
    #[TestWith(['CREATE TEMPORARY TABLE scratch LIKE users', true])]
    #[TestWith(['CREATE TEMPORARY TABLE scratch AS SELECT id FROM users', true])]
    #[TestWith(['CREATE TABLE scratch (id INT)', false])]
    #[TestWith(['CREATE TABLE scratch LIKE users', false])]
    #[TestWith(['CREATE TABLE scratch AS SELECT id FROM users', false])]
    public function testResolveCreateTableCreatesATemporaryTableOnlyForCreateTemporaryTable(string $sql, bool $temporary): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition, true);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql)->apply(new ShadowStore(), [['id' => 1]]);

        self::assertSame([true, $temporary], [$registry->has('scratch'), $registry->isTemporary('scratch')]);
    }

    public function testResolveDropTableOfATemporaryTableDropsOnlyATemporaryTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('scratch', $definition, true);
        $registry->register('users', $definition);
        $sql = 'DROP TEMPORARY TABLE IF EXISTS scratch, users';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::assertEquals(
            new DropTablesMutation([
                new DropTableMutation('scratch', $registry, $sql, true, true),
                new DropTableMutation('users', $registry, $sql, true, true),
            ]),
            (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql),
        );
    }

    #[TestWith(['DROP TEMPORARY TABLE users', 'users'])]
    #[TestWith(['DROP TEMPORARY TABLE scratch, users', 'users'])]
    #[TestWith(['DROP TEMPORARY TABLE dropped', 'dropped'])]
    #[TestWith(['DROP TEMPORARY TABLE missing', 'missing'])]
    public function testResolveDropTableOfATemporaryTableRejectsATableThatIsNotTemporaryAsUnknown(string $sql, string $table): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('scratch', $definition, true);
        $registry->register('users', $definition);
        $registry->register('dropped', $definition);
        $registry->markRemoved('dropped');
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        $this->expectExceptionObject(new UnknownSchemaException($sql, $table, 'table'));

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql);
    }

    #[TestWith(['DROP TEMPORARY TABLE scratch', true])]
    #[TestWith(['DROP TEMPORARY TABLE IF EXISTS scratch, users', true])]
    #[TestWith(['DROP TABLE scratch', false])]
    #[TestWith(['DROP TABLE IF EXISTS scratch', false])]
    public function testDropsTemporaryTablesAnswersWhetherTheStatementSaysTemporary(string $sql, bool $temporary): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($temporary, TableMutationResolver::dropsTemporaryTables($statement));
    }

    #[TestWith(['CREATE TEMPORARY TABLE users (v INT)'])]
    #[TestWith(['CREATE TEMPORARY TABLE users LIKE other'])]
    #[TestWith(['CREATE TEMPORARY TABLE users AS SELECT id AS v FROM users'])]
    public function testResolveCreateTableCreatesATemporaryTableThatHidesTheTableOfItsName(string $sql): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        $other = (new MySqlSchemaParser())->parse('CREATE TABLE other (v INT)');
        self::assertNotNull($users);
        self::assertNotNull($other);
        $registry->register('users', $users);
        $registry->register('other', $other);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $context = (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql)->apply($store, []);
        $whileHidden = [$registry->isTemporary('users'), $registry->get('users')?->columns, $store->get('users')];
        $registry->markRemoved('users');
        $store->reveal('users');

        self::assertSame([true, ['v'], []], $whileHidden);
        self::assertSame([$users, [['id' => 1]]], [$registry->get('users'), $store->get('users')]);
    }

    #[TestWith(['CREATE TABLE t (id INT, v INT)'])]
    #[TestWith(['CREATE TABLE t LIKE other'])]
    #[TestWith(['CREATE TABLE t AS SELECT id, v FROM other'])]
    public function testResolveCreateTableCreatesATableUnderTheTemporaryTableOfItsName(string $sql): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $temporary = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT)');
        $other = (new MySqlSchemaParser())->parse('CREATE TABLE other (id INT, v INT)');
        self::assertNotNull($temporary);
        self::assertNotNull($other);
        $registry->register('t', $temporary, true);
        $registry->register('other', $other);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql)->apply(new ShadowStore(), []);
        $whileHidden = $registry->get('t');
        $registry->markRemoved('t');

        self::assertSame($temporary, $whileHidden);
        self::assertSame([['id', 'v'], false], [$registry->get('t')?->columns, $registry->isTemporary('t')]);
    }

    #[TestWith(['CREATE TABLE users (id INT)'])]
    #[TestWith(['CREATE TEMPORARY TABLE users (id INT)'])]
    #[TestWith(['CREATE TABLE users LIKE other'])]
    #[TestWith(['CREATE TEMPORARY TABLE users AS SELECT v FROM other'])]
    public function testResolveCreateTableRefusesANameATableOfTheSameKindHas(string $sql): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        $other = (new MySqlSchemaParser())->parse('CREATE TABLE other (v INT)');
        self::assertNotNull($definition);
        self::assertNotNull($other);
        $registry->register('users', $definition);
        $registry->register('users', $definition, true);
        $registry->register('other', $other);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $effect = $statement->schemaEffects()[0] ?? null;
        self::assertNotNull($effect);

        $this->expectException(\ZtdQuery\Exception\TableAlreadyExistsException::class);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveCreateTable($statement, $effect, $sql);
    }

    #[TestWith(['DROP TABLE users'])]
    #[TestWith(['DROP TEMPORARY TABLE users'])]
    public function testResolveDropTableDropsTheTemporaryTableBeforeTheTableItHides(string $sql): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        $temporary = (new MySqlSchemaParser())->parse('CREATE TABLE users (v INT)');
        self::assertNotNull($users);
        self::assertNotNull($temporary);
        $registry->register('users', $users);
        $registry->register('users', $temporary, true);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->hide('users');
        $store->set('users', [['v' => 9]]);
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        (new TableMutationResolver($registry, $analyzer, new MySqlCastRenderer()))->resolveDropTable($statement, $sql)->apply($store, []);

        self::assertSame([$users, false, [['id' => 1]]], [$registry->get('users'), $registry->isTemporary('users'), $store->get('users')]);
    }

    public function testWithoutOtherTablesOfLeavesOutTheTablesOfTheNewName(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT)');
        self::assertNotNull($definition);
        $registry->register('source', $definition);
        $registry->register('target', $definition, true);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        self::assertNotNull($context);

        $renamed = TableMutationResolver::withoutOtherTablesOf($context, 'source', 'target');
        $kept = TableMutationResolver::withoutOtherTablesOf($context, 'source', 'source');

        self::assertSame(['source'], array_map(static fn (\SqlSemantics\Schema\TableDeclaration $table): string => $table->name->name, $renamed->catalog->tables));
        self::assertSame($context, $kept);
    }
}
