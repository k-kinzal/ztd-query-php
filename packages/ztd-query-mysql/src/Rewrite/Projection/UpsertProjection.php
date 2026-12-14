<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use SqlParser\Lexer\Token;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Shadow\Mutation\UpsertMutationRow;

/**
 * Adds to the rows an INSERT ... ON DUPLICATE KEY UPDATE would write what each would change in the row it collides
 * with.
 *
 * Each incoming row carries, for each assignment, the value the assignment gives when evaluated against the
 * existing row the incoming row collides with on a primary or unique key, under the names
 * {@see UpsertMutationRow} reads them by. In an assignment, a column of the table reads the existing row; the row
 * alias (`AS new`, `new.col`) and `VALUES(col)` read the incoming row. As in MySQL, an assignment that reads a
 * column assigned before it reads the new value.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class UpsertProjection
{
    private const INCOMING = '__ztd_incoming';
    private const EXISTING = '__ztd_existing';

    private MySqlIdentifierQuoter $quoter;

    private ColumnStorage $storage;

    /**
     * Binds the statement the assignments are read from, the renderer of casts and what stores a value an assignment
     * gives a column.
     */
    public function __construct(
        private Statement $statement,
        private SourceText $source,
        private StatementTokens $tokens,
        CastRenderer $castRenderer = new MySqlCastRenderer(),
        ?ColumnStorage $storage = null,
    ) {
        $this->quoter = new MySqlIdentifierQuoter();
        $this->storage = $storage ?? new ColumnStorage($castRenderer);
    }

    /**
     * Returns the incoming rows with what each would change, when the table has a key to collide on.
     *
     * An assigned value is converted to the type of the column it is assigned, as MySQL stores it
     * ({@see ColumnStorage::assign()}); `DEFAULT` is the column's own default, only cast to the column's type.
     *
     * @param list<string> $tableColumns
     * @param list<list<string>> $candidateKeys
     * @param array<string, ColumnDeclaration> $columnTypes Types by column, as the table holds them
     * @param list<string> $carried Columns of the incoming rows that are not the table's, passed on as they are
     */
    public function of(WriteSelect $incoming, InsertClause $insert, UpsertClause $upsert, string $table, array $tableColumns, array $candidateKeys, array $columnTypes = [], array $carried = []): WriteSelect
    {
        if ($upsert->assignments === [] || $candidateKeys === []) {
            return $incoming;
        }
        $incomingAlias = $this->quoter->quote(self::INCOMING);
        $existingAlias = $this->quoter->quote(self::EXISTING);
        $selects = array_map(
            fn (string $column): string => $incomingAlias . '.' . $this->quoter->quote($column) . ' AS ' . $this->quoter->quote($column),
            [...$tableColumns, ...$carried],
        );
        $existing = 'FROM ' . $this->quoter->quote($table) . ' AS ' . $existingAlias . ' WHERE ' . $this->conflict($candidateKeys) . ' LIMIT 1';
        $codec = new UpsertMutationRow();
        $assigned = [];
        foreach ($upsert->assignments as $index => $assignment) {
            $value = $assignment->isDefault ? 'DEFAULT(' . $existingAlias . '.' . $this->quoter->quote($assignment->column) . ')' : $this->bound($assignment->valueSpan, $insert, $upsert, $assigned, $columnTypes);
            $type = $this->typeOf($assignment->column, $columnTypes);
            $stored = match (true) {
                $type === null => $value,
                $assignment->isDefault => $this->storage->render($value, $type),
                default => $this->storage->assign($value, $this->declaredName($assignment->column, $columnTypes), $type),
            };
            $assigned[strtolower($assignment->column)] = $type === null ? $value : $this->storage->read($stored, $type);
            $selects[] = '(SELECT ' . $stored . ' ' . $existing . ') AS ' . $this->quoter->quote($codec->valueColumn($index));
        }
        return new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (' . $incoming->select . ') AS ' . $incomingAlias, $incoming->ctes);
    }

    /**
     * Returns a column of the incoming row, read as the column's type.
     *
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function incoming(string $column, array $columnTypes): string
    {
        $read = $this->quoter->quote(self::INCOMING) . '.' . $this->quoter->quote($column);
        $type = $this->typeOf($column, $columnTypes);
        return $type === null ? $read : $this->storage->read($read, $type);
    }

    /**
     * Returns a column, named as an assignment names it, spelled as the table declares it.
     *
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function declaredName(string $column, array $columnTypes): string
    {
        foreach (array_keys($columnTypes) as $name) {
            if (strcasecmp($name, $column) === 0) {
                return $name;
            }
        }
        return $column;
    }

    /**
     * Returns the type of a column, named as an assignment names it, or null when the table does not say.
     *
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function typeOf(string $column, array $columnTypes): ?ColumnDeclaration
    {
        foreach ($columnTypes as $name => $type) {
            if (strcasecmp($name, $column) === 0) {
                return $type;
            }
        }
        return null;
    }

    /**
     * Returns an assignment's expression reading the existing and the incoming row.
     *
     * @param array<string, string> $assigned Expressions of the columns assigned before, by lowercased name
     * @param array<string, ColumnDeclaration> $columnTypes Types by column, as the table holds them
     */
    public function bound(Span $span, InsertClause $insert, UpsertClause $upsert, array $assigned, array $columnTypes = []): string
    {
        $edits = [];
        $incoming = [];
        foreach ($this->tokens->nodes('simple_expr') as $node) {
            $first = $node->children[0] ?? null;
            $nodeSpan = StatementTokens::span($node);
            if ($first instanceof Token && $first->name === 'VALUES' && $span->contains($nodeSpan)) {
                $column = $this->statement->columnReferencesIn($nodeSpan)[0] ?? null;
                $incoming[] = $nodeSpan;
                $edits[] = [$nodeSpan, $this->incoming($column->column->name ?? $column->name ?? '', $columnTypes)];
            }
        }
        foreach ($this->statement->columnReferencesIn($span) as $column) {
            if ($column->scopeId !== $insert->scopeId || $this->inside($column->span, $incoming)) {
                continue;
            }
            $edit = $this->edit($column, $insert, $upsert, $assigned, $columnTypes);
            if ($edit !== null) {
                $edits[] = [$column->span, $edit];
            }
        }
        return '(' . $this->source->withEdits($edits)->slice($span) . ')';
    }

    /**
     * Returns what a column reference in an assignment is read as, or null to leave it as written.
     *
     * @param array<string, string> $assigned
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function edit(ColumnReference $column, InsertClause $insert, UpsertClause $upsert, array $assigned, array $columnTypes = []): ?string
    {
        $name = $column->column->name ?? $column->name;
        $alias = $upsert->rowAlias;
        $readsIncoming = ($alias !== null && $column->qualifier !== null && strcasecmp($column->qualifier, $alias) === 0)
            || ($column->qualifier === null && $this->isAliasColumn($column->name, $upsert));
        if ($readsIncoming) {
            return $this->incoming($name, $columnTypes);
        }
        if ($column->qualifier !== null && strcasecmp($column->qualifier, $insert->target->name->name) !== 0) {
            return null;
        }
        return isset($assigned[strtolower($name)])
            ? '(' . $assigned[strtolower($name)] . ')'
            : $this->quoter->quote(self::EXISTING) . '.' . $this->quoter->quote($name);
    }

    /**
     * Answers whether an unqualified name is one of the columns the row alias lists.
     */
    public function isAliasColumn(string $name, UpsertClause $upsert): bool
    {
        foreach ($upsert->rowAliasColumns as $column) {
            if (strcasecmp($column, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Answers whether a span lies inside one of the given spans.
     *
     * @param list<Span> $spans
     */
    public function inside(Span $span, array $spans): bool
    {
        foreach ($spans as $outer) {
            if ($outer->contains($span)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the condition under which an existing row collides with the incoming one on a key.
     *
     * NULL never collides, as MySQL compares unique keys.
     *
     * @param list<list<string>> $candidateKeys
     */
    public function conflict(array $candidateKeys): string
    {
        $keys = [];
        foreach ($candidateKeys as $columns) {
            if ($columns === []) {
                continue;
            }
            $keys[] = '(' . implode(' AND ', array_map(
                fn (string $column): string => $this->quoter->quote(self::EXISTING) . '.' . $this->quoter->quote($column) . ' = ' . $this->quoter->quote(self::INCOMING) . '.' . $this->quoter->quote($column),
                $columns,
            )) . ')';
        }
        return $keys === [] ? 'FALSE' : '(' . implode(' OR ', $keys) . ')';
    }
}
