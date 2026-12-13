<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\RelationKind;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Finds the session table column each result column of a read reads as it is.
 *
 * MySQL reports such a column with the metadata of the table column. Only a read whose result
 * columns come from its own FROM clause is traced: through a derived table, a CTE, a view or a
 * set operation the server reports metadata of its own, so such a read has no origins. A column
 * declared NOT NULL that the read can answer NULL for, as the inner side of an outer join, has
 * none either, because the server does not report the table column's nullability for it.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class ResultColumnOrigins
{
    /**
     * Binds the session tables, and the database a table named without one belongs to.
     *
     * @param string|null $database The current database, or null when there is none
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private ?string $database,
    ) {
    }

    /**
     * The origin of each result column of the read, by position, null for a column that reads none.
     *
     * @return list<ResultColumnOrigin|null>
     */
    public function of(Statement $statement): array
    {
        foreach ($statement->scopes() as $scope) {
            if (!in_array($scope->kind, [QueryScopeKind::Root, QueryScopeKind::Subquery], true)) {
                return [];
            }
        }
        $origins = [];
        foreach ($statement->fields() as $field) {
            $table = $field->sourceTable;
            $column = $field->sourceColumn;
            $definition = $table === null || !in_array($table->kind, [RelationKind::BaseTable, RelationKind::TemporaryTable], true) ? null : $this->registry->get($table->name->name);
            $traced = $definition !== null && $column !== null && in_array($column->name, $definition->columns, true)
                && ($field->nullability === Nullability::NonNull || !in_array($column->name, $definition->notNullColumns, true));
            $origins[] = $traced
                ? new ResultColumnOrigin($table->name->schema ?? $this->database, $table->name->name, $column->name)
                : null;
        }

        return $origins;
    }
}
