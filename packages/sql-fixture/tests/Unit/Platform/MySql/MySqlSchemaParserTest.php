<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\MySql;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\MySql\MySqlSchemaParser;
use SqlFixture\Schema\ColumnDefinition;
use SqlFixture\Schema\SchemaParseException;
use SqlFixture\Schema\TableSchema;
use SqlSemantics\Platform\MySql\Contract\SemanticException;

#[CoversClass(MySqlSchemaParser::class)]
#[UsesClass(ColumnDefinition::class)]
#[UsesClass(TableSchema::class)]
#[UsesClass(SchemaParseException::class)]
#[CoversClass(\SqlFixture\Platform\MySql\Schema\ColumnParser::class)]
#[CoversClass(\SqlFixture\Platform\MySql\Schema\DefaultExpression::class)]
#[CoversClass(\SqlFixture\Platform\MySql\Schema\TableDefinition::class)]
#[CoversClass(\SqlFixture\Platform\MySql\Schema\TypeParameters::class)]
#[UsesClass(\SqlFixture\Schema\SchemaParserInterface::class)]
#[UsesClass(\SqlFixture\Schema\TypeShape::class)]
#[UsesClass(\SqlFixture\Version\ServerVersion::class)]
#[UsesClass(\SqlFixture\Version\ReleaseNumber::class)]
#[UsesClass(\SqlFixture\Version\Releases::class)]
#[UsesClass(\SqlFixture\Schema\Exception\InvalidSqlException::class)]
#[UsesClass(\SqlFixture\Schema\Exception\ExpectedCreateTableException::class)]
#[UsesClass(\SqlFixture\Schema\Exception\MissingColumnDefinitionsException::class)]
final class MySqlSchemaParserTest extends TestCase
{
    #[Test]
    public function testParseSimpleTable(): void
    {
        $sql = 'CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('users', $schema->tableName);
        self::assertCount(2, $schema->columns);
        self::assertSame('INT', $schema->columns['id']->type);
        self::assertSame('VARCHAR', $schema->columns['name']->type);
        self::assertSame(255, $schema->columns['name']->length);
        self::assertFalse($schema->columns['id']->nullable);
        self::assertFalse($schema->columns['name']->nullable);
    }

    #[Test]
    public function testParseAllNumericTypes(): void
    {
        $sql = <<<'SQL'
            CREATE TABLE nums (
                col_tinyint TINYINT,
                col_smallint SMALLINT,
                col_mediumint MEDIUMINT,
                col_int INT,
                col_integer INTEGER,
                col_bigint BIGINT,
                col_float FLOAT,
                col_double DOUBLE,
                col_real REAL,
                col_decimal DECIMAL(10,2),
                col_numeric NUMERIC(8,3),
                col_bit BIT(16)
            )
            SQL;

        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('TINYINT', $schema->columns['col_tinyint']->type);
        self::assertSame('SMALLINT', $schema->columns['col_smallint']->type);
        self::assertSame('MEDIUMINT', $schema->columns['col_mediumint']->type);
        self::assertSame('INT', $schema->columns['col_int']->type);
        self::assertSame('INT', $schema->columns['col_integer']->type);
        self::assertSame('BIGINT', $schema->columns['col_bigint']->type);
        self::assertSame('FLOAT', $schema->columns['col_float']->type);
        self::assertSame('DOUBLE', $schema->columns['col_double']->type);
        self::assertSame('DOUBLE', $schema->columns['col_real']->type);
        self::assertSame('DECIMAL', $schema->columns['col_decimal']->type);
        self::assertSame(10, $schema->columns['col_decimal']->precision);
        self::assertSame(2, $schema->columns['col_decimal']->scale);
        self::assertSame('DECIMAL', $schema->columns['col_numeric']->type);
        self::assertSame(8, $schema->columns['col_numeric']->precision);
        self::assertSame(3, $schema->columns['col_numeric']->scale);
        self::assertSame('BIT', $schema->columns['col_bit']->type);
        self::assertSame(16, $schema->columns['col_bit']->length);
    }

