<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Shadow\Mutation\MutationRowIdentity;
use ZtdQuery\Shadow\Mutation\Row\MultiTableMutationRow;

/**
 * Turns an UPDATE into the SELECT of the rows it would leave.
 *
 * A single-table UPDATE selects each row it matches with the assigned columns replaced, and its primary key as it
 * was, so that the row can be found again. An assigned value is converted to the column's type, as MySQL stores it. A multi-table UPDATE selects, for each table it assigns, every column
 * and the primary key, under the names {@see MultiTableMutationRow} reads them by.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class UpdateProjection
{
    private MySqlIdentifierQuoter $quoter;

    private WriteTargets $targets;

    private ColumnStorage $storage;

    /**
     * Binds the shadowed relations, the statement the assignments are read from, the renderer of casts and what
     * stores a value the statement assigns a column.
     */
    public function __construct(
        private ShadowRelations $relations,
        private Statement $statement,
        private SourceText $source,
        CastRenderer $castRenderer = new MySqlCastRenderer(),
        ?ColumnStorage $storage = null,
    ) {
        $this->quoter = new MySqlIdentifierQuoter();
        $this->targets = new WriteTargets($relations);
        $this->storage = $storage ?? new ColumnStorage($castRenderer);
    }

    /**
     * Returns the SELECT of the rows the UPDATE would leave.
     *
     * @throws UnsupportedSqlException When an assignment names no table the statement writes.
     */
    public function of(UpdateClause $update, string $sql): WriteSelect
    {
        $targets = $this->assignedTargets($update, $sql);
        if (count($targets) === 1 && count($this->targets->distinct($update->targets)) === 1) {
            return $this->single($update, $targets[0], $sql);
        }
        return $this->multiple($update, $targets, $sql);
    }

    /**
     * Returns the SELECT of a single-table UPDATE.
     *
     * ORDER BY names the columns as they were, but in the SELECT a column's name would read the value assigned to it,
     * so an ordered UPDATE picks its rows in a derived table before assigning them. Without ORDER BY, MySQL updates
     * the rows of a table it scans in the order of its clustered index, so they are read back in that order: it
     * decides which row is refused first and which rows a LIMIT keeps.
     */
    public function single(UpdateClause $update, TableReference $target, string $sql): WriteSelect
    {
        $qualifier = $this->targets->qualifier($target);
        $assigned = $this->assigned($update, $target, true, $sql);
        $defaulted = $this->defaulted($update, $target);
        $selects = [];
        foreach ($assigned as $column => $expression) {
            $selects[] = $this->stored($target, $column, $expression, $defaulted[$column] ?? false) . ' AS ' . $this->quoter->quote($column);
        }
        foreach ($this->targets->columns($target) as $column) {
            if (!array_key_exists($column, $assigned)) {
                $selects[] = $qualifier . '.' . $this->quoter->quote($column);
            }
        }
        $identity = new MutationRowIdentity();
        foreach ($this->targets->primaryKeys($target) as $primaryKey) {
            $selects[] = $qualifier . '.' . $this->quoter->quote($primaryKey) . ' AS ' . $this->quoter->quote($identity->column($primaryKey));
        }
        if ($update->orderBySpan !== null) {
            return new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (SELECT *' . $this->rest($update) . ') AS ' . $qualifier);
        }
        $scan = WriteTargets::readsOneTable($this->statement, $update->fromSpan, $update->scopeId) ? $this->targets->scanOrder($target) : '';
        return new WriteSelect('SELECT ' . implode(', ', $selects) . $this->rest($update, $scan));
    }

    /**
     * Returns the SELECT of a multi-table UPDATE.
     *
     * @param list<TableReference> $targets
     */
    public function multiple(UpdateClause $update, array $targets, string $sql): WriteSelect
    {
        $codec = new MultiTableMutationRow();
        $selects = [];
        foreach ($targets as $index => $target) {
            $qualifier = $this->targets->qualifier($target);
            $assigned = $this->assigned($update, $target, false, $sql);
            $defaulted = $this->defaulted($update, $target);
            foreach ($this->targets->columns($target) as $columnIndex => $column) {
                $value = isset($assigned[$column]) ? $this->stored($target, $column, $assigned[$column], $defaulted[$column] ?? false) : $qualifier . '.' . $this->quoter->quote($column);
                $selects[] = $value . ' AS ' . $this->quoter->quote($codec->valueColumn($index, $columnIndex));
            }
            foreach ($this->targets->primaryKeys($target) as $keyIndex => $primaryKey) {
                $selects[] = $qualifier . '.' . $this->quoter->quote($primaryKey) . ' AS ' . $this->quoter->quote($codec->identityColumn($index, $keyIndex));
            }
        }
        return new WriteSelect('SELECT ' . implode(', ', $selects) . $this->rest($update));
    }

    /**
     * Returns the tables the statement assigns, once each, in the order the statement names them.
     *
     * @return list<TableReference>
     * @throws UnsupportedSqlException
     */
    public function assignedTargets(UpdateClause $update, string $sql): array
    {
        $targets = $this->targets->distinct($update->targets);
        $assigned = [];
        foreach ($update->assignments as $assignment) {
            $target = $this->targets->of($assignment, $targets);
            if ($target === null) {
                throw new UnsupportedSqlException($sql, 'Cannot resolve the table an UPDATE assignment writes');
            }
            $assigned[spl_object_id($target)] = $target;
        }
        return array_values(array_filter($targets, static fn (TableReference $target): bool => isset($assigned[spl_object_id($target)])));
    }

    /**
     * Returns the expressions the statement assigns the columns of one target.
     *
     * @return array<string, string>
     */
    public function assigned(UpdateClause $update, TableReference $target, bool $sequential, string $sql): array
    {
        $relation = $this->relations->get($this->targets->table($target));
        $defaults = $relation === null || isset($relation['viewSql']) ? [] : ($relation['columnDefaults'] ?? []);
        $readsRow = fn (ColumnReference $column): bool => $column->scopeId === $update->scopeId
            && strcasecmp($column->table->name->name ?? '', $target->name->name) === 0
            && ($column->qualifier === null || strcasecmp($column->qualifier, $target->alias ?? $target->name->name) === 0);
        $converted = function (string $column, string $expression, bool $default = false) use ($target): string {
            $type = $this->typeOf($target, $column);
            return $type === null ? $expression : $this->storage->read($this->stored($target, $column, $expression, $default), $type);
        };
        $qualified = fn (ColumnReference $column): string => $this->targets->qualifier($target) . '.' . $this->quoter->quote($column->column->name ?? $column->name);
        return (new AssignedExpressions($this->statement, $this->source, $readsRow, $converted, $qualified))->of($this->assignments($update, $target), $defaults, $sequential);
    }

    /**
     * Returns the assignments of one target, each with the column it names as the table declares it.
     *
     * @return list<array{Assignment, string}>
     */
    public function assignments(UpdateClause $update, TableReference $target): array
    {
        $targets = $this->targets->distinct($update->targets);
        $assignments = [];
        foreach ($update->assignments as $assignment) {
            if ($this->targets->of($assignment, $targets) === $target) {
                $assignments[] = [$assignment, $this->targets->column($target, $assignment->column)];
            }
        }
        return $assignments;
    }

    /**
     * Returns, for each column of a target the statement assigns, whether it is assigned its default.
     *
     * @return array<string, bool>
     */
    public function defaulted(UpdateClause $update, TableReference $target): array
    {
        return (new AssignedExpressions($this->statement, $this->source, static fn (ColumnReference $column): bool => false))->defaulted($this->assignments($update, $target));
    }

    /**
     * Returns the value an assignment leaves in a column of a target: its expression converted to the column's type,
     * as MySQL stores a value it assigns ({@see ColumnStorage::assign()}). The column's default is the column's own,
     * which MySQL writes without converting it again, so it is only cast to the column's type.
     */
    public function stored(TableReference $target, string $column, string $expression, bool $default = false): string
    {
        $type = $this->typeOf($target, $column);
        return match (true) {
            $type === null => $expression,
            $default => $this->storage->render($expression, $type),
            default => $this->storage->assign($expression, $column, $type),
        };
    }

    /**
     * Returns the type of a column of a target, or null when the table does not say.
     */
    public function typeOf(TableReference $target, string $column): ?ColumnDeclaration
    {
        $relation = $this->relations->get($this->targets->table($target));
        return $relation === null || isset($relation['viewSql']) ? null : ($relation['columnTypes'][$column] ?? null);
    }

    /**
     * Returns the FROM, WHERE, ORDER BY and LIMIT clauses of the SELECT, from the statement's own.
     *
     * @param string $scanOrder The ORDER BY that reads the rows in the order MySQL scans them, for a statement without one
     */
    public function rest(UpdateClause $update, string $scanOrder = ''): string
    {
        return ($update->fromSpan === null ? '' : ' FROM ' . $this->source->slice($update->fromSpan))
            . ($update->whereSpan === null ? '' : ' WHERE ' . $this->source->slice($update->whereSpan))
            . ($update->orderBySpan === null ? $scanOrder : ' ORDER BY ' . $this->source->slice($update->orderBySpan))
            . ($update->limitSpan === null ? '' : ' LIMIT ' . $this->source->slice($update->limitSpan));
    }
}
