<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Upsert\UpsertExpressions;
use ZtdQuery\Platform\MySql\Shadow\Resolution\InsertMutationResolver;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\UpsertColumnSource;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertExpressionKind;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(InsertMutationResolver::class)]
#[UsesClass(MutationTableLookup::class)]
#[UsesClass(UpsertExpressions::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting::class)]
#[UsesClass(MySqlWritePolicy::class)]
final class InsertMutationResolverTest extends TestCase
{
    public function testResolveInsertValidatesTheConstraintsOfAPlainInsert(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new InsertMutation('users', [], false, $definition, $sql, true, $definition->candidateKeys(), policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false)),
            (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql),
        );
    }

    public function testResolveInsertDecidesTheRowsOfAnInsertThatLeavesAColumnOutByTheMySqlWritePolicy(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'INSERT INTO users (id) VALUES (1)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new InsertMutation('users', [], false, $definition, $sql, true, $definition->candidateKeys(), policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false)),
            (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql),
        );
    }

    public function testResolveInsertIgnoreLeavesOutRowsThatCollideOnTheKeysOrBreakACheck(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(50) UNIQUE)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT IGNORE INTO users VALUES (1, 'a@example.com')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new InsertMutation('users', ['id'], true, $definition, $sql, false, $definition->candidateKeys(), leavesOutBrokenRows: true, policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, true)),
            (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql),
        );
    }

    public function testResolveInsertOfAReplaceReplacesRowsThatCollideOnTheKeys(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(50) UNIQUE)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "REPLACE INTO users VALUES (1, 'a@example.com')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new ReplaceMutation('users', ['id'], $definition->candidateKeys(), policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false)),
            (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql),
        );
    }

    public function testResolveInsertDecidesTheRowsOfAReplaceThatLeavesAColumnOutByTheMySqlWritePolicy(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL, score INT NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'REPLACE INTO users (id, name, score) VALUES (1, DEFAULT, 5)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new ReplaceMutation('users', ['id'], $definition->candidateKeys(), policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false)),
            (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql),
        );
    }

    public function testResolveInsertOfAnUpsertResolvesTheUpsert(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'INSERT INTO users VALUES (1, 2) ON DUPLICATE KEY UPDATE score = 7';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new UpsertMutation('users', ['id'], ['score'], ['score' => UpsertExpression::literal(7)], $definition->candidateKeys(), databaseEvaluated: true, updateSqlValues: ['score' => '7'], tableDefinition: $definition, sql: $sql, policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false)),
            (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql),
        );
    }

    public function testResolveInsertRejectsATableDroppedInTheSession(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $sql = 'INSERT INTO users VALUES (1)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $registry->markRemoved('users');

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Table was removed from the virtual schema');

        (new InsertMutationResolver($registry))->resolveInsert($statement, $insert, $sql);
    }

    public function testResolveUpsertReadsEachAssignmentUnderTheDeclaredColumnName(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, Score INT, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users VALUES (1, 2, 'a') ON DUPLICATE KEY UPDATE score = score + VALUES(score), name = CONCAT(name, '!')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new UpsertMutation(
                'users',
                ['id'],
                ['Score', 'name'],
                ['Score' => UpsertExpression::binary(
                    UpsertExpressionKind::Add,
                    UpsertExpression::column(UpsertColumnSource::Existing, 'Score'),
                    UpsertExpression::column(UpsertColumnSource::Incoming, 'Score'),
                )],
                $definition->candidateKeys(),
                databaseEvaluated: true,
                updateSqlValues: ['Score' => 'score + VALUES(score)', 'name' => "CONCAT(name, '!')"],
                tableDefinition: $definition,
                sql: $sql,
                policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false),
            ),
            (new InsertMutationResolver($registry))->resolveUpsert($statement, $insert, 'users', $sql),
        );
    }

    public function testResolveUpsertWithoutAKeyIsEvaluatedByZtd(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE logs (id INT, score INT)');
        self::assertNotNull($definition);
        $registry->register('logs', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'INSERT INTO logs VALUES (1, 2) ON DUPLICATE KEY UPDATE score = score * 2';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new UpsertMutation(
                'logs',
                [],
                ['score'],
                ['score' => UpsertExpression::binary(UpsertExpressionKind::Multiply, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(2))],
                $definition->candidateKeys(),
                updateSqlValues: ['score' => 'score * 2'],
                tableDefinition: $definition,
                sql: $sql,
                policy: MySqlWritePolicy::of($registry, 'logs', $definition, $sql, false),
            ),
            (new InsertMutationResolver($registry))->resolveUpsert($statement, $insert, 'logs', $sql),
        );
    }

    public function testResolveUpsertRejectsAnExpressionZtdCannotEvaluateWithoutAKey(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE logs (id INT, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('logs', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO logs VALUES (1, 'a') ON DUPLICATE KEY UPDATE name = CONCAT(name, '!')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Unsupported UPSERT expression');

        (new InsertMutationResolver($registry))->resolveUpsert($statement, $insert, 'logs', $sql);
    }

    public function testResolveUpsertOfAnInsertWithoutAnUpsertIgnoresCollisions(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $sql = 'INSERT INTO users VALUES (1)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertEquals(
            new InsertMutation('users', ['id'], true, candidateKeys: $definition->candidateKeys(), policy: MySqlWritePolicy::of($registry, 'users', $definition, $sql, false)),
            (new InsertMutationResolver($registry))->resolveUpsert($statement, $insert, 'users', $sql),
        );
    }

    public function testCandidateKeysAreThePrimaryAndUniqueKeysOfTheTable(): void
    {
        $definition = new TableDefinition(['id', 'email'], ['id' => 'INT', 'email' => 'TEXT'], ['id'], ['id'], ['uk_email' => ['email']]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', $definition);
        $resolver = new InsertMutationResolver($registry);

        self::assertEquals($definition->candidateKeys(), $resolver->candidateKeys('users'));
        self::assertNull($resolver->candidateKeys('missing'));
    }

    public function testReadReturnsAnExpressionZtdCanEvaluate(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 2';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);
        $resolver = new InsertMutationResolver(new TableDefinitionRegistry());

        self::assertEquals(UpsertExpression::literal(2), $resolver->read($expressions, UpsertExpression::literal(2), false, $sql));
        self::assertNull($resolver->read($expressions, null, true, $sql));
    }

    public function testReadRejectsAnExpressionNeitherZtdNorTheDatabaseEvaluates(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id) VALUES (1) ON DUPLICATE KEY UPDATE id = ABS(id)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Unsupported UPSERT expression');

        (new InsertMutationResolver(new TableDefinitionRegistry()))->read(new UpsertExpressions($statement, $upsert, 'users', $sql), null, false, $sql);
    }

    public function testColumnNameReturnsTheSpellingTheTableDeclares(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'Score'], ['id' => 'INT', 'Score' => 'INT'], ['id'], ['id'], []));
        $resolver = new InsertMutationResolver($registry);

        self::assertSame('Score', $resolver->columnName('users', 'SCORE'));
        self::assertSame('missing', $resolver->columnName('users', 'missing'));
        self::assertSame('score', $resolver->columnName('unknown', 'score'));
    }
}
