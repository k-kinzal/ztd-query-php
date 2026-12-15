<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\ValueRow;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Projection\InsertProjection;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;

#[CoversClass(InsertProjection::class)]
#[UsesClass(ImplicitDefaults::class)]
final class InsertProjectionTest extends TestCase
{
    public function testOf(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $sql = "INSERT INTO users (NAME, age) VALUES ('a', DEFAULT), (?, 5)";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [['id' => 3, 'name' => 'c', 'age' => 1]])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $select = $projection->of($insert, SourceText::of($statement), $sql);

        self::assertSame(
            'SELECT CAST(4 AS SIGNED) AS `id`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign("'a'", 'name', (new MySqlColumnTypeMapper())->map('VARCHAR(20)')) . ' AS `name`, CAST(7 AS SIGNED) AS `age`, 1 AS `__ztd_generated`'
            . ' UNION ALL SELECT CAST(5 AS SIGNED) AS `id`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign(':__ztd_p1', 'name', (new MySqlColumnTypeMapper())->map('VARCHAR(20)')) . ' AS `name`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('5', 'age', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `age`, 1 AS `__ztd_generated`',
            $select->select,
        );
        self::assertSame([], $select->ctes);
    }

    public function testOfReadsAQuerySourceFromACte(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $sql = 'INSERT INTO users (name) SELECT title FROM posts WHERE id = ?';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $select = $projection->of($insert, SourceText::of($statement), $sql);

        self::assertSame(
            'SELECT CAST(1 + ROW_NUMBER() OVER () - 1 AS SIGNED) AS `id`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('`__ztd_insert_source`.`__ztd_insert_0`', 'name', (new MySqlColumnTypeMapper())->map('VARCHAR(20)')) . ' AS `name`, CAST(7 AS SIGNED) AS `age`, 1 AS `__ztd_generated`'
            . ' FROM `__ztd_insert_source`',
            $select->select,
        );
        self::assertSame(['`__ztd_insert_source` (`__ztd_insert_0`) AS (SELECT title FROM posts WHERE id = :__ztd_p1)'], $select->ctes);
    }

    public function testOfReadsAssignments(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $sql = "INSERT INTO users SET id = 1, name = 'x', age = 3, age = DEFAULT, name = 'y'";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        self::assertSame(
            'SELECT ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('1', 'id', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `id`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign("'y'", 'name', (new MySqlColumnTypeMapper())->map('VARCHAR(20)')) . ' AS `name`, CAST(7 AS SIGNED) AS `age`, 0 AS `__ztd_omitted_id`',
            $projection->of($insert, SourceText::of($statement), $sql)->select,
        );
    }

    public function testOfWritesDefaultsForAnEmptyRow(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $sql = 'INSERT INTO users () VALUES ()';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        self::assertSame(
            'SELECT CAST(1 AS SIGNED) AS `id`, CAST(NULL AS CHAR) AS `name`, CAST(7 AS SIGNED) AS `age`, 1 AS `__ztd_generated`',
            $projection->of($insert, SourceText::of($statement), $sql)->select,
        );
    }

    public function testOfRejectsColumnCountMismatch(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $sql = "INSERT INTO users (name) VALUES ('a', 'b')";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage('2 values for 1 columns of users.');
        $projection->of($insert, SourceText::of($statement), $sql);
    }

    public function testOfRejectsATableOfUnknownColumns(): void
    {
        $sql = 'INSERT INTO other VALUES (1)';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Cannot determine columns');
        $projection->of($insert, SourceText::of($statement), $sql);
    }

    public function testProvided(): void
    {
        $sql = "INSERT INTO users (id, name, age) VALUES (?, DEFAULT, 'x'), ()";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $first = $insert->valueRows[0] ?? null;
        self::assertInstanceOf(ValueRow::class, $first);
        $empty = $insert->valueRows[1] ?? null;
        self::assertInstanceOf(ValueRow::class, $empty);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame(['id' => ':__ztd_p1', 'age' => "'x'"], $projection->provided($first->valueSpans, ['id', 'name', 'age'], SourceText::of($statement), 'users', $sql));
        self::assertSame([], $projection->provided($empty->valueSpans, ['id', 'name', 'age'], SourceText::of($statement), 'users', $sql));
    }

    public function testProvidedRejectsColumnCountMismatch(): void
    {
        $sql = 'INSERT INTO users VALUES (1, 2)';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $row = $insert->valueRows[0] ?? null;
        self::assertInstanceOf(ValueRow::class, $row);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage('2 values for 3 columns of users.');
        $projection->provided($row->valueSpans, ['id', 'name', 'age'], SourceText::of($statement), 'users', $sql);
    }

    public function testAssigned(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze("INSERT INTO users SET NAME = 'x', age = 3, age = DEFAULT, Name = ?");
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame(['name' => ':__ztd_p1'], $projection->assigned($insert, SourceText::of($statement), ['id', 'name', 'age']));
    }

    public function testIsDefault(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES (DEFAULT, default, DEFAULT(id), 1)');
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $row = $insert->valueRows[0] ?? null;
        self::assertInstanceOf(ValueRow::class, $row);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame([true, true, false, false], array_map($projection->isDefault(...), $row->valueSpans));
    }

