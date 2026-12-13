<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Resolution\OmittedColumns;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;

#[CoversClass(OmittedColumns::class)]
final class OmittedColumnsTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[TestWith(['INSERT INTO people (id, score) VALUES (1, 5)', ['name']])]
    #[TestWith(['INSERT INTO people (ID) VALUES (1)', ['name', 'score']])]
    #[TestWith(["INSERT INTO people (id, name, score) VALUES (1, 'a', 5), (2, DEFAULT, 6)", ['name']])]
    #[TestWith(["INSERT INTO people VALUES (1, 'a', 5, DEFAULT, 'n', DEFAULT)", []])]
    #[TestWith(['INSERT INTO people VALUES ()', ['id', 'name', 'score']])]
    #[TestWith(['INSERT INTO people SET id = 1, name = DEFAULT, score = 5', ['name']])]
    #[TestWith(['INSERT INTO people (id, score) SELECT 1, 5', ['name']])]
    public function testOfAnswersTheNotNullColumnsWithoutADefaultTheStatementLeavesOut(string $sql, array $expected): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL, score INT NOT NULL, grade INT NOT NULL DEFAULT 1, note VARCHAR(10), seq INT AS (score + 1) NOT NULL)');
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertSame($expected, (new OmittedColumns())->of($insert, $definition, $statement->toString()));
    }

    public function testOfAnswersNothingForATableItDoesNotKnow(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO t (id) VALUES (1)');
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertSame([], (new OmittedColumns())->of($insert, null, $statement->toString()));
    }

    public function testGivenAnswersTheColumnsGivenAValueInEveryRow(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL)');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze("INSERT INTO people VALUES (1, 'a'), (DEFAULT, 'b')");
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertSame(['name'], (new OmittedColumns())->given($insert, $definition, $statement->toString()));
    }
}
