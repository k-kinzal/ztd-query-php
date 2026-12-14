<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Shadow\Mutation\Row\MultiTableMutationRow;

/**
 * Turns a DELETE into the SELECT of the rows it would remove.
 *
 * A single-table DELETE selects the rows it matches. A multi-table DELETE selects, for each table it deletes from,
 * the columns its rows are found by, under the names {@see MultiTableMutationRow} reads them by.
 *
 * Without ORDER BY, MySQL deletes the rows of a table it scans in the order of its clustered index, so they are read
 * back in that order: it decides which rows a LIMIT removes.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class DeleteProjection
{
    private MySqlIdentifierQuoter $quoter;

    private WriteTargets $targets;

    /**
     * Binds the shadowed relations, the text of the statement, and the statement.
     */
    public function __construct(ShadowRelations $relations, private SourceText $source, private Statement $statement)
    {
        $this->quoter = new MySqlIdentifierQuoter();
        $this->targets = new WriteTargets($relations);
    }

    /**
     * Returns the SELECT of the rows the DELETE would remove.
     */
    public function of(DeleteClause $delete): WriteSelect
    {
        $targets = $this->targets->distinct($delete->targets);
        $selects = [];
        if (count($targets) === 1) {
            $qualifier = $this->targets->qualifier($targets[0]);
            foreach ($this->targets->columns($targets[0]) as $column) {
                $selects[] = $qualifier . '.' . $this->quoter->quote($column) . ' AS ' . $this->quoter->quote($column);
            }
            if ($selects === []) {
                $selects[] = $qualifier . '.*';
            }
        }
        $scan = count($targets) === 1 && WriteTargets::readsOneTable($this->statement, $delete->fromSpan, $delete->scopeId)
            ? $this->targets->scanOrder($targets[0])
            : '';
        $codec = new MultiTableMutationRow();
        foreach (count($targets) === 1 ? [] : $targets as $index => $target) {
            $qualifier = $this->targets->qualifier($target);
            $keys = $this->targets->primaryKeys($target);
            foreach ($keys !== [] ? $keys : $this->targets->columns($target) as $columnIndex => $column) {
                $selects[] = $qualifier . '.' . $this->quoter->quote($column) . ' AS ' . $this->quoter->quote($codec->valueColumn($index, $columnIndex));
            }
        }
        return new WriteSelect('SELECT ' . implode(', ', $selects)
            . ($delete->fromSpan === null ? '' : ' FROM ' . $this->source->slice($delete->fromSpan))
            . ($delete->whereSpan === null ? '' : ' WHERE ' . $this->source->slice($delete->whereSpan))
            . ($delete->orderBySpan === null ? $scan : ' ORDER BY ' . $this->source->slice($delete->orderBySpan))
            . ($delete->limitSpan === null ? '' : ' LIMIT ' . $this->source->slice($delete->limitSpan)));
    }
}