    public function testRow(): void
    {
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) DEFAULT 'n', age INT)");
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES ()');
        self::assertNotNull($statement);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [['id' => 9, 'name' => 'a', 'age' => 1]])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        self::assertSame(
            "SELECT CAST(10 AS SIGNED) AS `id`, CAST('n' AS CHAR) AS `name`, " . (new ColumnStorage(new MySqlCastRenderer()))->assign('2', 'age', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `age`, 1 AS `__ztd_generated`',
            $projection->row(['age' => '2'], 'users', ['id', 'name', 'age']),
        );
    }

    public function testRowOfARelationTheShadowDoesNotTypeCastsNothing(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO active VALUES ()');
        self::assertNotNull($statement);
        $projection = new InsertProjection(
            new ShadowRelations(['active' => ['viewSql' => 'SELECT 1 AS id, 2 AS age']]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        self::assertSame('SELECT NULL AS `id`, 2 AS `age`', $projection->row(['age' => '2'], 'active', ['id', 'age']));
    }

    public function testFromQuery(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $sql = 'INSERT INTO users (age, id) VALUES ROW(1, 2), ROW(3, 4)';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $select = $projection->fromQuery($insert, SourceText::of($statement), 'users', ['id', 'name', 'age'], ['age', 'id'], $sql);

        self::assertSame(
            'SELECT ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('`__ztd_insert_source`.`__ztd_insert_1`', 'id', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `id`, CAST(NULL AS CHAR) AS `name`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('`__ztd_insert_source`.`__ztd_insert_0`', 'age', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `age`, 0 AS `__ztd_omitted_id`'
            . ' FROM `__ztd_insert_source`',
            $select->select,
        );
        self::assertSame(['`__ztd_insert_source` (`__ztd_insert_0`, `__ztd_insert_1`) AS (VALUES ROW(1, 2), ROW(3, 4))'], $select->ctes);
    }

    public function testFromQueryReadsAQueryWithRollupThroughADerivedTable(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE totals (name VARCHAR(20), total INT)');
        self::assertNotNull($definition);
        $sql = 'INSERT INTO totals SELECT name, SUM(amount) FROM orders GROUP BY name WITH ROLLUP';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['totals' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $select = $projection->fromQuery($insert, SourceText::of($statement), 'totals', ['name', 'total'], ['name', 'total'], $sql);

        self::assertSame(
            'SELECT ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('`__ztd_insert_source`.`__ztd_insert_0`', 'name', (new MySqlColumnTypeMapper())->map('VARCHAR(20)')) . ' AS `name`, ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('`__ztd_insert_source`.`__ztd_insert_1`', 'total', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `total`'
            . ' FROM `__ztd_insert_source`',
            $select->select,
        );
        self::assertSame(
            ['`__ztd_insert_source` (`__ztd_insert_0`, `__ztd_insert_1`) AS (SELECT * FROM (SELECT name, SUM(amount) FROM orders GROUP BY name WITH ROLLUP) AS `__ztd_insert_query`)'],
            $select->ctes,
        );
    }

    public function testFromQueryRejectsAStatementWithoutAQuery(): void
    {
        $sql = 'INSERT INTO users VALUES (1)';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Failed to extract SELECT from INSERT ... SELECT');
        $projection->fromQuery($insert, SourceText::of($statement), 'users', ['id'], ['id'], $sql);
    }

    public function testDeclaredNames(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES ()');
        self::assertNotNull($statement);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame(['Name', 'other', 'id'], $projection->declaredNames(['NAME', 'other', 'ID'], ['id', 'Name']));
        self::assertSame(['NAME'], $projection->declaredNames(['NAME'], []));
    }

    public function testStored(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES ()');
        self::assertNotNull($statement);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));
        $type = (new MySqlColumnTypeMapper())->map('TINYINT');

        self::assertSame((new ColumnStorage(new MySqlCastRenderer()))->assign('300', 'n', $type), $projection->stored('300', 'n', $type, true));
        self::assertSame('CAST(300 AS SIGNED)', $projection->stored('300', 'n', $type, false));
        self::assertSame('300', $projection->stored('300', 'n', null, true));
    }

    /**
     * @param list<string> $expected The keys generated, in order
     */
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO users (id, name) VALUES (NULL, 'a'), (0, 'b')", true, ['4', '5']])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO users (id, name) VALUES (10, 'a'), (NULL, 'b'), (DEFAULT, 'c')", true, ['11', '12']])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO users (id, name) VALUES (0, 'a'), (NULL, 'b')", false, ['4']])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO users SET id = NULL, name = 'a'", true, ['4']])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO users (id, name) VALUES (DEFAULT, 'a')", false, []])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO users SET id = DEFAULT, name = 'a'", true, ['4']])]
    public function testRowsGivesARowThatGeneratesAKeyTheNextOneAndMovesTheCounterPastAGivenKey(string $sql, bool $zeroGenerates, array $expected): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [['id' => 3, 'name' => 'c']])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
            null,
            $zeroGenerates,
        );

        $select = $projection->of($insert, SourceText::of($statement), $sql)->select;

        preg_match_all('/CAST\((\d+) AS SIGNED\) AS `id`/', $select, $keys);

        self::assertSame($expected, $keys[1]);
    }

    public function testRowsComputesTheKeysAsTheStatementRunsWhereARowGivesAParameter(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $sql = "INSERT INTO users (id, name) VALUES (?, 'a'), (DEFAULT, 'b')";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [['id' => 3, 'name' => 'c']])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $select = $projection->of($insert, SourceText::of($statement), $sql)->select;

        self::assertStringStartsWith('SELECT CAST(COALESCE(`__ztd_keys_given_id`, `__ztd_keys_none_id` + GREATEST(3, ', $select);
        self::assertStringContainsString('CAST(NULL AS SIGNED) AS `id`', $select);
        self::assertStringEndsWith('1 AS `__ztd_row`) AS `__ztd_keys_rows`) AS `__ztd_keys` ORDER BY `__ztd_row`', $select);
    }

    public function testCasts(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        self::assertSame(['id' => 'CAST(%s AS SIGNED)'], $projection->casts('users', ['id']));
    }

    public function testFromQueryComputesTheKeysOfAQueryThatGivesTheKeyColumn(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $sql = "INSERT INTO users (id, name) SELECT NULL, 'a'";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(
            new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
            new StatementTokens($statement),
        );

        $select = $projection->of($insert, SourceText::of($statement), $sql)->select;

        self::assertStringContainsString('ROW_NUMBER() OVER () AS `__ztd_row`, 0 AS `__ztd_generated` FROM `__ztd_insert_source`', $select);
        self::assertStringStartsWith('SELECT CAST(COALESCE(`__ztd_keys_given_id`, `__ztd_keys_none_id` + GREATEST(0, ', $select);
        self::assertStringContainsString(' AS SIGNED) AS `id`, (`__ztd_keys_given_id` IS NULL) AS `__ztd_generated`, `name` AS `name` FROM (', $select);
    }

    public function testMissingFillsANotNullColumnWithItsImplicitDefaultOnlyWhereMySqlDoes(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL, note VARCHAR(10), seq INT AS (id + 1) NOT NULL)');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        $relations = new ShadowRelations(['people' => TableContextBuilder::contextFromDefinition($definition, [])]);
        $filling = new InsertProjection($relations, new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement), null, true, new ImplicitDefaults(strict: false, ignore: false, singleRow: true));
        $refusing = new InsertProjection($relations, new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame(
            ["''", 'NULL', 'NULL', 'NULL', 'NULL'],
            [$filling->missing('people', 'name'), $filling->missing('people', 'note'), $filling->missing('people', 'seq'), $filling->missing('other', 'name'), $refusing->missing('people', 'name')],
        );
    }

    public function testFilledWritesTheImplicitDefaultInPlaceOfAGivenNullOnlyWhereMySqlDoes(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10) NOT NULL, note VARCHAR(10))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        $relations = new ShadowRelations(['people' => TableContextBuilder::contextFromDefinition($definition, [])]);
        $filling = new InsertProjection($relations, new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement), null, true, new ImplicitDefaults(strict: false, ignore: false, singleRow: false));
        $refusing = new InsertProjection($relations, new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement), null, true, new ImplicitDefaults(strict: false, ignore: false, singleRow: true));

        self::assertSame(
            ["COALESCE(x, CAST('' AS CHAR))", 'x', 'x', 'x', 'x'],
            [$filling->filled('x', 'people', 'name', true), $filling->filled('x', 'people', 'name', false), $filling->filled('x', 'people', 'note', true), $filling->filled('x', 'people', 'id', true), $refusing->filled('x', 'people', 'name', true)],
        );
    }

    public function testFillableIsTheNotNullColumnsMySqlDoesNotFillItself(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10) NOT NULL, seq INT AS (id + 1) NOT NULL, note VARCHAR(10))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        $projection = new InsertProjection(new ShadowRelations(['people' => TableContextBuilder::contextFromDefinition($definition, [])]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame([['name'], []], [$projection->fillable('people'), $projection->fillable('other')]);
    }

    public function testProposalColumnsAreTheFillableColumnsWithoutADefault(): void
    {
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'a')");
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        $projection = new InsertProjection(new ShadowRelations(['people' => TableContextBuilder::contextFromDefinition($definition, [])]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame(['id', 'name'], $projection->proposalColumns('people')->columns);
    }

    public function testSourcesTellsForEachProposalColumnWhetherTheRowLeavesItToItsDefault(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL)');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        $projection = new InsertProjection(new ShadowRelations(['people' => TableContextBuilder::contextFromDefinition($definition, [])]), new ShadowIdentityAllocator(), new MySqlCastRenderer(), new StatementTokens($statement));

        self::assertSame(
            ['0 AS `__ztd_omitted_id`', '1 AS `__ztd_omitted_name`'],
            $projection->sources('people', ['id' => false, 'name' => true]),
        );
    }
}
