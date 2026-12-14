<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\CreateTableChecks;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\CreateTableKeys;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Platform\MySql\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\MySql\Schema\Create\TableElements;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(CreateTableKeys::class)]
#[UsesClass(CreateTableChecks::class)]
#[UsesClass(TableElements::class)]
#[UsesClass(CheckConstraints::class)]
#[UsesClass(DeclaredTable::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(StatementValidator::class)]
#[UsesClass(TableDeclarations::class)]
final class CreateTableKeysTest extends TestCase
{
    #[TestWith(['CREATE TABLE t (a INT, KEY k (a), KEY k (a))', "1061 Duplicate key name 'k'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY k (a), UNIQUE KEY K (b))', "1061 Duplicate key name 'K'"])]
    #[TestWith(['CREATE TABLE t (a INT UNIQUE, b INT, UNIQUE KEY a (b))', "1061 Duplicate key name 'a'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, UNIQUE (a), KEY a (b))', "1061 Duplicate key name 'a'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY (a), KEY (a))', null])]
    #[TestWith(['CREATE TABLE t (a INT PRIMARY KEY, b INT PRIMARY KEY)', '1068 Multiple primary key defined'])]
    #[TestWith(['CREATE TABLE t (a INT PRIMARY KEY, PRIMARY KEY (a))', '1068 Multiple primary key defined'])]
    #[TestWith(['CREATE TABLE t (a INT, PRIMARY KEY (a), PRIMARY KEY (a))', '1068 Multiple primary key defined'])]
    #[TestWith(['CREATE TABLE t (a INT, KEY (a, a))', "1060 Duplicate column name 'a'"])]
    #[TestWith(['CREATE TABLE t (a INT, UNIQUE (a, A))', "1060 Duplicate column name 'A'"])]
    #[TestWith(['CREATE TABLE t (a INT, KEY `PRIMARY` (a))', "1280 Incorrect index name 'PRIMARY'"])]
    #[TestWith(['CREATE TABLE t (a INT, UNIQUE KEY `primary` (a))', "1280 Incorrect index name 'primary'"])]
    #[TestWith(['CREATE TABLE t (a INT, KEY k (a), CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY k (b), CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id))', "1061 Duplicate key name 'k'"])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id, value))', null])]
    #[TestWith(['CREATE TABLE t (a INT, KEY k (a), KEY k (x))', "1061 Duplicate key name 'k'"])]
    #[TestWith(['CREATE TABLE t (a INT, KEY k (x), KEY k (a))', "unknown_column Key column 'x' doesn't exist in table."])]
    #[TestWith(['CREATE TABLE t (a INT, KEY k (a), KEY k (a, a))', "1061 Duplicate key name 'k'"])]
    #[TestWith(['CREATE TABLE t (a INT, PRIMARY KEY (a), PRIMARY KEY (x))', '1068 Multiple primary key defined'])]
    #[TestWith(['CREATE TABLE t (a INT, PRIMARY KEY (x), PRIMARY KEY (a))', "unknown_column Key column 'x' doesn't exist in table."])]
    #[TestWith(['CREATE TABLE t (a INT, KEY `PRIMARY` (x))', "1280 Incorrect index name 'PRIMARY'"])]
    #[TestWith(['CREATE TABLE t (a INT, KEY (x), KEY `PRIMARY` (a))', "unknown_column Key column 'x' doesn't exist in table."])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, PRIMARY KEY (a), UNIQUE KEY `PRIMARY` (b))', "1280 Incorrect index name 'PRIMARY'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY (a), KEY (a), KEY a_2 (b))', "1061 Duplicate key name 'a_2'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY (a), UNIQUE KEY a_2 (b), KEY (a))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, KEY ((a + 1)), KEY functional_index (b))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT k UNIQUE KEY k2 (a), KEY k (b))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT k PRIMARY KEY (a), KEY k (b))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, FOREIGN KEY (a) REFERENCES items (id), KEY a (b))', "1061 Duplicate key name 'a'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT f FOREIGN KEY fi (a) REFERENCES items (id), KEY fi (b))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT k2 FOREIGN KEY (a) REFERENCES items (id), KEY k2 (b))', "1061 Duplicate key name 'k2'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT k2 FOREIGN KEY (a) REFERENCES items (id), KEY k (b))', null])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT k FOREIGN KEY (a, b) REFERENCES items (id, value), CONSTRAINT k2 FOREIGN KEY (a) REFERENCES items (id), KEY k (b))', "1061 Duplicate key name 'k'"])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, FOREIGN KEY (a) REFERENCES items (id), FOREIGN KEY (a) REFERENCES items (id), KEY a (b))', "1061 Duplicate key name 'a'"])]
    #[TestWith(['CREATE TABLE t (FOREIGN KEY (x) REFERENCES t ON DELETE RESTRICT)', "unknown_column Key column 'x' doesn't exist in table."])]
    public function testRefusalAnswersTheFirstKeyMySqlRefuses(string $sql, ?string $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer('8.4.7');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($list);
        $keys = new CreateTableKeys(TableElements::of($list), (new StatementValidator())->errors($statement), $sql);

        $refusal = $keys->refusal();

        self::assertSame($expected, $refusal === null ? null : ($refusal->databaseError()->driverErrorCode ?? $refusal->getReason()) . ' ' . ($refusal->databaseError()->message ?? substr($refusal->getMessage(), 23)));
    }