    #[Test]
    public function testParseAllStringTypes(): void
    {
        $sql = <<<'SQL'
            CREATE TABLE strs (
                col_char CHAR(10),
                col_varchar VARCHAR(255),
                col_tinytext TINYTEXT,
                col_text TEXT,
                col_mediumtext MEDIUMTEXT,
                col_longtext LONGTEXT
            )
            SQL;

        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('CHAR', $schema->columns['col_char']->type);
        self::assertSame(10, $schema->columns['col_char']->length);
        self::assertSame('VARCHAR', $schema->columns['col_varchar']->type);
        self::assertSame(255, $schema->columns['col_varchar']->length);
        self::assertSame('TINYTEXT', $schema->columns['col_tinytext']->type);
        self::assertSame('TEXT', $schema->columns['col_text']->type);
        self::assertSame('MEDIUMTEXT', $schema->columns['col_mediumtext']->type);
        self::assertSame('LONGTEXT', $schema->columns['col_longtext']->type);
    }

    #[Test]
    public function testParseUnsignedInTypeOptions(): void
    {
        $sql = 'CREATE TABLE test (id INT UNSIGNED NOT NULL, age TINYINT UNSIGNED)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['id']->unsigned);
        self::assertTrue($schema->columns['age']->unsigned);
    }

    #[Test]
    public function testParseAutoIncrementWithPrimaryKey(): void
    {
        $sql = 'CREATE TABLE test (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(255))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['id']->autoIncrement);
        self::assertFalse($schema->columns['id']->nullable);
        self::assertSame(['id'], $schema->primaryKeys);
    }

    #[Test]
    public function testParseEnumValues(): void
    {
        $sql = "CREATE TABLE test (status ENUM('active','inactive','pending') NOT NULL)";
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('ENUM', $schema->columns['status']->type);
        self::assertSame(['active', 'inactive', 'pending'], $schema->columns['status']->enumValues);
    }

    #[Test]
    public function testParseSetValues(): void
    {
        $sql = "CREATE TABLE test (perms SET('read','write','delete'))";
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('SET', $schema->columns['perms']->type);
        self::assertSame(['read', 'write', 'delete'], $schema->columns['perms']->enumValues);
    }

    #[Test]
    public function testParseCompositePrimaryKeyWithBackticks(): void
    {
        $sql = 'CREATE TABLE test (`a` INT, `b` INT, PRIMARY KEY (`a`, `b`))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame(['a', 'b'], $schema->primaryKeys);
        self::assertFalse($schema->columns['a']->nullable);
        self::assertFalse($schema->columns['b']->nullable);
    }

