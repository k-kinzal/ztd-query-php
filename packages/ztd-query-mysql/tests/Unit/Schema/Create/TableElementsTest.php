<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Parser\Node;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Platform\MySql\Schema\Create\TableElements;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;

#[CoversClass(TableElements::class)]
#[UsesClass(CheckConstraints::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class TableElementsTest extends TestCase
{
    public function testOfListsTheColumnsKeysAndChecksInDeclarationOrder(): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze('CREATE TABLE t (a INT PRIMARY KEY CHECK (a > 0), b INT UNIQUE INVISIBLE, KEY k (a, b), CONSTRAINT f FOREIGN KEY fi (b) REFERENCES items (id), CONSTRAINT c CHECK (b > 0))');
        self::assertNotNull($statement);
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($list);

        $elements = TableElements::of($list);

        self::assertSame([['a', true], ['b', false]], array_map(static fn (array $column): array => [$column['name'], $column['visible']], $elements->columns));
        self::assertSame(
            [['primary', 'PRIMARY', ['a'], false], ['unique', null, ['b'], false], ['index', 'k', ['a', 'b'], false], ['index', 'f', ['b'], true], ['foreign', 'f', ['b'], false]],
            array_map(static fn (array $key): array => [$key['type'], $key['name'], $key['columns'], $key['generated']], $elements->keys),
        );
        self::assertSame([[null, 'a'], ['c', null]], array_map(static fn (array $check): array => [$check['name'], $check['column']], $elements->checks));
    }

    /**
     * @param list<array{string, ?string, list<?string>, bool, string}> $keys
     */
    #[TestWith([false, [['unique', null, ['a'], false, 'column_attribute']]])]
    #[TestWith([true, [['unique', null, ['a'], false, 'column_attribute'], ['index', null, ['a'], true, 'opt_references'], ['foreign', null, ['a'], false, 'opt_references']]])]
    public function testOfTakesTheReferencesAttributeOfAColumnForAForeignKeyWhenAsked(bool $columnReferences, array $keys): void
    {
        $statement = (new MySqlStatementAnalyzer('9.1.0'))->analyze('CREATE TABLE t (a INT UNIQUE REFERENCES items (id), b INT)');
        self::assertNotNull($statement);
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($list);

        $elements = TableElements::of($list, $columnReferences);

        self::assertSame($keys, array_map(static fn (array $key): array => [$key['type'], $key['name'], $key['columns'], $key['generated'], $key['node']->name], $elements->keys));
    }

    #[TestWith(['CREATE TABLE t (a INT)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE, b INT)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE VISIBLE)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE)', false])]
    #[TestWith(['CREATE TABLE t (a INT VISIBLE INVISIBLE, b INT AS (1) INVISIBLE)', false])]
    #[TestWith(['CREATE TABLE t (PRIMARY KEY (a))', false])]
    public function testHasVisibleColumnReadsTheLastVisibilityOfEachColumn(string $sql, bool $visible): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($visible, TableElements::of($node)->hasVisibleColumn());
    }

    #[TestWith(['CREATE TABLE t (a INT)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE)', false])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE VISIBLE)', true])]
    public function testVisibleReadsTheLastVisibilityAttribute(string $sql, bool $visible): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('column_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($visible, TableElements::visible($node));
    }

    #[TestWith(['CREATE TABLE t (a INT, PRIMARY KEY (a))', 'primary'])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT u UNIQUE KEY (a))', 'unique'])]
    #[TestWith(['CREATE TABLE t (a INT, INDEX (a))', 'index'])]
    #[TestWith(['CREATE TABLE t (a TEXT, FULLTEXT (a))', 'fulltext'])]
    #[TestWith(['CREATE TABLE t (a POINT NOT NULL SRID 0, SPATIAL KEY (a))', 'spatial'])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', 'foreign'])]
    public function testKeyTypeAnswersTheKindOfKey(string $sql, string $type): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($type, TableElements::keyType($node));
    }

    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT p PRIMARY KEY (a))', 'PRIMARY'])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT c UNIQUE KEY i (a))', 'i'])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT c UNIQUE (a))', 'c'])]
    #[TestWith(['CREATE TABLE t (a INT, UNIQUE (a))', null])]
    #[TestWith(['CREATE TABLE t (a INT, KEY `k``1` (a))', 'k`1'])]
    #[TestWith(['CREATE TABLE t (a INT, KEY (a))', null])]
    #[TestWith(['CREATE TABLE t (a TEXT, FULLTEXT f (a))', 'f'])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT c FOREIGN KEY i (a) REFERENCES items (id))', 'c'])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY i (a) REFERENCES items (id))', null])]
    public function testKeyNameAnswersTheNameMySqlGivesTheKey(string $sql, ?string $name): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($name, TableElements::keyName($node));
    }

    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT c FOREIGN KEY i (a) REFERENCES items (id))', 'i'])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', null])]
    public function testForeignIndexNameAnswersTheIndexNameOfAForeignKey(string $sql, ?string $name): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($name, TableElements::foreignIndexName($node));
    }

    /**
     * @param list<?string> $columns
     */
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY (a, B(2), (a + 1)))', ['a', 'B', null]])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, FOREIGN KEY (b, a) REFERENCES items (id, value))', ['b', 'a']])]
    public function testKeyColumnsAnswersTheColumnOfEachPart(string $sql, array $columns): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($columns, TableElements::keyColumns($node));
    }

    /**
     * @param list<string> $names
     */
    #[TestWith(['CREATE TABLE t (a INT, KEY (a, (a + 1)))', ['key_part_with_expression', 'key_part_with_expression']])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', ['key_part']])]
    #[TestWith(['CREATE TABLE t (a INT, CHECK (a > 0))', []])]
    public function testKeyPartsAnswersThePartNodesOfAKey(string $sql, array $names): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($names, array_map(static fn (Node $part): string => $part->name, TableElements::keyParts($node)));
    }

    /**
     * @param list<string> $columns
     */
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id, `Value`))', ['id', 'Value']])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items ON DELETE CASCADE)', []])]
    public function testReferencedColumnsAnswersTheColumnsAForeignKeyReferences(string $sql, array $columns): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('references')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($columns, TableElements::referencedColumns($node));
        self::assertSame([], TableElements::referencedColumns(null));
    }

    #[TestWith(['CREATE TABLE t (a INT)', true])]
    #[TestWith(['CREATE TABLE t (a INT) ENGINE = InnoDB', true])]
    #[TestWith(["CREATE TABLE t (a INT) ENGINE 'innodb'", true])]
    #[TestWith(['CREATE TABLE t (a INT) ENGINE = MyISAM', false])]
    #[TestWith(["CREATE TABLE t (a INT) DEFAULT CHARSET = utf8mb4 ENGINE = 'MEMORY'", false])]
    public function testKeepsForeignKeysAnswersWhetherTheEngineKeepsForeignKeys(string $sql, bool $keeps): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($keeps, TableElements::keepsForeignKeys($statement->tree()));
    }

    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT `c 1` CHECK (a > 0))', 'c 1'])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT CHECK (a > 0))', null])]
    #[TestWith(['CREATE TABLE t (a INT, CHECK (a > 0))', null])]
    public function testConstraintNameAnswersTheNameConstraintGives(string $sql, ?string $name): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($name, TableElements::constraintName($node));
    }

    #[TestWith(['CREATE TABLE `a``b` (a INT)', 'a`b'])]
    #[TestWith(['CREATE TABLE t (a INT) ENGINE = \'My\'\'ISAM\'', "My'ISAM"])]
    public function testNameAnswersTheNameANodeHoldsWithoutQuotes(string $sql, string $name): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $node = $statement->tree()->find(str_contains($sql, 'ENGINE') ? 'ident_or_text' : 'table_ident')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame($name, TableElements::name($node));
        self::assertNull(TableElements::name(null));
    }

    public function testChildAnswersTheFirstChildNodeOfAName(): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze('CREATE TABLE t (a INT, CONSTRAINT c CHECK (a > 0))');
        self::assertNotNull($statement);
        $node = $statement->tree()->find('table_constraint_def')[0] ?? null;
        self::assertNotNull($node);
        $definition = $node;

        self::assertSame('check_constraint', TableElements::child($definition, 'check_constraint')?->name);
        self::assertNull(TableElements::child($definition, 'expr'));
    }

    #[TestWith(['CREATE TABLE t (a INT, PRIMARY KEY (a))', 'constraint_key_type', 'KEY_SYM', true])]
    #[TestWith(['CREATE TABLE t (a INT, INDEX (a))', 'table_constraint_def', 'INDEX_SYM', true])]
    #[TestWith(['CREATE TABLE t (a INT, INDEX (a))', 'table_constraint_def', 'IDENT', false])]
    public function testTokenFindsAKeywordOfTheNode(string $sql, string $node, string $token, bool $found): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $definition = $statement->tree()->find($node)[0] ?? null;
        self::assertNotNull($definition);

        self::assertSame($found, TableElements::token($definition, $token) !== null);
    }
}