    public function testKeptDropsTheIndexOfAForeignKeyThatAnotherKeyServes(): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze('CREATE TABLE t (a INT, b INT, CONSTRAINT f FOREIGN KEY (a) REFERENCES items (id), KEY k (a, b), CONSTRAINT g FOREIGN KEY (b) REFERENCES items (id))');
        self::assertNotNull($statement);
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($list);

        $keys = (new CreateTableKeys(TableElements::of($list), [], ''))->kept();

        self::assertSame([['k', false], ['g', true]], array_map(static fn (array $key): array => [$key['name'], $key['generated']], $keys));
    }

    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT f FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT g FOREIGN KEY (a) REFERENCES items (id))', 'g'])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT f FOREIGN KEY (a, b) REFERENCES items (id, value), CONSTRAINT g FOREIGN KEY (a) REFERENCES items (id))', 'f'])]
    #[TestWith(['CREATE TABLE t (a INT, b INT, CONSTRAINT f FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT g FOREIGN KEY (a, b) REFERENCES items (id, value))', 'g'])]
    public function testKeptComparesEachKeyWithTheKeysBeforeIt(string $sql, string $kept): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($list);

        self::assertSame([$kept], array_map(static fn (array $key): ?string => $key['name'], (new CreateTableKeys(TableElements::of($list), [], ''))->kept()));
    }

    /**
     * @param list<?string> $a
     * @param list<?string> $b
     */
    #[TestWith([['a'], true, ['a', 'b'], false, true])]
    #[TestWith([['a', 'b'], false, ['A'], true, true])]
    #[TestWith([['b'], true, ['a', 'b'], false, false])]
    #[TestWith([['a'], false, ['a'], false, false])]
    #[TestWith([['a', 'b'], true, ['a'], true, true])]
    #[TestWith([[null], true, [null], false, false])]
    public function testServesAnswersWhetherTheIndexOfAForeignKeyBeginsTheOtherKey(array $a, bool $aGenerated, array $b, bool $bGenerated, bool $serves): void
    {
        self::assertSame($serves, CreateTableKeys::serves(['columns' => $a, 'generated' => $aGenerated], ['columns' => $b, 'generated' => $bGenerated]));
    }

    #[TestWith(['CREATE TABLE t (a INT, KEY (a, a, x))', "1060 Duplicate column name 'a'"])]
    #[TestWith(['CREATE TABLE t (a INT, KEY (x, a, a))', "unknown_column Key column 'x' doesn't exist in table."])]
    #[TestWith(['CREATE TABLE t (a INT, KEY (a, (a + 1)))', null])]
    public function testColumnRefusalAnswersTheFirstColumnTheTableLacksOrTheKeyRepeats(string $sql, ?string $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer('8.4.7');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $list = $statement->tree()->find('table_element_list')[0] ?? null;
        self::assertNotNull($list);
        $keys = new CreateTableKeys(TableElements::of($list), (new StatementValidator())->errors($statement), $sql);
        $key = TableElements::of($list)->keys[0];

        $refusal = $keys->columnRefusal($key['node'], $key['columns']);

        self::assertSame($expected, $refusal === null ? null : ($refusal->databaseError()->driverErrorCode ?? $refusal->getReason()) . ' ' . ($refusal->databaseError()->message ?? substr($refusal->getMessage(), 23)));
    }

    public function testMismatchNamesTheForeignKeyOrSaysItHasNone(): void
    {
        self::assertSame("Incorrect foreign key definition for 'c': Key reference and table reference don't match", CreateTableKeys::mismatch('c', 'x')->databaseError()?->message);
        self::assertSame("Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match", CreateTableKeys::mismatch(null, 'x')->databaseError()?->message);
        $refusal = CreateTableKeys::mismatch(null, 'x');
        self::assertSame(['42000', 1239, 'foreign_key_definition'], [$refusal->databaseError()?->sqlState, $refusal->databaseError()?->driverErrorCode, $refusal->getReason()]);
    }
}
