<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\CreateTableChecks;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\CreateTableKeys;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Platform\MySql\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\MySql\Schema\Create\TableElements;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(CreateTableChecks::class)]
#[UsesClass(CreateTableKeys::class)]
#[UsesClass(TableElements::class)]
#[UsesClass(CheckConstraints::class)]
#[UsesClass(DeclaredTable::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(StatementValidator::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(MutationTableLookup::class)]
final class CreateTableChecksTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function providerStatements(): array
    {
        $visible = '4028 A table must have at least one visible column.';

        return [
            '#1539 only a FOREIGN KEY naming an unknown column' => ['CREATE TABLE t (FOREIGN KEY (x) REFERENCES t ON DELETE RESTRICT)', "unknown_column Key column 'x' doesn't exist in table.", $visible],
            'only a PRIMARY KEY naming an unknown column' => ['CREATE TABLE t (PRIMARY KEY (x))', "unknown_column Key column 'x' doesn't exist in table.", $visible],
            'only a functional index naming an unknown column' => ['CREATE TABLE t (INDEX ((x + 1)))', "unknown_column Unknown column 'x'.", $visible],
            'an invisible column and a key naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, PRIMARY KEY (x))', "unknown_column Key column 'x' doesn't exist in table.", $visible],
            'an invisible column declared twice' => ['CREATE TABLE t (a INT INVISIBLE, a INT INVISIBLE)', "duplicate_column Duplicate column name 'a'.", $visible],
            'an invisible column and a duplicate key name' => ['CREATE TABLE t (a INT INVISIBLE, KEY k (a), KEY k (a))', "1061 Duplicate key name 'k'", $visible],
            'an invisible column and a second primary key' => ['CREATE TABLE t (a INT INVISIBLE, PRIMARY KEY (a), PRIMARY KEY (a))', '1068 Multiple primary key defined', $visible],
            'an invisible column and a foreign key to an unknown table' => ['CREATE TABLE t (a INT INVISIBLE, FOREIGN KEY (a) REFERENCES nope (id))', "1824 Failed to open the referenced table 'nope'", $visible],
            'only an invisible column' => ['CREATE TABLE t (a INT INVISIBLE)', $visible, $visible],
            'a column made invisible by its last attribute' => ['CREATE TABLE t (a INT VISIBLE INVISIBLE)', $visible, $visible],
            'invisible columns and a generated one naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, b INT AS (x) INVISIBLE)', $visible, $visible],
            'only an invisible column, of a table that exists' => ['CREATE TABLE items (a INT INVISIBLE)', 'exists', $visible],
            'only an invisible column, IF NOT EXISTS of a table that exists' => ['CREATE TABLE IF NOT EXISTS items (a INT INVISIBLE)', 'exists', $visible],
            'an invisible column and a CHECK naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, CHECK (x > 0))', "3820 Check constraint 't_chk_1' refers to non-existing column 'x'.", "3820 Check constraint 't_chk_1' refers to non-existing column 'x'."],
            'only a CHECK naming an unknown column' => ['CREATE TABLE t (CHECK (x > 0))', "3820 Check constraint 't_chk_1' refers to non-existing column 'x'.", "3820 Check constraint 't_chk_1' refers to non-existing column 'x'."],
            'a CHECK naming an unknown column and a column declared twice' => ['CREATE TABLE t (a INT, a INT, CHECK (x > 0))', "3820 Check constraint 't_chk_1' refers to non-existing column 'x'.", "3820 Check constraint 't_chk_1' refers to non-existing column 'x'."],
            'a column CHECK naming another column' => ['CREATE TABLE t (a INT CHECK (x > 0))', "3813 Column check constraint 't_chk_1' references other column.", "3813 Column check constraint 't_chk_1' references other column."],
            'a visible column and a key naming an unknown column' => ['CREATE TABLE t (a INT, PRIMARY KEY (x))', "unknown_column Key column 'x' doesn't exist in table.", "unknown_column Key column 'x' doesn't exist in table."],
            'a key naming an unknown column, of a table that exists' => ['CREATE TABLE IF NOT EXISTS items (a INT, PRIMARY KEY (x))', 'exists', 'exists'],
            'a foreign key to an unknown table' => ['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES nope (id))', "1824 Failed to open the referenced table 'nope'", "1824 Failed to open the referenced table 'nope'"],
            'a foreign key to an unknown column' => ['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (nope))', "3734 Failed to add the foreign key constraint. Missing column 'nope' for constraint 't_ibfk_1' in the referenced table 'items'", "3734 Failed to add the foreign key constraint. Missing column 'nope' for constraint 't_ibfk_1' in the referenced table 'items'"],
            'a table CHECK naming an unknown column before a column CHECK naming another column' => ['CREATE TABLE t (a INT, CHECK (x > 0), b INT CHECK (a > 0))', "3813 Column check constraint 't_chk_2' references other column.", "3813 Column check constraint 't_chk_2' references other column."],
            'a CHECK naming an unknown column, IF NOT EXISTS of a table that exists' => ['CREATE TABLE IF NOT EXISTS items (a INT, CHECK (x > 0))', "3820 Check constraint 'items_chk_1' refers to non-existing column 'x'.", "3820 Check constraint 'items_chk_1' refers to non-existing column 'x'."],
            'a duplicate key name and a foreign key referencing two columns' => ['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id, value), KEY k (a), KEY k (a))', "1061 Duplicate key name 'k'", "1061 Duplicate key name 'k'"],
            'a CHECK name declared twice' => ['CREATE TABLE t (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT C CHECK (a > 1))', "3822 Duplicate check constraint name 'C'.", "3822 Duplicate check constraint name 'C'."],
            'a CHECK name declared twice and a foreign key to an unknown table' => ['CREATE TABLE t (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a > 1), FOREIGN KEY (a) REFERENCES nope (id))', "1824 Failed to open the referenced table 'nope'", "1824 Failed to open the referenced table 'nope'"],
            'a CHECK name declared twice and only an invisible column' => ['CREATE TABLE t (a INT INVISIBLE, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a > 1))', $visible, $visible],
            'a CHECK name declared twice and a generated column naming an unknown column' => ['CREATE TABLE t (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a > 1), b INT AS (x))', "3822 Duplicate check constraint name 'c'.", "3822 Duplicate check constraint name 'c'."],
            'a CHECK name declared twice, IF NOT EXISTS of a table that exists' => ['CREATE TABLE IF NOT EXISTS items (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a > 1))', 'exists', 'exists'],
            'a generated column naming an unknown column' => ['CREATE TABLE t (a INT, b INT AS (x))', 'validated', 'validated'],
            'a visible column and an invisible one' => ['CREATE TABLE t (a INT, b INT INVISIBLE)', 'validated', 'validated'],
            'a column made visible by its last attribute' => ['CREATE TABLE t (a INT INVISIBLE VISIBLE)', 'validated', 'validated'],
            'LIKE' => ['CREATE TABLE t LIKE items', 'validated', 'validated'],
        ];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerReleases(): iterable
    {
        foreach (self::providerStatements() as $name => [$sql, $late, $early]) {
            foreach (['8.0.44' => $late, '8.4.7' => $late, '8.1.0' => $early, '8.3.0' => $early, '9.0.1' => $early, '9.1.0' => $early] as $version => $expected) {
                yield "{$version}: {$name}" => [$version, $sql, $expected];
            }
        }
    }

    #[DataProvider('providerReleases')]
    public function testAssertValidRefusesAtTheErrorTheReleaseReportsFirst(string $version, string $sql, string $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer($version);
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $checks = new CreateTableChecks($analyzer->semantics()->profile()->grammar);

        try {
            $outcome = $checks->assertValid($statement, (new StatementValidator())->errors($statement), $registry, $sql) ? 'validated' : 'exists';
        } catch (InvalidStatementException $refusal) {
            $outcome = ($refusal->databaseError()->driverErrorCode ?? $refusal->getReason()) . ' ' . ($refusal->databaseError()->message ?? substr($refusal->getMessage(), 23));
        }

        self::assertSame($expected, $outcome);
    }

    /**
     * @param list<string> $columns
     */
    #[TestWith(['8.0.44', 'CREATE TABLE t (a INT INVISIBLE) AS SELECT 1 AS a', ['a']])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT INVISIBLE, b INT INVISIBLE) SELECT 1 AS A', ['A']])]
    public function testAssertVisibleQueryColumnsRefusesAQueryAddingNoVisibleColumnWhereTheReleaseDoes(string $version, string $sql, array $columns): void
    {
        $statement = (new MySqlStatementAnalyzer($version))->analyze($sql);
        self::assertNotNull($statement);
        $checks = new CreateTableChecks((new MySqlStatementAnalyzer($version))->semantics()->profile()->grammar);

        $this->expectExceptionObject(new InvalidStatementException($sql, 'no_visible_column', 'A table must have at least one visible column.'));

        $checks->assertVisibleQueryColumns($statement, [], false, $sql, $columns);
    }

    /**
     * @param list<string>|null $columns
     */
    #[TestWith(['8.0.44', 'CREATE TABLE t (a INT INVISIBLE) AS SELECT 1 AS b', ['b'], false])]
    #[TestWith(['8.0.44', 'CREATE TABLE t (a INT) AS SELECT 1 AS a', ['a'], false])]
    #[TestWith(['8.0.44', 'CREATE TABLE t (a INT INVISIBLE, KEY (a)) AS SELECT 1 AS a', ['a'], false])]
    #[TestWith(['8.0.44', 'CREATE TABLE t (a INT INVISIBLE, CHECK (a > 0)) AS SELECT 1 AS a', ['a'], false])]
    #[TestWith(['8.0.44', 'CREATE TABLE items (a INT INVISIBLE) AS SELECT 1 AS a', ['a'], true])]
    #[TestWith(['8.0.44', 'CREATE TABLE t (a INT INVISIBLE) AS SELECT 1 AS a', null, false])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT INVISIBLE) AS SELECT 1 AS a', ['a'], false])]
    public function testAssertVisibleQueryColumnsLeavesWhatTheReleaseAcceptsOrDoesNotSimulate(string $version, string $sql, ?array $columns, bool $exists): void
    {
        $statement = (new MySqlStatementAnalyzer($version))->analyze($sql);
        self::assertNotNull($statement);
        $checks = new CreateTableChecks((new MySqlStatementAnalyzer($version))->semantics()->profile()->grammar);

        $checks->assertVisibleQueryColumns($statement, [], $exists, $sql, $columns);

        $this->addToAssertionCount(1);
    }

    public function testOrderPlacesTheVisibleColumnRuleWhereTheReleaseAppliesIt(): void
    {
        self::assertSame(['checks', 'exists', 'columns', 'keys', 'foreign', 'visible', 'names'], (new CreateTableChecks(GrammarRelease::MySql847))->order());
        self::assertSame(['checks', 'visible', 'exists', 'columns', 'keys', 'foreign', 'names'], (new CreateTableChecks(GrammarRelease::MySql910))->order());
    }

    public function testReferencesPrimaryKeysNamesTheReleasesThatTakeColumnReferencesForForeignKeys(): void
    {
        $releases = array_values(array_map(
            static fn (GrammarRelease $release): string => $release->value,
            array_filter(GrammarRelease::cases(), static fn (GrammarRelease $release): bool => (new CreateTableChecks($release))->referencesPrimaryKeys()),
        ));

        self::assertSame(['mysql-9.0.1', 'mysql-9.1.0'], $releases);
    }

    public function testVisibleFirstNamesTheReleasesThatApplyTheRuleBeforeTheKeys(): void
    {
        $first = array_values(array_map(
            static fn (GrammarRelease $release): string => $release->value,
            array_filter(GrammarRelease::cases(), static fn (GrammarRelease $release): bool => (new CreateTableChecks($release))->visibleFirst()),
        ));

        self::assertSame(['mysql-8.1.0', 'mysql-8.2.0', 'mysql-8.3.0', 'mysql-9.0.1', 'mysql-9.1.0'], $first);
    }

    #[TestWith(['CREATE TABLE t (a INT)', true])]
    #[TestWith(['CREATE TABLE t (PRIMARY KEY (a))', true])]
    #[TestWith(['CREATE TABLE t LIKE items', false])]
    #[TestWith(['CREATE TABLE t AS SELECT 1 AS a', false])]
    #[TestWith(['CREATE TABLE t (a INT) AS SELECT 1 AS a', false])]
    #[TestWith(['DROP TABLE t', false])]
    public function testDeclaredElementsReturnsTheElementsOfACreateTableThatDeclaresThem(string $sql, bool $declared): void
    {
        $statement = (new MySqlStatementAnalyzer('9.1.0'))->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($declared, (new CreateTableChecks(GrammarRelease::MySql910))->declaredElements($statement) !== null);
    }

    #[TestWith(['CREATE TABLE t (a INT CHECK (a > 0), CHECK (a < 9))', null])]
    #[TestWith(['CREATE TABLE t (a INT, CHECK (a > 0), b INT CHECK (b > 0), CHECK (x > 0))', "3820 Check constraint 't_chk_3' refers to non-existing column 'x'."])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT c CHECK (x > 0))', "3820 Check constraint 'c' refers to non-existing column 'x'."])]
    #[TestWith(['CREATE TABLE t (a INT CHECK (b > 0), b INT)', "3813 Column check constraint 't_chk_1' references other column."])]
    #[TestWith(['CREATE TABLE t (a INT, CHECK (x > 0), b INT CHECK (y > 0))', "3813 Column check constraint 't_chk_2' references other column."])]
    #[TestWith(['CREATE TABLE t (a INT CHECK (x > 0))', "3813 Column check constraint 't_chk_1' references other column."])]
    public function testCheckConstraintsRefusesAConstraintNamingAColumnItMayNot(string $sql, ?string $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer('8.4.7');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $elements = (new CreateTableChecks(GrammarRelease::MySql847))->declaredElements($statement);
        self::assertNotNull($elements);

        $refusal = (new CreateTableChecks(GrammarRelease::MySql847))->checkConstraints($statement, $elements, 't', $sql);

        self::assertSame($expected, $refusal === null ? null : ($refusal->databaseError()->driverErrorCode ?? $refusal->getReason()) . ' ' . ($refusal->databaseError()->message ?? substr($refusal->getMessage(), 23)));
    }

    #[TestWith(['CREATE TABLE t (a INT CHECK (a > 0), CONSTRAINT c CHECK (a < 9))', null])]
    #[TestWith(['CREATE TABLE t (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT C CHECK (a > 1))', "3822 Duplicate check constraint name 'C'."])]
    #[TestWith(['CREATE TABLE t (a INT CHECK (a > 0), CONSTRAINT t_chk_1 CHECK (a < 9))', "3822 Duplicate check constraint name 't_chk_1'."])]
    public function testCheckNamesRefusesAConstraintNameDeclaredTwice(string $sql, ?string $expected): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze($sql);
        self::assertNotNull($statement);
        $elements = (new CreateTableChecks(GrammarRelease::MySql847))->declaredElements($statement);
        self::assertNotNull($elements);

        $refusal = (new CreateTableChecks(GrammarRelease::MySql847))->checkNames($elements, 't', $sql);

        self::assertSame($expected, $refusal === null ? null : $refusal->databaseError()?->driverErrorCode . ' ' . $refusal->databaseError()?->message);
        self::assertSame($expected === null ? null : ['duplicate_check_constraint', 'HY000'], $refusal === null ? null : [$refusal->getReason(), $refusal->databaseError()?->sqlState]);
    }

    public function testCheckConstraintNamesNumbersTheUnnamedConstraintsInTheOrderTheyAreDeclared(): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze('CREATE TABLE t (a INT CHECK (a > 0), CONSTRAINT c CHECK (a > 1), b INT CHECK (b > 0), CHECK (a < b))');
        self::assertNotNull($statement);
        $elements = (new CreateTableChecks(GrammarRelease::MySql847))->declaredElements($statement);
        self::assertNotNull($elements);

        self::assertSame(['t_chk_1', 'c', 't_chk_2', 't_chk_3'], CreateTableChecks::checkConstraintNames($elements, 't'));
    }

    public function testColumnReferencesReturnsTheColumnsANodeNames(): void
    {
        $statement = (new MySqlStatementAnalyzer('8.4.7'))->analyze('CREATE TABLE t (a INT, b INT, CHECK (a < b))');
        self::assertNotNull($statement);
        $check = $statement->tree()->find('check_constraint')[0] ?? null;
        self::assertNotNull($check);

        self::assertSame(['a', 'b'], array_map(static fn (\SqlSemantics\Binding\ColumnReference $reference): string => $reference->name, CreateTableChecks::columnReferences($statement, $check)));
    }

    /**
     * @param list<?string> $columns
     */
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', ['id'], null])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', [null], null])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', ['ID', 'nope'], "3734 Failed to add the foreign key constraint. Missing column 'nope' for constraint 'f' in the referenced table 'items'"])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES nope (id))', ['id'], "1824 Failed to open the referenced table 'nope'"])]
    #[TestWith(['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES t (b))', ['b'], "3734 Failed to add the foreign key constraint. Missing column 'b' for constraint 'f' in the referenced table 't'"])]
    public function testReferencedRefusesAMissingReferencedTableOrColumn(string $sql, array $columns, ?string $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer('8.4.7');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $span = ($statement->tree()->find('references')[0] ?? null)?->span() ?? [0, 0];
        $reference = $statement->tableReferencesIn(new \SqlSemantics\Span($span[0], $span[1]))[0] ?? null;
        self::assertNotNull($reference);

        $refusal = CreateTableChecks::referenced($reference, $columns, 'f', $sql);

        self::assertSame($expected, $refusal === null ? null : $refusal->databaseError()?->driverErrorCode . ' ' . $refusal->databaseError()?->message);
    }

    public function testDuplicateColumnRefusesTheColumnTheAnalysisFoundTwice(): void
    {
        $checks = new CreateTableChecks(GrammarRelease::MySql847);

        self::assertNull($checks->duplicateColumn([new Diagnostic(DiagnosticCode::UnknownColumn, "Unknown column 'x'.")], 'sql'));
        $refusal = $checks->duplicateColumn([new Diagnostic(DiagnosticCode::DuplicateColumn, "Duplicate column name 'a'.")], 'sql');
        self::assertSame(['duplicate_column', "ZTD Invalid Statement: Duplicate column name 'a'."], [$refusal?->getReason(), $refusal?->getMessage()]);
    }

    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id))', null])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES t (b))', "3734 Failed to add the foreign key constraint. Missing column 'b' for constraint 't_ibfk_1' in the referenced table 't'"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT c FOREIGN KEY (a) REFERENCES items (id), FOREIGN KEY (a) REFERENCES items (Nope))', "3734 Failed to add the foreign key constraint. Missing column 'Nope' for constraint 't_ibfk_2' in the referenced table 'items'"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, CONSTRAINT t_ibfk_1 FOREIGN KEY (a) REFERENCES items (id), FOREIGN KEY (a) REFERENCES items (nope))', "1826 Duplicate foreign key constraint name 't_ibfk_1'"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, CONSTRAINT c FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT C FOREIGN KEY (a) REFERENCES nope (id))', "1826 Duplicate foreign key constraint name 'C'"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, CONSTRAINT c FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT c FOREIGN KEY (a) REFERENCES items)', "1239 Incorrect foreign key definition for 'c': Key reference and table reference don't match"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (nope), FOREIGN KEY (a) REFERENCES items)', "3734 Failed to add the foreign key constraint. Missing column 'nope' for constraint 't_ibfk_1' in the referenced table 'items'"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items)', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match"])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id, value))', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match"])]
    #[TestWith(['8.4.7', 'CREATE TEMPORARY TABLE t (a INT, FOREIGN KEY (a) REFERENCES items)', '1215 Cannot add foreign key constraint'])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES nope (id)) ENGINE = MyISAM', null])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, CONSTRAINT c FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT c FOREIGN KEY (a) REFERENCES items (nope)) ENGINE = MyISAM', null])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items) ENGINE = MyISAM', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match"])]
    #[TestWith(['8.4.7', 'CREATE TEMPORARY TABLE t (a INT, FOREIGN KEY (a) REFERENCES items (id)) ENGINE = MyISAM', '1215 Cannot add foreign key constraint'])]
    #[TestWith(['8.4.7', 'CREATE TABLE t (a INT REFERENCES nope (id))', null])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT REFERENCES items (nope))', "3734 Failed to add the foreign key constraint. Missing column 'nope' for constraint 't_ibfk_1' in the referenced table 'items'"])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT REFERENCES nope (id), b INT, FOREIGN KEY (b) REFERENCES items (nope))', "1824 Failed to open the referenced table 'nope'"])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT REFERENCES items (id), b INT REFERENCES items (id), CONSTRAINT t_ibfk_2 FOREIGN KEY (a) REFERENCES items (id))', "1826 Duplicate foreign key constraint name 't_ibfk_2'"])]
    #[TestWith(['9.1.0', 'CREATE TEMPORARY TABLE t (a INT REFERENCES items (id))', '1215 Cannot add foreign key constraint'])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT REFERENCES items)', null])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items)', null])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT PRIMARY KEY, b INT, FOREIGN KEY (b) REFERENCES t)', null])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT REFERENCES nope)', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match"])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES t)', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match"])]
    #[TestWith(['9.1.0', 'CREATE TABLE t (a INT, b INT, FOREIGN KEY (a, b) REFERENCES items)', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match"])]
    public function testForeignKeysRefusesTheFirstForeignKeyMySqlRefuses(string $version, string $sql, ?string $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer($version);
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $checks = new CreateTableChecks($analyzer->semantics()->profile()->grammar);
        $elements = $checks->declaredElements($statement);
        self::assertNotNull($elements);

        $refusal = $checks->foreignKeys($statement, $elements, 't', str_contains($sql, 'TEMPORARY'), $sql);

        self::assertSame($expected, $refusal === null ? null : ($refusal->databaseError()->driverErrorCode ?? $refusal->getReason()) . ' ' . ($refusal->databaseError()->message ?? substr($refusal->getMessage(), 23)));
    }

    public function testForeignKeysTakesThePrimaryKeyOfAReferencedTableWhoseColumnsAreNotAllKnownToMatch(): void
    {
        $analyzer = new MySqlStatementAnalyzer('9.1.0');
        $registry = new TableDefinitionRegistry();
        $other = (new MySqlSchemaParser())->parse('CREATE TABLE other (id INT)');
        self::assertNotNull($other);
        $registry->register('other', $other);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context()?->withTables(new \SqlSemantics\Schema\TableDeclaration(new \SqlSemantics\QualifiedName(null, 'items'), \SqlSemantics\RelationKind::BaseTable, [], complete: false));
        $statement = $analyzer->analyze('CREATE TABLE t (a INT, b INT, FOREIGN KEY (a, b) REFERENCES items)', $context);
        self::assertNotNull($statement);
        $checks = new CreateTableChecks(GrammarRelease::MySql910);
        $elements = $checks->declaredElements($statement);
        self::assertNotNull($elements);

        self::assertNull($checks->foreignKeys($statement, $elements, 't', false, 'sql'));
    }

    public function testRefusalCarriesWhatMySqlReports(): void
    {
        $refusal = CreateTableChecks::refusal('sql', 'reason', '42000', 1061, "Duplicate key name 'k'");

        self::assertSame('reason', $refusal->getReason());
        self::assertSame('ZTD Invalid Statement: Duplicate key name \'k\'', $refusal->getMessage());
        self::assertSame(['42000', 1061, "Duplicate key name 'k'"], [$refusal->databaseError()?->sqlState, $refusal->databaseError()?->driverErrorCode, $refusal->databaseError()?->message]);
    }
}
