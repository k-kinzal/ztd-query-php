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
use SqlSemantics\Span;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\VisibleColumnRule;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(VisibleColumnRule::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(StatementValidator::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(MutationTableLookup::class)]
final class VisibleColumnRuleTest extends TestCase
{
    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function providerStatements(): array
    {
        return [
            // Whether MySQL 8.0 and 8.4, then 8.1 to 8.3 and 9.0 and later, refuse the statement for having no visible
            // column before any other error, as 8.0.44, 8.1.0, 8.2.0, 8.3.0, 8.4.7, 9.0.1 and 9.1.0 answer. The
            // session holds the table `items`.
            '#1539 only a FOREIGN KEY naming an unknown column' => ['CREATE TABLE t (FOREIGN KEY (x) REFERENCES t ON DELETE RESTRICT)', false, true],
            'only a PRIMARY KEY naming an unknown column' => ['CREATE TABLE t (PRIMARY KEY (x))', false, true],
            'only a UNIQUE key naming an unknown column' => ['CREATE TABLE t (UNIQUE (x))', false, true],
            'only an INDEX naming an unknown column' => ['CREATE TABLE t (INDEX (x))', false, true],
            'only a functional index naming an unknown column' => ['CREATE TABLE t (INDEX ((x + 1)))', false, true],
            'an invisible column and a key naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, PRIMARY KEY (x))', false, true],
            'an invisible column declared twice' => ['CREATE TABLE t (a INT INVISIBLE, a INT INVISIBLE)', false, true],
            'only an invisible column' => ['CREATE TABLE t (a INT INVISIBLE)', true, true],
            'a column made invisible by its last attribute' => ['CREATE TABLE t (a INT VISIBLE INVISIBLE)', true, true],
            'invisible columns and a generated one naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, b INT AS (x) INVISIBLE)', true, true],
            'only an invisible column, of a table that exists' => ['CREATE TABLE items (a INT INVISIBLE)', false, true],
            'only an invisible column, IF NOT EXISTS of a table that exists' => ['CREATE TABLE IF NOT EXISTS items (a INT INVISIBLE)', false, true],
            'an invisible column and a CHECK naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, CHECK (x > 0))', false, false],
            'only a CHECK naming an unknown column' => ['CREATE TABLE t (CHECK (x > 0))', false, false],
            'a visible column and a key naming an unknown column' => ['CREATE TABLE t (a INT, PRIMARY KEY (x))', false, false],
            'a visible column and an invisible one' => ['CREATE TABLE t (a INT, b INT INVISIBLE)', false, false],
            'a column made visible by its last attribute' => ['CREATE TABLE t (a INT INVISIBLE VISIBLE)', false, false],
            'LIKE' => ['CREATE TABLE t LIKE items', false, false],
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerRefused(): iterable
    {
        foreach (self::providerStatements() as $name => [$sql, $late, $early]) {
            foreach (['8.0.44' => $late, '8.4.7' => $late, '8.1.0' => $early, '8.3.0' => $early, '9.0.1' => $early, '9.1.0' => $early] as $version => $refused) {
                if ($refused) {
                    yield "{$version}: {$name}" => [$version, $sql];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerLeft(): iterable
    {
        foreach (self::providerStatements() as $name => [$sql, $late, $early]) {
            foreach (['8.0.44' => $late, '8.4.7' => $late, '8.1.0' => $early, '8.3.0' => $early, '9.0.1' => $early, '9.1.0' => $early] as $version => $refused) {
                if (!$refused) {
                    yield "{$version}: {$name}" => [$version, $sql];
                }
            }
        }
    }

    #[DataProvider('providerRefused')]
    public function testAssertVisibleColumnRefusesWhereTheReleaseDoes(string $version, string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer($version);
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new InvalidStatementException($sql, 'no_visible_column', 'A table must have at least one visible column.'));

        (new VisibleColumnRule($analyzer->semantics()->profile()->grammar))->assertVisibleColumn($statement, (new StatementValidator())->errors($statement), $registry, $sql);
    }

    #[DataProvider('providerLeft')]
    public function testAssertVisibleColumnLeavesWhatTheReleaseReportsFirstOrAccepts(string $version, string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $items = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($items);
        $registry->register('items', $items);
        $analyzer = new MySqlStatementAnalyzer($version);
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        (new VisibleColumnRule($analyzer->semantics()->profile()->grammar))->assertVisibleColumn($statement, (new StatementValidator())->errors($statement), $registry, $sql);

        $this->addToAssertionCount(1);
    }

    public function testAppliedFirstNamesTheReleasesThatApplyTheRuleBeforeTheKeys(): void
    {
        $first = array_values(array_map(
            static fn (GrammarRelease $release): string => $release->value,
            array_filter(GrammarRelease::cases(), static fn (GrammarRelease $release): bool => (new VisibleColumnRule($release))->appliedFirst()),
        ));

        self::assertSame(['mysql-8.1.0', 'mysql-8.2.0', 'mysql-8.3.0', 'mysql-9.0.1', 'mysql-9.1.0'], $first);
    }

    #[TestWith(['CREATE TABLE t (a INT)', true])]
    #[TestWith(['CREATE TABLE t (PRIMARY KEY (a))', true])]
    #[TestWith(['CREATE TABLE t LIKE items', false])]
    #[TestWith(['CREATE TABLE t AS SELECT 1 AS a', false])]
    #[TestWith(['DROP TABLE t', false])]
    public function testDeclaredElementsReturnsTheElementsOfACreateTableThatDeclaresThem(string $sql, bool $declared): void
    {
        $statement = (new MySqlStatementAnalyzer('9.1.0'))->analyze($sql);
        self::assertNotNull($statement);

        $elements = (new VisibleColumnRule(GrammarRelease::MySql910))->declaredElements($statement);

        self::assertSame($declared, $elements?->name === 'table_element_list');
    }

    #[TestWith(['CREATE TABLE t (a INT)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE, b INT)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE VISIBLE)', true])]
    #[TestWith(['CREATE TABLE t (a INT INVISIBLE)', false])]
    #[TestWith(['CREATE TABLE t (a INT VISIBLE INVISIBLE, b INT AS (1) INVISIBLE)', false])]
    #[TestWith(['CREATE TABLE t (PRIMARY KEY (a))', false])]
    public function testHasVisibleColumnReadsTheLastVisibilityOfEachColumn(string $sql, bool $visible): void
    {
        $rule = new VisibleColumnRule(GrammarRelease::MySql910);
        $statement = (new MySqlStatementAnalyzer('9.1.0'))->analyze($sql);
        self::assertNotNull($statement);
        $elements = $rule->declaredElements($statement);
        self::assertNotNull($elements);

        self::assertSame($visible, $rule->hasVisibleColumn($elements));
    }

    #[TestWith([GrammarRelease::MySql847, 'z', true])]
    #[TestWith([GrammarRelease::MySql847, 'x', true])]
    #[TestWith([GrammarRelease::MySql847, 'y', false])]
    #[TestWith([GrammarRelease::MySql910, 'z', true])]
    #[TestWith([GrammarRelease::MySql910, 'x', false])]
    #[TestWith([GrammarRelease::MySql910, 'y', false])]
    public function testReportedFirstPlacesTheErrorOfEachPartBeforeOrAfterTheRule(GrammarRelease $release, string $column, bool $first): void
    {
        $sql = 'CREATE TABLE t (a INT INVISIBLE, b INT AS (y) INVISIBLE, CHECK (z > 0), PRIMARY KEY (x))';
        $statement = (new MySqlStatementAnalyzer('9.1.0'))->analyze($sql);
        self::assertNotNull($statement);
        $create = $statement->tree()->find('create_table_stmt')[0] ?? null;
        self::assertNotNull($create);
        $offset = strrpos($sql, $column);
        self::assertNotFalse($offset);

        self::assertSame($first, (new VisibleColumnRule($release))->reportedFirst($create, new Diagnostic(DiagnosticCode::UnknownColumn, '', new Span($offset, $offset + 1))));
    }

    #[TestWith([13, 14, true])]
    #[TestWith([16, 17, true])]
    #[TestWith([14, 17, false])]
    public function testWithinAnswersWhetherTheErrorLiesInANode(int $start, int $end, bool $within): void
    {
        $statement = (new MySqlStatementAnalyzer('9.1.0'))->analyze('CREATE TABLE t (a INT)');
        self::assertNotNull($statement);
        $nodes = [...$statement->tree()->find('table_ident'), ...$statement->tree()->find('column_def')];

        self::assertSame($within, (new VisibleColumnRule(GrammarRelease::MySql910))->within($nodes, new Diagnostic(DiagnosticCode::UnknownColumn, '', new Span($start, $end))));
        self::assertFalse((new VisibleColumnRule(GrammarRelease::MySql910))->within($nodes, new Diagnostic(DiagnosticCode::UnknownColumn, '')));
    }
}
