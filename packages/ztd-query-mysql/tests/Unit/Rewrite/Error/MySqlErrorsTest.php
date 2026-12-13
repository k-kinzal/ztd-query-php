<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Error;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\LexicalException;
use SqlParser\Lexer\Token;
use SqlParser\Parser\SyntaxException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Error\MySqlErrors;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\ReferentialAction;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(MySqlErrors::class)]
#[UsesClass(DatabaseError::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(ForeignKeyViolationException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(RemovedTableException::class)]
#[UsesClass(TableAlreadyExistsException::class)]
#[UsesClass(UnsupportedSqlException::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeySet::class)]
final class MySqlErrorsTest extends TestCase
{
    public function testRefusalWordsARepeatedKeyAsError1062(): void
    {
        $error = (new MySqlErrors(new TableDefinitionRegistry()))->refusal(new DuplicateKeyException('INSERT', 'pa', 'uk', ['a' => 10, 'b' => 'x']));

        self::assertEquals(new DatabaseError('23000', 1062, "Duplicate entry '10-x' for key 'pa.uk'"), $error);
    }

    public function testRefusalWordsANullInAColumnTheStatementLeftOutAsError1364(): void
    {
        $error = (new MySqlErrors(new TableDefinitionRegistry()))->refusal(new NotNullViolationException('INSERT', 't', 'name', omitted: true));

        self::assertEquals(new DatabaseError('HY000', 1364, "Field 'name' doesn't have a default value"), $error);
    }

    public function testRefusalWordsANullAsError1048(): void
    {
        $error = (new MySqlErrors(new TableDefinitionRegistry()))->refusal(new NotNullViolationException('INSERT', 't', 'id'));

        self::assertEquals(new DatabaseError('23000', 1048, "Column 'id' cannot be null"), $error);
    }

    public function testRefusalWordsAColumnMadeNotNullOverNullsAsError1138(): void
    {
        $error = (new MySqlErrors(new TableDefinitionRegistry()))->refusal(new NotNullViolationException('ALTER', 't', 'id', [], true));

        self::assertEquals(new DatabaseError('22004', 1138, 'Invalid use of NULL value'), $error);
    }

    public function testRefusalWordsAnExistingTableAsError1050(): void
    {
        $error = (new MySqlErrors(new TableDefinitionRegistry()))->refusal(new TableAlreadyExistsException('CREATE TABLE t (id INT)', 't'));

        self::assertEquals(new DatabaseError('42S01', 1050, "Table 't' already exists"), $error);
    }

    public function testRefusalLeavesARefusalNoDatabaseReportsUnworded(): void
    {
        self::assertNull((new MySqlErrors(new TableDefinitionRegistry()))->refusal(new UnsupportedSqlException('LOCK TABLES t READ')));
    }

    public function testRaisedRefusalIsNullForEveryMessage(): void
    {
        self::assertNull((new MySqlErrors(new TableDefinitionRegistry()))->raisedRefusal("Unknown column 'x' in 'field list'"));
    }

    public function testForeignKeyQuotesAChildRowsForeignKeyAsError1452(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('c', new TableDefinition(['id', 'pid'], [], ['id'], ['id'], [], foreignKeys: [
            'c_ibfk_1' => new ForeignKeyDefinition(['pid'], 'pa', ['id'], ReferentialAction::Cascade, ReferentialAction::SetNull),
        ]));
        $error = (new MySqlErrors($registry, 'test'))->foreignKey(ForeignKeyViolationException::of('INSERT', 'c', 'c_ibfk_1', 'pa', ['id'], [9]));

        self::assertEquals(new DatabaseError(
            '23000',
            1452,
            'Cannot add or update a child row: a foreign key constraint fails (`test`.`c`, CONSTRAINT `c_ibfk_1` FOREIGN KEY (`pid`) REFERENCES `pa` (`id`) ON DELETE CASCADE ON UPDATE SET NULL)',
        ), $error);
    }

