<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\UpdateClause;
use ZtdQuery\Platform\MySql\Rewrite\Projection\AssignedExpressions;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;

#[CoversClass(AssignedExpressions::class)]
final class AssignedExpressionsTest extends TestCase
{
    public function testOf(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET age = age + 1, name = age, age = DEFAULT, id = id * 2');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignments = array_map(static fn (Assignment $assignment): array => [$assignment, $assignment->column], $update->assignments);
        $expressions = new AssignedExpressions($statement, SourceText::of($statement), static fn (ColumnReference $column): bool => true);

        self::assertSame(['name' => '(age + 1)', 'age' => '7', 'id' => 'id * 2'], $expressions->of($assignments, ['age' => '7'], true));
    }

    public function testOfReadsTheValuesTheRowsHadWhenNotSequential(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET age = age + 1, name = age, age = DEFAULT, id = id * 2');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignments = array_map(static fn (Assignment $assignment): array => [$assignment, $assignment->column], $update->assignments);
        $expressions = new AssignedExpressions($statement, SourceText::of($statement), static fn (ColumnReference $column): bool => true);

        self::assertSame(['name' => 'age', 'age' => 'NULL', 'id' => 'id * 2'], $expressions->of($assignments, [], false));
    }

    public function testSequential(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET age = age + 1, name = CONCAT(age, AGE, ?)');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignment = $update->assignments[1] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $expressions = new AssignedExpressions($statement, SourceText::of($statement), static fn (ColumnReference $column): bool => true);

        self::assertSame('CONCAT((age + 1), (age + 1), :__ztd_p1)', $expressions->sequential($assignment, ['age' => 'age + 1']));
    }

    public function testSequentialReadsTheValueAnEarlierAssignmentGivesItsColumn(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET age = 1.6, name = age');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignments = array_map(static fn (Assignment $assignment): array => [$assignment, $assignment->column], $update->assignments);
        $expressions = new AssignedExpressions(
            $statement,
            SourceText::of($statement),
            static fn (ColumnReference $column): bool => true,
            static fn (string $column, string $expression): string => "CAST($expression AS SIGNED) /* $column */",
        );

        self::assertSame(['age' => '1.6', 'name' => '(CAST(1.6 AS SIGNED) /* age */)'], $expressions->of($assignments, [], true));
    }

    public function testSequentialLeavesColumnsThatDoNotReadTheRow(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET age = age + 1, name = age');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignment = $update->assignments[1] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $expressions = new AssignedExpressions($statement, SourceText::of($statement), static fn (ColumnReference $column): bool => false);

        self::assertSame('age', $expressions->sequential($assignment, ['age' => 'age + 1']));
    }
}
