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
 * @visibility ZtdQuery\Platform\MySql
 */
final class AssignedExpressions
{
    /**
     * @param Closure(ColumnReference): bool $readsRow Whether a column reference reads the row being assigned
     * @param Closure(string, string): string|null $converted The value an expression gives a column, given the column
     *     and the expression; an assignment that reads a column assigned before it reads this value
     */
    public function __construct(
        private Statement $statement,
        private SourceText $source,
        private Closure $readsRow,
        private ?Closure $converted = null,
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
        foreach ($assignments as [$assignment, $column]) {
            $value = $assignment->isDefault
                ? ($defaults[$column] ?? 'NULL')
                : ($sequential ? $this->sequential($assignment, $assigned) : $this->source->slice($assignment->valueSpan));
            unset($assigned[$column]);
            $assigned[$column] = $value;
        }
        return $assigned;
    }

    /**
     * Returns an assignment's expression with the columns assigned before it read as their new values.
     *
     * @param array<string, string> $assigned
     */
    public function sequential(Assignment $assignment, array $assigned): string
    {
        $edits = [];
        foreach ($this->statement->columnReferencesIn($assignment->valueSpan) as $column) {
            if (!($this->readsRow)($column)) {
                continue;
            }
            foreach ($assigned as $name => $expression) {
                if (strcasecmp($name, $column->column->name ?? $column->name) === 0) {
                    $edits[] = [$column->span, '(' . ($this->converted === null ? $expression : ($this->converted)($name, $expression)) . ')'];
                }
            }
        }
        return $this->source->withEdits($edits)->slice($assignment->valueSpan);
    }
}
