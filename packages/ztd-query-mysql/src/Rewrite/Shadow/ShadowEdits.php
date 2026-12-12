<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Shadow;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;

/**
 * The edits that let a statement read shadow CTEs where it named tables.
 *
 * A CTE answers to its bare name only. A reference that names the table with its database, such as `app.users`
 * or `app.users.id`, is edited to name it without; an index hint on a shadowed table, which a CTE cannot carry,
 * is dropped. A partition selection reads the rows of the selected partitions. Ordering by an ENUM or SET column,
 * and comparing an ENUM column, follow the column's members as MySQL does, and a full-text match is evaluated over
 * the shadow rows.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class ShadowEdits
{
    /**
     * Binds the shadowed relations and the decoder of names.
     */
    public function __construct(private ShadowRelations $relations, private TokenDecoder $decoder)
    {
    }

    /**
     * Returns the source read with the edits a statement needs to read the shadow relations it names.
     *
     * Names are edited first, so that the expressions edited next read the names as edited.
     *
     * @throws UnsupportedSqlException When a partition selection cannot be read from the shadow.
     */
    public function apply(Statement $statement, SourceText $source): SourceText
    {
        $tokens = new StatementTokens($statement);
        $shadowed = $this->shadowedReferences($statement);
        $names = [];
        foreach ($shadowed as $reference) {
            $names[] = $this->unqualifiedTable($reference, $tokens);
        }
        foreach ($statement->columnReferences() as $column) {
            $names[] = $this->unqualifiedColumn($column, $tokens);
        }
        $source = $source->withEdits([
            ...array_values(array_filter($names)),
            ...$this->droppedIndexHints($shadowed, $statement, $tokens),
        ]);
        return $source->withEdits([
            ...(new MemberOrdering($this->relations))->edits($statement, $source, $tokens),
            ...(new FullTextMatches())->edits($source, $tokens),
            ...(new PartitionSelections($this->relations, $this->decoder))->edits($tokens, $source, $statement->toString()),
        ]);
    }

    /**
     * Returns the references to relations the shadow holds, in every scope of the statement.
     *
     * @return list<TableReference>
     */
    public function shadowedReferences(Statement $statement): array
    {
        return array_values(array_filter(
            $statement->externalTableReferences(),
            fn (TableReference $reference): bool => $this->relations->has($reference->name->name),
        ));
    }

    /**
     * Drops the `database.` prefix when a shadowed table is named with its database, keeping the name as written.
     *
     * @return array{Span, string}|null
     */
    public function unqualifiedTable(TableReference $reference, StatementTokens $tokens): ?array
    {
        if ($reference->name->schema === null) {
            return null;
        }
        $within = $tokens->within($reference->span);
        if (count($within) < 3 || $within[1]->name !== '.') {
            return null;
        }
        return [new Span($within[0]->offset, $within[2]->offset), ''];
    }

    /**
     * Drops the `database.` prefix of `database.table.column` when the column belongs to a shadowed relation.
     *
     * @return array{Span, string}|null
     */
    public function unqualifiedColumn(ColumnReference $column, StatementTokens $tokens): ?array
    {
        if ($column->qualifier === null) {
            return null;
        }
        $within = $tokens->within($column->span);
        if (count($within) !== 5 || $within[1]->name !== '.' || $within[3]->name !== '.') {
            return null;
        }
        $table = $column->table?->name->name;
        if ($table === null || !$this->relations->has($table)) {
            return null;
        }
        return [new Span($within[0]->offset, $within[2]->offset), ''];
    }

    /**
     * Drops the index hints (`USE`, `FORCE` and `IGNORE INDEX`) that follow a shadowed table.
     *
     * @param list<TableReference> $shadowed
     * @return list<array{Span, string}>
     */
    public function droppedIndexHints(array $shadowed, Statement $statement, StatementTokens $tokens): array
    {
        $edits = [];
        foreach ($tokens->nodes('index_hints_list') as $hint) {
            $span = StatementTokens::span($hint);
            $hinted = null;
            foreach ($statement->tableReferences() as $reference) {
                if ($reference->span->end <= $span->start && ($hinted === null || $reference->span->end > $hinted->span->end)) {
                    $hinted = $reference;
                }
            }
            if ($hinted !== null && in_array($hinted, $shadowed, true)) {
                $edits[] = [$span, ''];
            }
        }
        return $edits;
    }
}
