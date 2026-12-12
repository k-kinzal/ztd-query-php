<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Partition;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Schema\Partition\PartitionClause;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\Partition\TablePartitioning;

#[CoversClass(PartitionClause::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(TokenDecoder::class)]
final class PartitionClauseTest extends TestCase
{
    public function testOfIsNullWithoutPartitioning(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT)');
        self::assertNotNull($statement);

        self::assertNull((new PartitionClause())->of($statement));
    }

    public function testOfReadsRangePartitionsFromTheBoundBeforeUpToTheirOwn(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze(
            'CREATE TABLE t (id INT) PARTITION BY RANGE (id) ('
            . 'PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN (20), PARTITION `p``max` VALUES LESS THAN MAXVALUE)',
        );
        self::assertNotNull($statement);

        self::assertEquals(
            new TablePartitioning([
                'p0' => '(id) IS NULL OR (id) < 10',
                'p1' => '(id) >= 10 AND (id) < 20',
                'p`max' => '(id) >= 20',
            ]),
            (new PartitionClause())->of($statement),
        );
    }

    public function testOfReadsASingleMaxvaluePartitionAsHoldingEveryRow(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT) PARTITION BY RANGE (id) (PARTITION pall VALUES LESS THAN MAXVALUE)');
        self::assertNotNull($statement);

        self::assertEquals(new TablePartitioning(['pall' => 'TRUE']), (new PartitionClause())->of($statement));
    }

    public function testOfReadsRangeColumnsOverOneColumn(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze(
            "CREATE TABLE t (d DATE) PARTITION BY RANGE COLUMNS (d) (PARTITION p0 VALUES LESS THAN ('2024-01-01'), PARTITION p1 VALUES LESS THAN MAXVALUE)",
        );
        self::assertNotNull($statement);

        self::assertEquals(
            new TablePartitioning(['p0' => "(d) IS NULL OR (d) < '2024-01-01'", 'p1' => "(d) >= '2024-01-01'"]),
            (new PartitionClause())->of($statement),
        );
    }

    public function testOfReadsListPartitionsWithNull(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze(
            'CREATE TABLE t (id INT) PARTITION BY LIST (id) ('
            . 'PARTITION p0 VALUES IN (1, 2), PARTITION p1 VALUES IN (NULL), PARTITION p2 VALUES IN (3, NULL))',
        );
        self::assertNotNull($statement);

        self::assertEquals(
            new TablePartitioning([
                'p0' => '(id) IN (1, 2)',
                'p1' => '(id) IS NULL',
                'p2' => '((id) IN (3) OR (id) IS NULL)',
            ]),
            (new PartitionClause())->of($statement),
        );
    }

    public function testOfReadsRangePartitionsOverAnExpressionWithSubpartitions(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze(
            'CREATE TABLE t (id INT, d DATE) PARTITION BY RANGE (YEAR(d)) SUBPARTITION BY HASH (id) SUBPARTITIONS 2 ('
            . 'PARTITION p0 VALUES LESS THAN (2000), PARTITION p1 VALUES LESS THAN MAXVALUE)',
        );
        self::assertNotNull($statement);

        self::assertEquals(
            new TablePartitioning(['p0' => '(YEAR(d)) IS NULL OR (YEAR(d)) < 2000', 'p1' => '(YEAR(d)) >= 2000']),
            (new PartitionClause())->of($statement),
        );
    }

    #[TestWith(['CREATE TABLE t (id INT) PARTITION BY HASH (id) PARTITIONS 4'])]
    #[TestWith(['CREATE TABLE t (id INT) PARTITION BY KEY (id) PARTITIONS 2'])]
    #[TestWith(['CREATE TABLE t (a INT, b INT) PARTITION BY RANGE COLUMNS (a, b) (PARTITION p0 VALUES LESS THAN (1, 2))'])]
    public function testOfReadsOtherPartitioningAsPartitionsOfUnknownRows(string $sql): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertEquals(new TablePartitioning([]), (new PartitionClause())->of($statement));
    }

    public function testExpressionReturnsTheParenthesizedExpression(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (d DATE) PARTITION BY RANGE (YEAR(d)) (PARTITION p0 VALUES LESS THAN (2000))');
        self::assertNotNull($statement);

        self::assertSame('(YEAR(d))', (new PartitionClause())->expression($statement->tree()->find('part_type_def')[0], $statement->toString()));
    }

    public function testExpressionIsNullOverSeveralColumns(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (a INT, b INT) PARTITION BY RANGE COLUMNS (a, b) (PARTITION p0 VALUES LESS THAN (1, 2))');
        self::assertNotNull($statement);

        self::assertNull((new PartitionClause())->expression($statement->tree()->find('part_type_def')[0], $statement->toString()));
    }

    public function testRangeReturnsThePredicatesOfRangePartitions(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT) PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN (20))');
        self::assertNotNull($statement);

        self::assertSame(
            ['p0' => '(id) IS NULL OR (id) < 10', 'p1' => '(id) >= 10 AND (id) < 20'],
            (new PartitionClause())->range('(id)', $statement->tree()->find('part_definition'), $statement->toString()),
        );
    }

    public function testRangeIsEmptyForPartitionsWithoutABound(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT) PARTITION BY LIST (id) (PARTITION p0 VALUES IN (1, 2))');
        self::assertNotNull($statement);

        self::assertSame([], (new PartitionClause())->range('(id)', $statement->tree()->find('part_definition'), $statement->toString()));
    }

    public function testListReturnsThePredicatesOfListPartitions(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT) PARTITION BY LIST (id) (PARTITION p0 VALUES IN (1, 2), PARTITION p1 VALUES IN (NULL))');
        self::assertNotNull($statement);

        self::assertSame(
            ['p0' => '(id) IN (1, 2)', 'p1' => '(id) IS NULL'],
            (new PartitionClause())->list('(id)', $statement->tree()->find('part_definition'), $statement->toString()),
        );
    }

    public function testListIsEmptyForPartitionsWithoutValues(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT) PARTITION BY HASH (id) (PARTITION p0, PARTITION p1)');
        self::assertNotNull($statement);

        self::assertSame([], (new PartitionClause())->list('(id)', $statement->tree()->find('part_definition'), $statement->toString()));
    }

    public function testNameReadsTheDecodedPartitionName(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT) PARTITION BY LIST (id) (PARTITION `p``0` VALUES IN (1))');
        self::assertNotNull($statement);

        self::assertSame('p`0', (new PartitionClause())->name($statement->tree()->find('part_definition')[0]));
    }

    public function testNameReadsADoubleQuotedNameWithTheGivenDecoder(): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, \SqlSemantics\Platform\MySql\Mode::fromString('ANSI_QUOTES'));
        $statement = $analyzer->analyze('CREATE TABLE t (id INT) PARTITION BY LIST (id) (PARTITION "P""0" VALUES IN (1))');
        self::assertNotNull($statement);

        self::assertSame('P"0', (new PartitionClause($analyzer->decoder()))->name($statement->tree()->find('part_definition')[0]));
    }
}
