<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(StatementValidator::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(TokenDecoder::class)]
#[UsesClass(DatabaseError::class)]
final class StatementValidatorTest extends TestCase
{
    public function testAssertKnownTablesAcceptsAReadOfKnownTables(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT nope FROM users', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $validator = new StatementValidator();
        $validator->assertKnownTables($statement, 'SELECT nope FROM users');

        self::assertSame([DiagnosticCode::UnknownColumn], array_map(static fn (Diagnostic $error): DiagnosticCode => $error->code, $validator->errors($statement)));
    }

    public function testAssertKnownTablesRejectsAnUnknownTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT * FROM users JOIN missing ON 1';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new UnknownSchemaException($sql, 'missing', 'table'));

        (new StatementValidator())->assertKnownTables($statement, $sql);
    }

    #[TestWith(['WITH RECURSIVE users AS (TABLE users) DELETE FROM users', 'invalid_recursion', "Recursive Common Table Expression 'users' should contain a UNION."])]
    #[TestWith(["WITH RECURSIVE users AS (SELECT * FROM users) UPDATE users SET name = 'x'", 'invalid_recursion', "Recursive Common Table Expression 'users' should contain a UNION."])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT id FROM r UNION ALL SELECT 1) DELETE FROM r', 'invalid_recursion', "Recursive Common Table Expression 'r' should have one or more non-recursive query blocks followed by one or more recursive ones."])]
    #[TestWith(['INSERT INTO users WITH RECURSIVE r AS (SELECT id, name FROM r) SELECT * FROM r', 'invalid_recursion', "Recursive Common Table Expression 'r' should contain a UNION."])]
    #[TestWith(['CREATE TABLE users LIKE users', 'duplicate_alias', "Not unique table/alias: 'users'."])]
    #[TestWith(['DELETE FROM missing WHERE id IN (SELECT 1 FROM users, users)', 'duplicate_alias', "Not unique table/alias: 'users'."])]
    public function testAssertValidRefusesTheErrorMySqlRaisesFirst(string $sql, string $reason, string $detail): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new InvalidStatementException($sql, $reason, $detail));

        (new StatementValidator())->assertValid($statement, $sql);
    }

    public function testAssertValidRefusesAnUnknownWrittenTableBeforeAnErrorMySqlFindsWhenItResolvesTheStatement(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'WITH RECURSIVE r AS (SELECT id FROM r) DELETE FROM missing WHERE id IN (SELECT id FROM r)';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new UnknownSchemaException($sql, 'missing', 'table'));

        (new StatementValidator())->assertValid($statement, $sql);
    }

    #[TestWith(['DELETE x FROM users', "Unknown table 'x' in MULTI DELETE"])]
    #[TestWith(['DELETE users FROM users AS u', "Unknown table 'users' in MULTI DELETE"])]
    #[TestWith(['DELETE `test`.`u`.* FROM users AS u', "Unknown table 'u' in MULTI DELETE"])]
    #[TestWith(['DELETE FROM `x``y` USING users', "Unknown table 'x`y' in MULTI DELETE"])]
    #[TestWith(['WITH c AS (SELECT 1 AS id) DELETE c FROM users', "Unknown table 'c' in MULTI DELETE"])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT id FROM r) DELETE r FROM users', "Unknown table 'r' in MULTI DELETE"])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT id FROM r) DELETE x FROM r', "Unknown table 'x' in MULTI DELETE"])]
    #[TestWith(['DELETE x FROM missing WHERE nope = 1', "Unknown table 'x' in MULTI DELETE"])]
    public function testAssertValidRefusesADeleteTargetNamingNoTableOfItsFromClauseAsMySql1109(string $sql, string $message): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        try {
            (new StatementValidator())->assertValid($statement, $sql);
            self::fail('The statement was not refused.');
        } catch (InvalidStatementException $refusal) {
            self::assertSame('unknown_delete_target', $refusal->getReason());
            self::assertEquals(new DatabaseError('42S02', 1109, $message), $refusal->databaseError());
        }
    }

    #[TestWith(['DELETE `x` FROM other', 'x'])]
    #[TestWith(['DELETE other, db.Y.* FROM other', 'Y'])]
    #[TestWith(['DELETE FROM `a``b` USING other', 'a`b'])]
    public function testUnknownDeleteTargetNamesTheTargetsTableWithoutItsDatabase(string $sql, string $name): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $validator = new StatementValidator();

        $refusal = $validator->unknownDeleteTarget($statement, $validator->errors($statement)[0], $sql);

        self::assertSame($sql, $refusal->getSql());
        self::assertSame('unknown_delete_target', $refusal->getReason());
        self::assertSame(sprintf("ZTD Invalid Statement: Unknown table '%s' in MULTI DELETE.", $name), $refusal->getMessage());
        self::assertEquals(new DatabaseError('42S02', 1109, sprintf("Unknown table '%s' in MULTI DELETE", $name)), $refusal->databaseError());
    }

    public function testAssertValidRefusesARepeatedAliasBeforeADeleteTargetNamingNoTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'DELETE x FROM users, users';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new InvalidStatementException($sql, 'duplicate_alias', "Not unique table/alias: 'users'."));

        (new StatementValidator())->assertValid($statement, $sql);
    }

    public function testAssertDeleteTargetsRefusesATargetNamingNoTableInASessionThatKnowsNoRelation(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'DELETE x FROM other';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        try {
            (new StatementValidator())->assertDeleteTargets($statement, $sql);
            self::fail('The statement was not refused.');
        } catch (InvalidStatementException $refusal) {
            self::assertEquals(new DatabaseError('42S02', 1109, "Unknown table 'x' in MULTI DELETE"), $refusal->databaseError());
        }
    }

    public function testAssertDeleteTargetsLeavesARepeatedAliasMySqlRaisesFirstToAssertValid(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'DELETE x FROM other, other';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        (new StatementValidator())->assertDeleteTargets($statement, $sql);

        self::assertSame([DiagnosticCode::DuplicateAlias, DiagnosticCode::UnknownDeleteTarget], array_map(static fn (Diagnostic $error): DiagnosticCode => $error->code, (new StatementValidator())->errors($statement)));
    }

    public function testAssertDeleteTargetsAcceptsATargetNamingATableOfTheStatement(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'DELETE o FROM other AS o';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        (new StatementValidator())->assertDeleteTargets($statement, $sql);

        self::assertSame([], (new StatementValidator())->errors($statement));
    }

    #[TestWith([DiagnosticCode::DuplicateAlias, 0])]
    #[TestWith([DiagnosticCode::UnknownDeleteTarget, 0])]
    #[TestWith([DiagnosticCode::UnknownTable, 1])]
    #[TestWith([DiagnosticCode::UnknownColumn, 2])]
    #[TestWith([DiagnosticCode::InvalidRecursion, 2])]
    #[TestWith([DiagnosticCode::NonUpdatableTarget, 2])]
    public function testStepAnswersTheStepOfMySqlsChecksThatRaisesAnError(DiagnosticCode $code, int $step): void
    {
        self::assertSame($step, StatementValidator::step($code));
    }

    public function testAssertValidAcceptsAStatementWithoutErrors(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze("UPDATE users SET name = 'a' WHERE id = 1", (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $validator = new StatementValidator();
        $validator->assertValid($statement, "UPDATE users SET name = 'a' WHERE id = 1");

        self::assertSame([], $validator->errors($statement));
    }

    public function testAssertValidRejectsAnUnknownTableUnderTheUnknownSchemaPolicy(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('DELETE FROM missing', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('Unknown table: missing');

        (new StatementValidator())->assertValid($statement, 'DELETE FROM missing');
    }

    #[TestWith(['UPDATE users SET nope = 1', 'unknown_column', "Unknown column 'nope'."])]
    #[TestWith(['UPDATE users, orders SET id = 1', 'ambiguous_column', "Column 'id' is ambiguous."])]
    #[TestWith(['INSERT INTO users (id, id) VALUES (1, 1)', 'duplicate_column', "Column 'id' specified twice."])]
    #[TestWith(['DELETE u FROM users u, orders u', 'duplicate_alias', "Not unique table/alias: 'u'."])]
    #[TestWith(['INSERT INTO users (id, label) VALUES (1, 2)', 'generated_column_write', "The value specified for generated column 'label' is not allowed."])]
    public function testAssertValidRejectsTheFirstError(string $sql, string $reason, string $detail): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), label VARCHAR(20) AS (UPPER(name)))');
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        self::assertNotNull($orders);
        $registry->register('users', $users);
        $registry->register('orders', $orders);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new InvalidStatementException($sql, $reason, $detail));

        (new StatementValidator())->assertValid($statement, $sql);
    }

    public function testAssertNoMissingTableAcceptsAnUnknownColumn(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT nope FROM users', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $validator = new StatementValidator();
        $validator->assertNoMissingTable($statement, 'SELECT nope FROM users');

        self::assertSame([DiagnosticCode::UnknownColumn], array_map(static fn (Diagnostic $error): DiagnosticCode => $error->code, $validator->errors($statement)));
    }

    public function testAssertNoMissingTableRejectsAnUnknownTableAsInvalid(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM missing', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage("ZTD Invalid Statement: Table 'missing' doesn't exist.");

        (new StatementValidator())->assertNoMissingTable($statement, 'SELECT * FROM missing');
    }

    public function testErrorsReturnsTheErrorDiagnosticsInOrder(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT a, b FROM users', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        self::assertSame(
            [[DiagnosticCode::UnknownColumn, "Unknown column 'a'."], [DiagnosticCode::UnknownColumn, "Unknown column 'b'."]],
            array_map(static fn (Diagnostic $error): array => [$error->code, $error->message], (new StatementValidator())->errors($statement)),
        );
    }

    public function testErrorsIsEmptyForAStatementInAnOpenContext(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT a FROM anything');
        self::assertNotNull($statement);

        self::assertSame([], (new StatementValidator())->errors($statement));
    }

    public function testMissingTableReturnsTheFirstTableThatResolvesToNothing(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM users, first_missing, second_missing', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        self::assertSame('first_missing', (new StatementValidator())->missingTable($statement));
    }

    public function testMissingTableIsEmptyWhenEveryTableResolves(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM users', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        self::assertSame('', (new StatementValidator())->missingTable($statement));
    }

    public function testAssertValidLeavesAMissingTableTheStatementOnlyReadsToTheDatabase(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'UPDATE users SET name = (SELECT MAX(x) FROM nosuch)';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $validator = new StatementValidator();

        $validator->assertValid($statement, $sql);

        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn (Diagnostic $error): DiagnosticCode => $error->code, $validator->errors($statement)));
    }

    public function testAssertValidRejectsAMissingWrittenTableUnderTheUnknownSchemaPolicy(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'UPDATE nosuch SET x = (SELECT MAX(id) FROM users)';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new UnknownSchemaException($sql, 'nosuch', 'table'));

        (new StatementValidator())->assertValid($statement, $sql);
    }

    public function testMissingTableWrittenOnlyReturnsTheMissingTableTheStatementWrites(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('DELETE w FROM read_missing r JOIN written_missing w ON r.id = w.id', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $validator = new StatementValidator();

        self::assertSame('written_missing', $validator->missingTable($statement, true));
        self::assertSame('read_missing', $validator->missingTable($statement));
    }

    public function testMissingTableWrittenOnlyLeavesOutAMissingInsertTarget(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('INSERT INTO nosuch (a) VALUES (1)', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $validator = new StatementValidator();

        self::assertSame('', $validator->missingTable($statement, true));
        self::assertSame('nosuch', $validator->missingTable($statement));
    }

    public function testAssertValidAcceptsAPlainInsertIntoAMissingTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO nosuch (a) VALUES (1)';
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $validator = new StatementValidator();

        $validator->assertValid($statement, $sql);

        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn (Diagnostic $error): DiagnosticCode => $error->code, $validator->errors($statement)));
    }

    #[TestWith(['INSERT INTO users (id) VALUES (1)'])]
    #[TestWith(['INSERT INTO users VALUES (1)'])]
    #[TestWith(['REPLACE INTO users VALUES (1)'])]
    #[TestWith(['UPDATE nosuch SET a = 1'])]
    public function testAssertInsertableAcceptsAKnownTarget(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        (new StatementValidator())->assertInsertable($statement, $sql);

        self::assertNotNull($statement->writeClauses()[0] ?? null);
    }

    #[TestWith(['INSERT INTO nosuch (a) VALUES (1)'])]
    #[TestWith(['INSERT INTO nosuch (a, b) VALUES (1, 2), (3, 4)'])]
    #[TestWith(['REPLACE INTO nosuch (a) VALUES (1)'])]
    #[TestWith(['INSERT IGNORE INTO nosuch (a) VALUES (1)'])]
    #[TestWith(['INSERT INTO nosuch (a) VALUES (1) ON DUPLICATE KEY UPDATE a = 2'])]
    #[TestWith(['INSERT INTO nosuch VALUES (1)'])]
    #[TestWith(['INSERT INTO nosuch (a) SELECT id FROM users'])]
    #[TestWith(['INSERT INTO nosuch SET a = 1'])]
    public function testAssertInsertableRejectsEveryFormIntoAMissingTableUnderTheUnknownSchemaPolicy(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('Unknown table: nosuch');

        (new StatementValidator())->assertInsertable($statement, $sql);
    }

    public function testAssertInsertableRejectsAnInsertInASessionThatKnowsNoRelation(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1)';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql, null);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('Unknown table: users');

        (new StatementValidator())->assertInsertable($statement, $sql, false);
    }

    public function testMissingTableWrittenOnlyIsEmptyWhenOnlyAReadTableIsMissing(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('DELETE FROM users WHERE id IN (SELECT id FROM read_missing)', (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $validator = new StatementValidator();

        self::assertSame('', $validator->missingTable($statement, true));
        self::assertSame('read_missing', $validator->missingTable($statement));
    }
}