    #[Test]
    public function testThrowsOnEmptyInput(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\InvalidSqlException::class);
        (new MySqlSchemaParser())->parse('');
    }

    #[Test]
    public function testThrowsOnNonCreateTableStatement(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\ExpectedCreateTableException::class);
        (new MySqlSchemaParser())->parse('INSERT INTO users VALUES (1, "test")');
    }

    #[Test]
    public function testParseDefaultStringValue(): void
    {
        $sql = "CREATE TABLE test (name VARCHAR(255) DEFAULT 'hello')";
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('hello', $schema->columns['name']->default);
    }

    #[Test]
    public function testParseDefaultIntegerValue(): void
    {
        $sql = 'CREATE TABLE test (count INT DEFAULT 42)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame(42, $schema->columns['count']->default);
    }

    #[Test]
    public function testParseDefaultFloatValue(): void
    {
        $sql = 'CREATE TABLE test (price DECIMAL(10,2) DEFAULT 9.99)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame(9.99, $schema->columns['price']->default);
    }

    #[Test]
    public function testParseDefaultNullValue(): void
    {
        $sql = 'CREATE TABLE test (name VARCHAR(255) DEFAULT NULL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertNull($schema->columns['name']->default);
    }

    #[Test]
    public function testParseDefaultBooleanTrueValue(): void
    {
        $sql = 'CREATE TABLE test (active BOOLEAN DEFAULT TRUE)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['active']->default);
    }

    #[Test]
    public function testParseDefaultBooleanFalseValue(): void
    {
        $sql = 'CREATE TABLE test (active BOOLEAN DEFAULT FALSE)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['active']->default);
    }

    #[Test]
    public function testParseNoDefaultReturnsNull(): void
    {
        $sql = 'CREATE TABLE test (name VARCHAR(255) NOT NULL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertNull($schema->columns['name']->default);
    }

    #[Test]
    public function testParseGeneratedColumn(): void
    {
        $sql = 'CREATE TABLE test (a INT, b INT, c INT GENERATED ALWAYS AS (a + b) STORED)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['c']->generated);
        self::assertFalse($schema->columns['a']->generated);
    }

    #[Test]
    public function testParseNullableDefaults(): void
    {
        $sql = 'CREATE TABLE test (id INT NOT NULL, name VARCHAR(255), notes TEXT)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['id']->nullable);
        self::assertTrue($schema->columns['name']->nullable);
        self::assertTrue($schema->columns['notes']->nullable);
    }

    #[Test]
    public function testParseBacktickedColumnNames(): void
    {
        $sql = 'CREATE TABLE `test` (`my_id` INT PRIMARY KEY, `my_name` VARCHAR(255))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('test', $schema->tableName);
        self::assertArrayHasKey('my_id', $schema->columns);
        self::assertArrayHasKey('my_name', $schema->columns);
    }

    #[Test]
    public function testParseUnsignedInColumnOptions(): void
    {
        $sql = 'CREATE TABLE test (id INT UNSIGNED PRIMARY KEY)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['id']->unsigned);
        self::assertFalse($schema->columns['id']->nullable);
    }

    #[Test]
    public function testParseDecimalWithoutParameters(): void
    {
        $sql = 'CREATE TABLE test (amount DECIMAL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('DECIMAL', $schema->columns['amount']->type);
    }

    #[Test]
    public function testParsePrimaryKeyColumnDefinitionLevel(): void
    {
        $sql = 'CREATE TABLE test (id INT PRIMARY KEY)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['id']->nullable);
    }

    #[Test]
    public function testParseTableLevelPrimaryKeyMakesColumnsNonNullable(): void
    {
        $sql = 'CREATE TABLE test (a INT, b INT, PRIMARY KEY (a))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['a']->nullable);
    }

    #[Test]
    public function testParseAutoIncrementWithoutPrimaryKeyInDefinition(): void
    {
        $sql = 'CREATE TABLE test (id INT AUTO_INCREMENT, name VARCHAR(255), PRIMARY KEY (id))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['id']->autoIncrement);
    }

    #[Test]
    public function testParseDefaultNonStringValue(): void
    {
        $sql = 'CREATE TABLE test (val VARCHAR(255) DEFAULT CURRENT_TIMESTAMP)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('CURRENT_TIMESTAMP', $schema->columns['val']->default);
    }

    #[Test]
    public function testParseBitDefaultLength(): void
    {
        $sql = 'CREATE TABLE test (flag BIT(1))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('BIT', $schema->columns['flag']->type);
        self::assertSame(1, $schema->columns['flag']->length);
    }

    #[Test]
    public function testParseDecimalAllVariants(): void
    {
        $sql = <<<'SQL'
            CREATE TABLE test (
                col_decimal DECIMAL(10,2),
                col_numeric NUMERIC(8,3),
                col_dec DEC(5,1),
                col_fixed FIXED(6,2)
            )
            SQL;

        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('DECIMAL', $schema->columns['col_decimal']->type);
        self::assertSame(10, $schema->columns['col_decimal']->precision);
        self::assertSame(2, $schema->columns['col_decimal']->scale);

        self::assertSame('DECIMAL', $schema->columns['col_numeric']->type);
        self::assertSame(8, $schema->columns['col_numeric']->precision);
        self::assertSame(3, $schema->columns['col_numeric']->scale);

        self::assertSame('DECIMAL', $schema->columns['col_dec']->type);
        self::assertSame(5, $schema->columns['col_dec']->precision);
        self::assertSame(1, $schema->columns['col_dec']->scale);

        self::assertSame('DECIMAL', $schema->columns['col_fixed']->type);
        self::assertSame(6, $schema->columns['col_fixed']->precision);
        self::assertSame(2, $schema->columns['col_fixed']->scale);
    }

    #[Test]
    public function testParseNonAutoIncrementColumn(): void
    {
        $sql = 'CREATE TABLE test (id INT, name VARCHAR(255))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['id']->autoIncrement);
        self::assertFalse($schema->columns['name']->autoIncrement);
    }

    #[Test]
    public function testParseNonGeneratedColumn(): void
    {
        $sql = 'CREATE TABLE test (id INT, name VARCHAR(255))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['id']->generated);
        self::assertFalse($schema->columns['name']->generated);
    }

    #[Test]
    public function testParseNonUnsignedColumn(): void
    {
        $sql = 'CREATE TABLE test (id INT, name VARCHAR(255))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['id']->unsigned);
    }

    #[Test]
    public function testParseLowercaseDefaultNull(): void
    {
        $sql = 'CREATE TABLE test (name VARCHAR(255) DEFAULT null)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertNull($schema->columns['name']->default);
    }

    #[Test]
    public function testParseLowercaseDefaultTrue(): void
    {
        $sql = 'CREATE TABLE test (active BOOLEAN DEFAULT true)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertTrue($schema->columns['active']->default);
    }

    #[Test]
    public function testParseLowercaseDefaultFalse(): void
    {
        $sql = 'CREATE TABLE test (active BOOLEAN DEFAULT false)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertFalse($schema->columns['active']->default);
    }

    #[Test]
    public function testParseLowercaseTypeName(): void
    {
        $sql = 'CREATE TABLE test (id int primary key auto_increment, name varchar(255))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('INT', $schema->columns['id']->type);
        self::assertSame('VARCHAR', $schema->columns['name']->type);
    }

    #[Test]
    public function testParseDecimalWithPrecisionOnly(): void
    {
        $sql = 'CREATE TABLE test (amount DECIMAL(5))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('DECIMAL', $schema->columns['amount']->type);
        self::assertSame(5, $schema->columns['amount']->precision);
        self::assertSame(0, $schema->columns['amount']->scale);
    }

    #[Test]
    public function testParseBitWithoutLength(): void
    {
        $sql = 'CREATE TABLE test (flag BIT)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('BIT', $schema->columns['flag']->type);
    }

    #[Test]
    public function testParseNumericWithPrecisionOnly(): void
    {
        $sql = 'CREATE TABLE test (val NUMERIC(7))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('DECIMAL', $schema->columns['val']->type);
        self::assertSame(7, $schema->columns['val']->precision);
        self::assertSame(0, $schema->columns['val']->scale);
    }

    #[Test]
    public function testParseFixedWithPrecisionOnly(): void
    {
        $sql = 'CREATE TABLE test (val FIXED(4))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('DECIMAL', $schema->columns['val']->type);
        self::assertSame(4, $schema->columns['val']->precision);
        self::assertSame(0, $schema->columns['val']->scale);
    }

    #[Test]
    public function testParseDecWithPrecisionOnly(): void
    {
        $sql = 'CREATE TABLE test (val DEC(3))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('DECIMAL', $schema->columns['val']->type);
        self::assertSame(3, $schema->columns['val']->precision);
        self::assertSame(0, $schema->columns['val']->scale);
    }

    #[Test]
    public function testParseConstraintBeforeColumn(): void
    {
        $sql = 'CREATE TABLE test (id INT, PRIMARY KEY (id), name VARCHAR(255) NOT NULL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertCount(2, $schema->columns);
        self::assertArrayHasKey('id', $schema->columns);
        self::assertArrayHasKey('name', $schema->columns);
        self::assertSame('VARCHAR', $schema->columns['name']->type);
        self::assertFalse($schema->columns['name']->nullable);
    }

    #[Test]
    public function testParseMultipleConstraintsBetweenColumns(): void
    {
        $sql = <<<'SQL'
            CREATE TABLE test (
                id INT,
                PRIMARY KEY (id),
                UNIQUE KEY (id),
                name VARCHAR(255) NOT NULL,
                email VARCHAR(100),
                INDEX idx_name (name),
                age INT
            )
            SQL;

        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertCount(4, $schema->columns);
        self::assertArrayHasKey('name', $schema->columns);
        self::assertArrayHasKey('email', $schema->columns);
        self::assertArrayHasKey('age', $schema->columns);
        self::assertSame('INT', $schema->columns['age']->type);
    }

    #[Test]
    public function testParseBacktickedTableNameStripped(): void
    {
        $sql = 'CREATE TABLE `my_table` (`id` INT PRIMARY KEY)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('my_table', $schema->tableName);
        self::assertArrayHasKey('id', $schema->columns);
    }

    #[Test]
    public function testParseBacktickedColumnNamesStripped(): void
    {
        $sql = 'CREATE TABLE test (`col_a` INT, `col_b` VARCHAR(50))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertArrayHasKey('col_a', $schema->columns);
        self::assertArrayHasKey('col_b', $schema->columns);
    }

    #[Test]
    public function testParseBacktickedPrimaryKeyColumnsStripped(): void
    {
        $sql = 'CREATE TABLE test (`x` INT, `y` INT, PRIMARY KEY (`x`, `y`))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame(['x', 'y'], $schema->primaryKeys);
        self::assertFalse($schema->columns['x']->nullable);
        self::assertFalse($schema->columns['y']->nullable);
    }

    #[Test]
    public function testParseBitTypeIsBit(): void
    {
        $sql = 'CREATE TABLE test (flags BIT(4) NOT NULL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('BIT', $schema->columns['flags']->type);
        self::assertSame(4, $schema->columns['flags']->length);
    }

    #[Test]
    public function testParseDefaultStringWithQuotes(): void
    {
        $sql = "CREATE TABLE test (name VARCHAR(100) DEFAULT 'hello world')";
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame('hello world', $schema->columns['name']->default);
    }

    #[Test]
    public function testParseDefaultWithNoDefaultReturnsNull(): void
    {
        $sql = 'CREATE TABLE test (id INT NOT NULL, name VARCHAR(100) NOT NULL)';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertNull($schema->columns['id']->default);
        self::assertNull($schema->columns['name']->default);
    }

    #[Test]
    public function testParseEnumOrSetExtractsValues(): void
    {
        $sql = "CREATE TABLE test (status ENUM('a','b','c'), tags SET('x','y'))";
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertSame(['a', 'b', 'c'], $schema->columns['status']->enumValues);
        self::assertSame(['x', 'y'], $schema->columns['tags']->enumValues);
    }

    #[Test]
    public function testParseNonEnumTypeHasNullEnumValues(): void
    {
        $sql = 'CREATE TABLE test (name VARCHAR(100))';
        $schema = (new MySqlSchemaParser())->parse($sql);

        self::assertNull($schema->columns['name']->enumValues);
    }

    #[Test]
    public function testDdlTheParserCannotFinishReadingIsRejected(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\InvalidSqlException::class);
        $this->expectExceptionMessage("Unexpected 'AUTOINCREMENT' at line 1, column 43");

        (new MySqlSchemaParser())->parse(
            'CREATE TABLE test (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'
        );
    }

    #[Test]
    public function testAnUnknownKeywordDoesNotSilentlyDropLaterColumns(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\InvalidSqlException::class);
        $this->expectExceptionMessage("Unexpected 'WOMBAT' at line 1, column 27");

        (new MySqlSchemaParser())->parse('CREATE TABLE test (id INT WOMBAT, name TEXT NOT NULL)');
    }

    #[Test]
    public function testAnUnclosedDefinitionListIsRejected(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\InvalidSqlException::class);

        (new MySqlSchemaParser())->parse('CREATE TABLE test (id INT,');
    }

    #[Test]
    public function testATypeTheParserCallsUnrecognisedIsStillReadWhenNothingIsLost(): void
    {
        $schema = (new MySqlSchemaParser())->parse('CREATE TABLE test (a DEC(5,1), b INT)');

        self::assertSame(['a', 'b'], $schema->getColumnNames());
    }

    #[Test]
    public function testCommasInsideStringsAndEnumsAreNotCountedAsSeparators(): void
    {
        $schema = (new MySqlSchemaParser())->parse(
            "CREATE TABLE test (a ENUM('x','y','z') NOT NULL, b VARCHAR(9) DEFAULT 'p,q', c INT)"
        );

        self::assertSame(['a', 'b', 'c'], $schema->getColumnNames());
    }

    #[Test]
    public function testTableConstraintsAndOptionsDoNotLookLikeLostColumns(): void
    {
        $schema = (new MySqlSchemaParser())->parse(
            'CREATE TABLE test (a INT, b INT, PRIMARY KEY (a), KEY idx_b (b)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        self::assertSame(['a', 'b'], $schema->getColumnNames());
        self::assertSame(['a'], $schema->primaryKeys);
    }

    #[Test]
    public function testTruncationIsFoundEvenAfterAColumnWithItsOwnBrackets(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\InvalidSqlException::class);
        $this->expectExceptionMessage("Unexpected 'WOMBAT' at line 1, column 33");

        (new MySqlSchemaParser())->parse('CREATE TABLE test (a VARCHAR(9) WOMBAT, b INT)');
    }

    #[Test]
    public function testACreateTableWithNoDefinitionListIsReportedAsHavingNoColumns(): void
    {
        $this->expectException(\SqlFixture\Schema\Exception\MissingColumnDefinitionsException::class);
        $this->expectExceptionMessage('No columns found in table: a');

        (new MySqlSchemaParser())->parse('CREATE TABLE a LIKE b');
    }

    #[Test]
    public function testASingleColumnTableIsNotMistakenForATruncatedOne(): void
    {
        $schema = (new MySqlSchemaParser())->parse('CREATE TABLE test (a DEC(5,1))');

        self::assertSame(['a'], $schema->getColumnNames());
    }
    public function testParsePartitionedCreateAsValuesReadsTheExplicitColumn(): void
    {
        $schema = (new MySqlSchemaParser())->parse('CREATE TABLE t (value VARBINARY(1)) STATS_SAMPLE_PAGES 1 PARTITION BY KEY () REPLACE AS VALUES ROW (NULL)');
        self::assertSame('t', $schema->tableName);
        self::assertSame(['value'], array_keys($schema->columns));
        self::assertSame('VARBINARY', $schema->columns['value']->type);
        self::assertSame(1, $schema->columns['value']->length);
    }

    /**
     * @param array<string, string> $types
     */
    #[Test]
    #[DataProvider('providerStatementsMySqlAcceptsThatTheFuzzerReported')]
    public function testParseReadsStatementsTheFuzzerReported(string $release, string $sql, string $table, array $types): void
    {
        $schema = (new MySqlSchemaParser($release))->parse($sql);

        self::assertSame($table, $schema->tableName);
        self::assertSame($types, array_map(static fn (ColumnDefinition $column): string => $column->type, $schema->columns));
    }

    /**
     * @return iterable<string, array{string, string, string, array<string, string>}>
     */
    public static function providerStatementsMySqlAcceptsThatTheFuzzerReported(): iterable
    {
        yield '#521 a keyword as the table name' => ['mysql-8.0.44', 'CREATE TABLE EVENT ( _sf11Oaaaaaaa BIT )', 'EVENT', ['_sf11Oaaaaaaa' => 'BIT']];
        yield '#1180 a keyword as the database and the table name' => ['mysql-8.1.0', 'CREATE TABLE NO_WAIT .EVENT ( CONSTRAINT CHECK ( ( ( ( ( SYSTEM_USER( ) ) ) ) ) ) , _sqlfaker_identifier BIT )', 'EVENT', ['_sqlfaker_identifier' => 'BIT']];
        yield '#783 LONG VARCHARACTER BYTE' => ['mysql-8.2.0', 'CREATE TABLE PROXY ( _sfZv3EEJ LONG VARCHARACTER BYTE , _sf88$J3 BIT )', 'PROXY', ['_sfZv3EEJ' => 'MEDIUMBLOB', '_sf88$J3' => 'BIT']];
        yield '#938 LONGTEXT UNICODE' => ['mysql-8.0.44', 'CREATE TABLE `name` ( _sfedd LONGTEXT UNICODE , _sqlfaker_identifier BIT )', 'name', ['_sfedd' => 'LONGTEXT', '_sqlfaker_identifier' => 'BIT']];
        yield '#1031 CHAR ASCII' => ['mysql-8.0.44', 'CREATE TABLE _sqlfaker_identifier.LOCAL ( `name` CHAR ASCII , _sqlfaker_identifier BIT )', 'LOCAL', ['name' => 'CHAR', '_sqlfaker_identifier' => 'BIT']];
        yield '#1411 CHAR BYTE' => ['mysql-8.1.0', 'CREATE TEMPORARY TABLE SIGNED ( _sqlfaker_identifier CHAR BYTE NULL , _sfyy BIT )', 'SIGNED', ['_sqlfaker_identifier' => 'BINARY', '_sfyy' => 'BIT']];
        yield '#1116 REFERENCES without columns on a column' => ['mysql-8.3.0', 'CREATE TABLE RESOURCE ( _sfRR DATETIME REFERENCES _sqlfaker_identifier , _sqlfaker_identifier BIT )', 'RESOURCE', ['_sfRR' => 'DATETIME', '_sqlfaker_identifier' => 'BIT']];
        yield '#860 REFERENCES without columns in a foreign key' => ['mysql-8.3.0', 'CREATE TABLE IF NOT EXISTS _sqlfaker_identifier.`name` ( CONSTRAINT FOREIGN KEY ( _sf4 ) REFERENCES _sqlfaker_identifier , _sf4 BIT )', 'name', ['_sf4' => 'BIT']];
        yield '#561 a table CHECK constraint' => ['mysql-9.0.1', 'CREATE TABLE _sqlfaker_identifier ( CHECK ( ( ( ( ( ( USER ( ) ) ) ) ) ) OR ( ( ( ( ( USER ( ) ) ) ) ) ) ) , _sfJTSSS1a1haaaaaaa BIT )', '_sqlfaker_identifier', ['_sfJTSSS1a1haaaaaaa' => 'BIT']];
        yield '#1043 a table CHECK constraint with a subquery' => ['mysql-8.1.0', 'CREATE TABLE `name` ( CHECK ( ( ( ( ( ( ( USER ( ) ) ) IN ( TABLE _sqlfaker_identifier ) ) ) IS NULL ) IS NULL ) IS UNKNOWN ) , _sfUm BIT )', 'name', ['_sfUm' => 'BIT']];
    }

    #[Test]
    #[DataProvider('providerStatementsMySqlRefusesWithError1060Or1072')]
    public function testParseRejectsWhatMySqlRefusesAndKeepsTheDiagnostic(string $sql, string $reason): void
    {
        try {
            (new MySqlSchemaParser('mysql-8.2.0'))->parse($sql);
            self::fail('The statement was read.');
        } catch (\SqlFixture\Schema\Exception\InvalidSqlException $e) {
            self::assertSame($reason, $e->reason);
            self::assertInstanceOf(SemanticException::class, $e->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerStatementsMySqlRefusesWithError1060Or1072(): iterable
    {
        yield '#640 a column defined twice' => ['CREATE TEMPORARY TABLE IF NOT EXISTS EVENT ( _sqlfaker_identifier BIT , _sqlfaker_identifier BIT , _sfZ7 BIT )', "Duplicate column name '_sqlfaker_identifier'"];
        yield 'a key column the table lacks' => ['CREATE TABLE t ( a BIT , PRIMARY KEY ( b ) )', "Key column 'b' doesn't exist in table"];
    }

    #[Test]
    public function testParseReadsWithTheGrammarOfTheRelease(): void
    {
        $sql = 'CREATE TABLE t (a INT DEFAULT (1 + 2))';

        self::assertSame(['a'], (new MySqlSchemaParser('mysql-8.0.44'))->parse($sql)->getColumnNames());

        $this->expectException(\SqlFixture\Schema\Exception\InvalidSqlException::class);
        (new MySqlSchemaParser('mysql-5.7.44'))->parse($sql);
    }

    #[Test]
    public function testParseRequiresAReleaseWithAGrammar(): void
    {
        $this->expectException(\SqlFixture\Version\UnsupportedVersionException::class);

        new MySqlSchemaParser('mysql-5.5.62');
    }
}
