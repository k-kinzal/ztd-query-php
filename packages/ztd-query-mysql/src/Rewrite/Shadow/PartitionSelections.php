<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Shadow;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\Partition\TablePartitioning;

/**
 * Reads a partition selection, `t PARTITION (p0, p1)`, from the rows of a shadowed table that the selected
 * partitions would hold.
 *
 * A CTE has no partitions. The selection is read as a derived table holding the rows that satisfy the predicate of
 * any selected partition, under the table's name or its alias. The predicates come from the table's definition.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class PartitionSelections
{
    /**
     * Binds the shadowed relations and the decoder of partition names.
     */
    public function __construct(private ShadowRelations $relations, private TokenDecoder $decoder)
    {
    }

    /**
     * Returns the edits that read each partition selection on a shadowed table from its rows.
     *
     * @return list<array{Span, string}>
     * @throws UnsupportedSqlException When an INSERT, REPLACE or DELETE selects the partitions it writes, or the table's
     *     definition does not say which rows a selected partition holds.
     */
    public function edits(StatementTokens $tokens, SourceText $source, string $sql): array
    {
        foreach (['insert_stmt', 'replace_stmt', 'delete_stmt'] as $write) {
            foreach ($tokens->nodes($write) as $statement) {
                foreach (StatementTokens::children($statement) as $child) {
                    if ($child instanceof Node && in_array($child->name, ['opt_use_partition', 'use_partition'], true) && $child->firstToken() !== null) {
                        throw new UnsupportedSqlException($sql, 'Writing into selected partitions');
                    }
                }
            }
        }
        $edits = [];
        foreach ($tokens->nodes('single_table') as $table) {
            $edit = $this->edit($table, $source, $sql);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }
        return $edits;
    }

    /**
     * Returns the edit of one table reference when it selects partitions of a shadowed table.
     *
     * @return array{Span, string}|null
     * @throws UnsupportedSqlException
     */
    public function edit(Node $table, SourceText $source, string $sql): ?array
    {
        [$ident, $partitions, $alias] = $this->parts($table);
        if ($ident === null || $partitions === null) {
            return null;
        }
        $nameToken = $ident->lastToken();
        $name = $nameToken === null ? '' : $this->decoder->name($nameToken);
        $shadowed = $this->relations->get($name);
        if ($shadowed === null) {
            return null;
        }
        $partitioning = $shadowed['partitioning'] ?? null;
        $predicates = $partitioning instanceof TablePartitioning ? $partitioning->predicatesFor($this->names($partitions)) : null;
        if ($predicates === null || $predicates === []) {
            throw new UnsupportedSqlException($sql, 'PARTITION selection');
        }
        $tableSql = $source->slice(StatementTokens::span($ident));
        $predicate = implode(' OR ', array_map(static fn (string $selected): string => "($selected)", $predicates));
        $replacement = "(SELECT * FROM $tableSql WHERE $predicate)" . ($alias ? '' : " AS $tableSql");
        return [new Span(StatementTokens::span($ident)->start, StatementTokens::span($partitions)->end), $replacement];
    }

    /**
     * Returns the table name, the partition selection, and whether an alias follows.
     *
     * @return array{?Node, ?Node, bool}
     */
    public function parts(Node $table): array
    {
        $ident = null;
        $partitions = null;
        $alias = false;
        foreach (StatementTokens::children($table) as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            match ($child->name) {
                'table_ident' => $ident = $child,
                'opt_use_partition', 'use_partition' => $partitions = $child,
                'opt_table_alias' => $alias = true,
                default => null,
            };
        }
        return [$ident, $partitions, $alias];
    }

    /**
     * Returns the partition names a selection lists, as written.
     *
     * @return non-empty-list<string>
     */
    public function names(Node $partitions): array
    {
        $names = [];
        foreach ($partitions->find('ident') as $ident) {
            $token = $ident->lastToken();
            if ($token instanceof Token) {
                $names[] = $this->decoder->name($token);
            }
        }
        return $names === [] ? [''] : $names;
    }
}
