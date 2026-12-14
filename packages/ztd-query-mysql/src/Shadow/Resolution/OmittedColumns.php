<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Resolution;

use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use ZtdQuery\Schema\TableDefinition;

/**
 * Finds the NOT NULL columns without a default that an INSERT or REPLACE leaves out.
 *
 * MySQL gives a column an INSERT or REPLACE leaves out, or writes DEFAULT to, the column's default. A NOT NULL column without
 * one, which is neither AUTO_INCREMENT nor generated, has none: in strict mode MySQL refuses the row with 1364
 * ("Field '...' doesn't have a default value"), after the NULLs the statement writes, which it refuses with 1048.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class OmittedColumns
{
    /**
     * Returns the NOT NULL columns without a default that the statement leaves out, or writes DEFAULT to in some row.
     *
     * @param string $source The statement's text, which the spans of its values point into
     * @return list<string>
     */
    public function of(InsertClause $insert, ?TableDefinition $definition, string $source): array
    {
        if ($definition === null) {
            return [];
        }
        $given = array_map('strtolower', $this->given($insert, $definition, $source));
        return array_values(array_filter(
            $definition->notNullColumns,
            static fn (string $column): bool => !isset($definition->columnDefaults[$column])
                && !isset($definition->identityStrategies[$column])
                && !isset($definition->generatedExpressions[$column])
                && !in_array(strtolower($column), $given, true),
        ));
    }

    /**
     * Returns the columns the statement gives a value in every row, other than DEFAULT.
     *
     * @param string $source The statement's text
     * @return list<string>
     */
    public function given(InsertClause $insert, TableDefinition $definition, string $source): array
    {
        if ($insert->sourceKind === InsertSourceKind::Assignments) {
            return array_values(array_map(
                static fn ($assignment): string => $assignment->column,
                array_filter($insert->assignments, static fn ($assignment): bool => !$assignment->isDefault),
            ));
        }
        if ($insert->sourceKind === InsertSourceKind::DefaultValues) {
            return [];
        }
        $columns = $insert->targetColumns !== [] ? $insert->targetColumns : $definition->columns;
        foreach ($insert->valueRows as $row) {
            if ($row->valueSpans === []) {
                return [];
            }
            foreach ($row->valueSpans as $index => $span) {
                if (strcasecmp(trim($span->slice($source), " \n\r\t\v\x00"), 'DEFAULT') === 0) {
                    unset($columns[$index]);
                }
            }
        }
        return array_values($columns);
    }
}
