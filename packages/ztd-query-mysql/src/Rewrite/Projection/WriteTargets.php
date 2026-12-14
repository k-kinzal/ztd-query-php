<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\ClusteredIndex;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;

/**
 * The tables an UPDATE or DELETE writes, each as the statement names it and as the session holds it.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class WriteTargets
{
    private MySqlIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations.
     */
    public function __construct(private ShadowRelations $relations)
    {
        $this->quoter = new MySqlIdentifierQuoter();
    }

    /**
     * Returns the name the session holds a target under.
     */
    public function table(TableReference $target): string
    {
        return $this->relations->name($target->name->name) ?? $target->name->name;
    }

    /**
     * Returns the quoted name the statement reads a target's rows under: its alias, else its name.
     */
    public function qualifier(TableReference $target): string
    {
        return $this->quoter->quote($target->alias ?? $target->name->name);
    }

    /**
     * Returns the columns of a target, as the session holds them.
     *
     * @return list<string>
     */
    public function columns(TableReference $target): array
    {
        return $this->relations->columns($this->table($target)) ?? [];
    }

    /**
     * Returns the primary key of a target.
     *
     * @return list<string>
     */
    public function primaryKeys(TableReference $target): array
    {
        $relation = $this->relations->get($this->table($target));
        return $relation === null || isset($relation['viewSql']) ? [] : array_values($relation['primaryKeys'] ?? []);
    }

    /**
     * Returns the ORDER BY a SELECT of a target's rows needs to read them in the order MySQL scans the table: that
     * of its clustered index ({@see ClusteredIndex}), or an empty string when the session holds them in that order.
     */
    public function scanOrder(TableReference $target): string
    {
        $relation = $this->relations->get($this->table($target));
        if ($relation === null || isset($relation['viewSql'])) {
            return '';
        }
        $uniqueKeys = array_diff_key($relation['candidateKeys'] ?? [], ['PRIMARY' => true]);
        $columns = ClusteredIndex::columns(array_values($relation['primaryKeys'] ?? []), $uniqueKeys, $relation['notNullColumns'] ?? []);
        return ClusteredIndex::orderBy($columns, $this->qualifier($target));
    }

    /**
     * Answers whether a write reads the rows of its target alone: its FROM names that table and no other table,
     * derived table or subquery. MySQL then scans the table, and meets the rows in the order of its clustered index;
     * a join meets them in whatever order the plan MySQL picks for it does.
     */
    public static function readsOneTable(Statement $statement, ?Span $from, ?int $scopeId): bool
    {
        if ($from === null) {
            return false;
        }
        $tables = array_filter($statement->tableReferencesIn($from), static fn (TableReference $table): bool => $table->scopeId === $scopeId);
        foreach ($statement->scopes() as $scope) {
            if ($scope->id !== $scopeId && $from->contains($scope->span)) {
                return false;
            }
        }
        return count($tables) === 1;
    }

    /**
     * Returns the column of a target that an assignment names, spelled as the session holds it.
     */
    public function column(TableReference $target, string $column): string
    {
        foreach ($this->columns($target) as $declared) {
            if (strcasecmp($declared, $column) === 0) {
                return $declared;
            }
        }
        return $column;
    }

    /**
     * Returns the target an assignment writes: the one its qualifier names, else the one that has the column, else
     * the only target when its columns are not known; null when no target can be told to have the column.
     *
     * @param list<TableReference> $targets
     */
    public function of(Assignment $assignment, array $targets): ?TableReference
    {
        foreach ($targets as $target) {
            if ($assignment->qualifier !== null
                && (strcasecmp($assignment->qualifier, $target->alias ?? '') === 0 || ($target->alias === null && strcasecmp($assignment->qualifier, $target->name->name) === 0))
            ) {
                return $target;
            }
        }
        if ($assignment->qualifier !== null) {
            return null;
        }
        foreach ($targets as $target) {
            foreach ($this->columns($target) as $column) {
                if (strcasecmp($column, $assignment->column) === 0) {
                    return $target;
                }
            }
        }
        return count($targets) === 1 && $this->columns($targets[0]) === [] ? $targets[0] : null;
    }

    /**
     * Returns the targets once each, keeping the first reference to each alias.
     *
     * @param list<TableReference> $targets
     * @return list<TableReference>
     */
    public function distinct(array $targets): array
    {
        $seen = [];
        $distinct = [];
        foreach ($targets as $target) {
            $key = strtolower($target->alias ?? $target->name->name);
            if (!isset($seen[$key]) && $this->relations->has($target->name->name)) {
                $seen[$key] = true;
                $distinct[] = $target;
            }
        }
        return $distinct;
    }
}
