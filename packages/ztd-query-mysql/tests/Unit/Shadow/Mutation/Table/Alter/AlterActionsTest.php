<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Parser\Node;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlterActions;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\TableDefinition;

#[CoversClass(AlterActions::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
final class AlterActionsTest extends TestCase
{
    #[TestWith(['ALTER TABLE users ADD COLUMN age INT'])]
    #[TestWith(['ALTER TABLE users ADD COLUMN (a INT, b INT UNIQUE)'])]
    #[TestWith(['ALTER TABLE users ADD UNIQUE KEY uk_name (name)'])]
    #[TestWith(['ALTER TABLE users ADD PRIMARY KEY (id)'])]
    #[TestWith(['ALTER TABLE users ADD CONSTRAINT fk FOREIGN KEY (id) REFERENCES teams (id)'])]
    #[TestWith(['ALTER TABLE users ADD CHECK (id > 0)'])]
    #[TestWith(['ALTER TABLE users CHANGE name full_name VARCHAR(40)'])]
    #[TestWith(['ALTER TABLE users MODIFY name VARCHAR(40)'])]
    #[TestWith(['ALTER TABLE users DROP COLUMN email'])]
    #[TestWith(['ALTER TABLE users DROP email'])]
    #[TestWith(['ALTER TABLE users DROP PRIMARY KEY'])]
    #[TestWith(['ALTER TABLE users DROP FOREIGN KEY fk'])]
    #[TestWith(['ALTER TABLE users DROP CHECK chk'])]
    #[TestWith(['ALTER TABLE users DROP CONSTRAINT chk'])]
    #[TestWith(['ALTER TABLE users DROP INDEX uk_email'])]
    #[TestWith(['ALTER TABLE users DROP KEY UK_EMAIL'])]
    #[TestWith(["ALTER TABLE users ALTER COLUMN name SET DEFAULT 'x'"])]
    #[TestWith(['ALTER TABLE users ALTER name DROP DEFAULT'])]
    #[TestWith(['ALTER TABLE users RENAME COLUMN name TO full_name'])]
    #[TestWith(['ALTER TABLE users RENAME TO members'])]
    #[TestWith(['ALTER TABLE users RENAME members'])]
    public function testSupportsAnActionThatChangesColumnsKeysOrTheName(string $sql): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), email VARCHAR(50), UNIQUE KEY uk_email (email))');
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $item = $statement->tree()->find('alter_list_item')[0] ?? null;
        self::assertInstanceOf(Node::class, $item);

        self::assertTrue((new AlterActions(new TokenDecoder()))->supports(StatementTokens::children($item), $definition));
    }

    #[TestWith(['ALTER TABLE users ADD INDEX idx_name (name)'])]
    #[TestWith(['ALTER TABLE users ADD FULLTEXT INDEX ft_name (name)'])]
    #[TestWith(['ALTER TABLE users ADD COLUMN (a INT, INDEX idx_a (a))'])]
    #[TestWith(['ALTER TABLE users DROP INDEX idx_missing'])]
    #[TestWith(['ALTER TABLE users ALTER COLUMN name SET INVISIBLE'])]
    #[TestWith(['ALTER TABLE users ALTER INDEX uk_email INVISIBLE'])]
    #[TestWith(['ALTER TABLE users ALTER CHECK chk NOT ENFORCED'])]
    #[TestWith(['ALTER TABLE users RENAME INDEX uk_email TO uk_mail'])]
    #[TestWith(['ALTER TABLE users ORDER BY name'])]
    #[TestWith(['ALTER TABLE users CONVERT TO CHARACTER SET utf8mb4'])]
    #[TestWith(['ALTER TABLE users FORCE'])]
    public function testSupportsRefusesAnActionZtdDoesNotSimulate(string $sql): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), email VARCHAR(50), UNIQUE KEY uk_email (email))');
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $item = $statement->tree()->find('alter_list_item')[0] ?? null;
        self::assertInstanceOf(Node::class, $item);

        self::assertFalse((new AlterActions(new TokenDecoder()))->supports(StatementTokens::children($item), $definition));
    }

    public function testSupportsRefusesDroppingAnIndexOfAnUnknownTable(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('ALTER TABLE users DROP INDEX uk_email');
        self::assertNotNull($statement);
        $item = $statement->tree()->find('alter_list_item')[0] ?? null;
        self::assertInstanceOf(Node::class, $item);

        self::assertFalse((new AlterActions(new TokenDecoder()))->supports(StatementTokens::children($item), null));
    }

    #[TestWith(['ALTER TABLE users ADD COLUMN age INT, DROP COLUMN email'])]
    #[TestWith(['ALTER TABLE users ALGORITHM=INPLACE, LOCK=NONE'])]
    #[TestWith(['ALTER TABLE users WITH VALIDATION'])]
    #[TestWith(['ALTER TABLE users ADD UNIQUE KEY uk_name (name), ALGORITHM=COPY'])]
    public function testAssertSupportedAcceptsSimulatedActionsAndHowTheServerPerformsThem(string $sql): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), email VARCHAR(50))');
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        (new AlterActions(new TokenDecoder()))->assertSupported($statement, $definition, $sql);

        self::assertSame($sql, $statement->toString());
    }

    #[TestWith(['ALTER TABLE users ADD COLUMN age INT, ADD INDEX idx_age (age)'])]
    #[TestWith(['ALTER TABLE users ENGINE=InnoDB'])]
    #[TestWith(['ALTER TABLE users DISCARD TABLESPACE'])]
    #[TestWith(['ALTER TABLE users PARTITION BY HASH(id) PARTITIONS 2'])]
    #[TestWith(['ALTER TABLE users REMOVE PARTITIONING'])]
    public function testAssertSupportedRefusesAnActionZtdDoesNotSimulate(string $sql): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), email VARCHAR(50))');
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Unsupported ALTER TABLE operation');

        (new AlterActions(new TokenDecoder()))->assertSupported($statement, $definition, $sql);
    }

    #[TestWith(['ALTER TABLE users ADD COLUMN (a INT, b INT)', true])]
    #[TestWith(['ALTER TABLE users ADD CONSTRAINT uk UNIQUE (name)', true])]
    #[TestWith(['ALTER TABLE users ADD CONSTRAINT chk CHECK (id > 0)', true])]
    #[TestWith(['ALTER TABLE users ADD SPATIAL INDEX sp (location)', false])]
    #[TestWith(['ALTER TABLE users ADD KEY idx (name)', false])]
    public function testAddsKeysOnlyAnswersWhetherEveryAddedKeyIsAConstraint(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $item = $statement->tree()->find('alter_list_item')[0] ?? null;
        self::assertInstanceOf(Node::class, $item);

        self::assertSame($expected, (new AlterActions(new TokenDecoder()))->addsKeysOnly(StatementTokens::children($item)));
    }

    public function testNamesUniqueKeyComparesTheIndexNameCaseInsensitively(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('ALTER TABLE users DROP INDEX `UK_Email`');
        self::assertNotNull($statement);
        $name = $statement->tree()->find('alter_list_item')[0]?->children[2] ?? null;
        self::assertInstanceOf(Node::class, $name);
        $definition = new TableDefinition(['id', 'email'], ['id' => 'INT', 'email' => 'VARCHAR(50)'], ['id'], ['id'], ['uk_email' => ['email']]);

        self::assertTrue((new AlterActions(new TokenDecoder()))->namesUniqueKey($name, $definition));
        self::assertTrue((new AlterActions(new TokenDecoder()))->namesUniqueKey($name->lastToken(), $definition));
    }

    public function testNamesUniqueKeyIsFalseForAnotherIndexAnUnknownTableOrNoName(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('ALTER TABLE users DROP INDEX idx_name');
        self::assertNotNull($statement);
        $name = $statement->tree()->find('alter_list_item')[0]?->children[2] ?? null;
        self::assertInstanceOf(Node::class, $name);
        $definition = new TableDefinition(['id', 'email'], ['id' => 'INT', 'email' => 'VARCHAR(50)'], ['id'], ['id'], ['uk_email' => ['email']]);

        self::assertFalse((new AlterActions(new TokenDecoder()))->namesUniqueKey($name, $definition));
        self::assertFalse((new AlterActions(new TokenDecoder()))->namesUniqueKey($name, null));
        self::assertFalse((new AlterActions(new TokenDecoder()))->namesUniqueKey(null, $definition));
    }

    public function testNamesReturnsTheGrammarNameOfEachPart(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('ALTER TABLE users RENAME COLUMN name TO full_name');
        self::assertNotNull($statement);
        $item = $statement->tree()->find('alter_list_item')[0] ?? null;
        self::assertInstanceOf(Node::class, $item);

        self::assertSame(['RENAME', 'COLUMN_SYM', 'ident', 'TO_SYM', 'ident'], AlterActions::names(StatementTokens::children($item)));
        self::assertSame([], AlterActions::names([]));
    }

    public function testUnsupportedNamesTheStatement(): void
    {
        $exception = (new AlterActions(new TokenDecoder()))->unsupported('ALTER TABLE users ENGINE=InnoDB');

        self::assertSame('ALTER TABLE users ENGINE=InnoDB', $exception->getSql());
        self::assertSame('Unsupported ALTER TABLE operation', $exception->getCategory());
    }
}