    public function testForeignKeyQuotesAReferencedParentRowAsError1451(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('c', new TableDefinition(['id', 'pid'], [], ['id'], ['id'], [], foreignKeys: [
            'c_ibfk_1' => new ForeignKeyDefinition(['pid'], 'pa', ['id'], ReferentialAction::Cascade, ReferentialAction::SetNull),
        ]));
        $error = (new MySqlErrors($registry))->foreignKey(ForeignKeyViolationException::of('DELETE', 'c', 'c_ibfk_1', 'pa', ['id'], [1], true));

        self::assertSame(1451, $error->driverErrorCode);
        self::assertStringStartsWith('Cannot delete or update a parent row: a foreign key constraint fails (`c`, CONSTRAINT', $error->message);
    }

    public function testForeignKeyNamesTheReferencedColumnOfAForeignKeyItDoesNotKnow(): void
    {
        $error = (new MySqlErrors(new TableDefinitionRegistry(), 'test'))->foreignKey(ForeignKeyViolationException::of('INSERT', 'c', 'fk', 'pa', ['id'], [9]));

        self::assertSame('Cannot add or update a child row: a foreign key constraint fails (`test`.`c`, CONSTRAINT `fk` FOREIGN KEY REFERENCES `pa` (`id`))', $error->message);
    }

    public function testActionLeavesOutRestrictAndNoAction(): void
    {
        self::assertSame('', MySqlErrors::action('DELETE', ReferentialAction::Restrict));
        self::assertSame('', MySqlErrors::action('DELETE', ReferentialAction::NoAction));
        self::assertSame(' ON UPDATE CASCADE', MySqlErrors::action('UPDATE', ReferentialAction::Cascade));
    }

    public function testSyntaxQuotesTheStatementFromTheTokenTheParserStoppedAt(): void
    {
        $sql = "SELECT 1\nFROM dual\nWHERE WHERE";
        $cause = new SyntaxException(new Token(1, 'WHERE', 'WHERE', 25), [], $sql);

        $error = MySqlErrors::syntax(new UnsupportedSqlException($sql, 'Cannot analyze', $cause));

        self::assertEquals(new DatabaseError('42000', 1064, "You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'WHERE' at line 3"), $error);
    }

    public function testSyntaxQuotesNothingAtTheEndOfTheStatement(): void
    {
        $cause = new SyntaxException(new Token(0, '$end', '', 13), [], 'SELECT 1 FROM');

        $error = MySqlErrors::syntax(new UnsupportedSqlException('SELECT 1 FROM', 'Cannot analyze', $cause));

        self::assertStringEndsWith("near '' at line 1", (string) $error?->message);
    }

    public function testSyntaxQuotesAStringThatIsNeverClosedFromItsQuote(): void
    {
        $cause = LexicalException::unterminated('string', "SELECT 'abc", 7);

        $error = MySqlErrors::syntax(new UnsupportedSqlException("SELECT 'abc", 'Cannot analyze', $cause));

        self::assertStringEndsWith("near ''abc' at line 1", (string) $error?->message);
    }

    public function testSyntaxQuotesAtMost80Characters(): void
    {
        $sql = 'SELEC ' . str_repeat('x', 100);
        $cause = new SyntaxException(new Token(1, 'IDENT', 'SELEC', 0), [], $sql);

        $error = MySqlErrors::syntax(new UnsupportedSqlException($sql, 'Cannot analyze', $cause));

        self::assertStringContainsString("near '" . substr($sql, 0, 80) . "' at line 1", (string) $error?->message);
    }

    public function testSyntaxIsNullForARefusalTheParserDidNotCause(): void
    {
        self::assertNull(MySqlErrors::syntax(new UnsupportedSqlException('LOCK TABLES t READ')));
    }

    public function testDuplicateCutsTheValuesAt192Characters(): void
    {
        $error = MySqlErrors::duplicate(new DuplicateKeyException('INSERT', 't', 'PRIMARY', ['id' => str_repeat('é', 200), 'b' => null, 'c' => true]));

        self::assertSame("Duplicate entry '" . str_repeat('é', 192) . "' for key 't.PRIMARY'", $error->message);
    }

    public function testDuplicateWritesNullAndBooleansAsMySqlStoresThem(): void
    {
        $error = MySqlErrors::duplicate(new DuplicateKeyException('INSERT', 't', 'k', ['a' => null, 'b' => true, 'c' => false]));

        self::assertSame("Duplicate entry 'NULL-1-0' for key 't.k'", $error->message);
    }

    public function testColumnsQuotesEachColumn(): void
    {
        self::assertSame('`a`, `b`', MySqlErrors::columns(['a', 'b']));
    }
}
