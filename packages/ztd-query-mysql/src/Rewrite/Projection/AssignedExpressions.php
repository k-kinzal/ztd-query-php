<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use Closure;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;

/**
 * The values a list of assignments gives the columns of one row, as MySQL works them out.
 *
 * MySQL assigns the columns of a single-table UPDATE, and of ON DUPLICATE KEY UPDATE, from left to right: an
 * assignment that reads a column assigned before it reads the new value. A multi-table UPDATE reads the values the
 * rows had. Each value is read as its expression, with every column assigned before it, when the assignments are
 * sequential, read as the value the expression that column was assigned gives the column.
 *
 * A column an expression reads without naming its table can be written with the table's name or alias, so that the
 * expression reads the same column wherever it is placed.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class AssignedExpressions
{
    /**
     * @param Closure(ColumnReference): bool $readsRow Whether a column reference reads the row being assigned
     * @param Closure(string, string, bool): string|null $converted The value an expression gives a column, given the
     *     column, the expression and whether the expression is the column's default; an assignment that reads a column
     *     assigned before it reads this value
     * @param Closure(ColumnReference): (string|null)|null $qualified What an unqualified column reference that reads
     *     the row is written as, or null to leave it as written
     */
    public function __construct(
        private Statement $statement,
        private SourceText $source,
        private Closure $readsRow,
        private ?Closure $converted = null,
        private ?Closure $qualified = null,
    ) {
    }

    /**
     * Returns the expression each column is assigned, the last assignment of a column winning.
     *
     * @param list<array{Assignment, string}> $assignments Each assignment with the column it names, as held
     * @param array<string, string> $defaults Default expressions by column, for `col = DEFAULT`
     * @return array<string, string> Column => expression
     */
    public function of(array $assignments, array $defaults, bool $sequential): array
    {
        $assigned = [];
        $defaulted = [];
        foreach ($assignments as [$assignment, $column]) {
            $value = $assignment->isDefault
                ? ($defaults[$column] ?? 'NULL')
                : ($sequential ? $this->sequential($assignment, $assigned, $defaulted) : $this->sequential($assignment, [], []));
            unset($assigned[$column]);
            $assigned[$column] = $value;
            $defaulted[$column] = $assignment->isDefault;
        }
        return $assigned;
    }

    /**
     * Returns the columns whose last assignment is `DEFAULT`.
     *
     * @param list<array{Assignment, string}> $assignments Each assignment with the column it names, as held
     * @return array<string, bool> Column => whether it is assigned its default
     */
    public function defaulted(array $assignments): array
    {
        $defaulted = [];
        foreach ($assignments as [$assignment, $column]) {
            $defaulted[$column] = $assignment->isDefault;
        }
        return $defaulted;
    }

    /**
     * Returns an assignment's expression with the columns assigned before it read as their new values, and the
     * other columns of the row written as {@see $qualified} says.
     *
     * @param array<string, string> $assigned
     * @param array<string, bool> $defaulted Whether each column assigned before was assigned its default
     */
    public function sequential(Assignment $assignment, array $assigned, array $defaulted = []): string
    {
        $edits = [];
        foreach ($this->statement->columnReferencesIn($assignment->valueSpan) as $column) {
            if (!($this->readsRow)($column)) {
                continue;
            }
            $replaced = false;
            foreach ($assigned as $name => $expression) {
                if (strcasecmp($name, $column->column->name ?? $column->name) === 0) {
                    $edits[] = [$column->span, '(' . ($this->converted === null ? $expression : ($this->converted)($name, $expression, $defaulted[$name] ?? false)) . ')'];
                    $replaced = true;
                }
            }
            $qualified = $replaced || $column->qualifier !== null || $this->qualified === null ? null : ($this->qualified)($column);
            if ($qualified !== null) {
                $edits[] = [$column->span, $qualified];
            }
        }
        return $this->source->withEdits($edits)->slice($assignment->valueSpan);
    }
}
