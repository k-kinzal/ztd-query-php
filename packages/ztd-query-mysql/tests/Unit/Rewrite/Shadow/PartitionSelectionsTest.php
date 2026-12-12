<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\PartitionSelections;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;

#[CoversClass(PartitionSelections::class)]
final class PartitionSelectionsTest extends TestCase
{
    public function testEdits(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE parts (id INT) PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN (20))');
        self::assertNotNull($definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT * FROM parts PARTITION (p0, p1) JOIN parts PARTITION (p1) AS x ON x.id = parts.id JOIN parts y ON 1';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $source = SourceText::of($statement);
        $selections = new PartitionSelections(new ShadowRelations(['parts' => TableContextBuilder::contextFromDefinition($definition, [])]), $analyzer->decoder());

        $edits = $selections->edits(new StatementTokens($statement), $source, $sql);

        self::assertSame(
            'SELECT * FROM (SELECT * FROM parts WHERE ((id) IS NULL OR (id) < 10) OR ((id) >= 10 AND (id) < 20)) AS parts'
            . ' JOIN (SELECT * FROM parts WHERE ((id) >= 10 AND (id) < 20)) AS x ON x.id = parts.id JOIN parts y ON 1',
            $source->withEdits($edits)->slice($statement->span()),
        );
    }

    public function testEditsRejectAPartitionTheTableDoesNotDefine(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE parts (id INT) PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10))');
        self::assertNotNull($definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT * FROM parts PARTITION (p9)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $selections = new PartitionSelections(new ShadowRelations(['parts' => TableContextBuilder::contextFromDefinition($definition, [])]), $analyzer->decoder());

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('PARTITION selection');
        $selections->edits(new StatementTokens($statement), SourceText::of($statement), $sql);
    }

    public function testEditsRejectASelectionOnATableThatIsNotPartitioned(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE plain (id INT)');
        self::assertNotNull($definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT * FROM plain PARTITION (p0)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $selections = new PartitionSelections(new ShadowRelations(['plain' => TableContextBuilder::contextFromDefinition($definition, [])]), $analyzer->decoder());

        $this->expectException(UnsupportedSqlException::class);
        $selections->edits(new StatementTokens($statement), SourceText::of($statement), $sql);
    }

    public function testEdit(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE parts (id INT) PARTITION BY LIST (id) (PARTITION p0 VALUES IN (1, 2), PARTITION `P 1` VALUES IN (3))');
        self::assertNotNull($definition);
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT * FROM parts PARTITION (p0, `P 1`) WHERE id > ?';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $table = (new StatementTokens($statement))->nodes('single_table')[0] ?? null;
        self::assertNotNull($table);
        $selections = new PartitionSelections(new ShadowRelations(['parts' => TableContextBuilder::contextFromDefinition($definition, [])]), $analyzer->decoder());

        self::assertEquals(
            [new Span(14, 41), '(SELECT * FROM parts WHERE ((id) IN (1, 2)) OR ((id) IN (3))) AS parts'],
            $selections->edit($table, SourceText::of($statement), $sql),
        );
    }

    public function testEditLeavesATableTheShadowDoesNotHold(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT * FROM parts PARTITION (p0)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $table = (new StatementTokens($statement))->nodes('single_table')[0] ?? null;
        self::assertNotNull($table);

        self::assertNull((new PartitionSelections(new ShadowRelations([]), $analyzer->decoder()))->edit($table, SourceText::of($statement), $sql));
    }

    public function testParts(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM parts PARTITION (p0) AS x, parts');
        self::assertNotNull($statement);
        $tables = (new StatementTokens($statement))->nodes('single_table');
        $selected = $tables[0] ?? null;
        self::assertNotNull($selected);
        $plain = $tables[1] ?? null;
        self::assertNotNull($plain);
        $selections = new PartitionSelections(new ShadowRelations([]), $analyzer->decoder());

        [$ident, $partitions, $alias] = $selections->parts($selected);
        self::assertSame('table_ident', $ident?->name);
        self::assertSame('opt_use_partition', $partitions?->name);
        self::assertTrue($alias);
        [$ident, $partitions, $alias] = $selections->parts($plain);
        self::assertSame('table_ident', $ident?->name);
        self::assertNull($partitions);
        self::assertFalse($alias);
    }

    public function testNames(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM parts PARTITION (p0, `P 1`)');
        self::assertNotNull($statement);
        $table = (new StatementTokens($statement))->nodes('single_table')[0] ?? null;
        self::assertNotNull($table);
        $selections = new PartitionSelections(new ShadowRelations([]), $analyzer->decoder());
        [, $partitions] = $selections->parts($table);
        self::assertNotNull($partitions);

        self::assertSame(['p0', 'P 1'], $selections->names($partitions));
    }
}
