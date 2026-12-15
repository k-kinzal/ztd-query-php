<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use SqlParser\Lexer\Token;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Span;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Rewrite\InsertRowProjectionPlanner;
use ZtdQuery\Rewrite\InsertSelectProjectionPlanner;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Shadow\Write\ProposalColumns;
use ZtdQuery\Shadow\Write\ValueSource;

/**
 * Turns an INSERT or REPLACE into the SELECT of the rows it would write.
 *
 * Each row holds every column of the table: the value the statement gives it, else the column's default, else the
 * next AUTO_INCREMENT value, else NULL, cast to the column's type. `DEFAULT` written as a value reads the default.
 * A row source that is a query, such as `SELECT` or `VALUES ROW(...)`, is read as a CTE whose columns are numbered.
 *
 * A NULL in a NOT NULL column becomes the type's implicit default where {@see ImplicitDefaults} says MySQL writes
 * it. Each row also tells, for each NOT NULL column without a default, whether the row leaves the column to its
 * default ({@see ProposalColumns}), so that a NULL left in it is refused as MySQL refuses it.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class InsertProjection
{
    private const SOURCE = '__ztd_insert_source';

    private MySqlIdentifierQuoter $quoter;

    private ColumnStorage $storage;

    private AutoIncrementKeys $keys;

    /**
     * Binds the shadowed relations, the allocator of AUTO_INCREMENT values, the renderer of casts, what stores a
     * value the statement gives a column, whether a 0 given to an AUTO_INCREMENT column generates a key, and when a
     * NULL in a NOT NULL column takes its type's implicit default rather than being refused.
     */
    public function __construct(
        private ShadowRelations $relations,
        private ShadowIdentityAllocator $identities,
        CastRenderer $castRenderer,
        private StatementTokens $tokens,
        ?ColumnStorage $storage = null,
        bool $zeroGenerates = true,
        private ImplicitDefaults $implicitDefaults = new ImplicitDefaults(strict: true, ignore: false, singleRow: true),
    ) {
        $this->quoter = new MySqlIdentifierQuoter();
        $this->storage = $storage ?? new ColumnStorage($castRenderer);
        $this->keys = new AutoIncrementKeys($identities, $zeroGenerates);
    }

    /**
     * Returns the SELECT of the rows the statement would write.
     *
     * @throws UnsupportedSqlException When the table's columns are not known.
     * @throws InvalidStatementException When a row has more or fewer values than the statement lists columns.
     */
    public function of(InsertClause $insert, SourceText $source, string $sql): WriteSelect
    {
        $table = $this->relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $listed = $this->declaredNames($insert->targetColumns, $this->relations->columns($table) ?? []);
        $tableColumns = $this->relations->columns($table) ?? $listed;
        if ($tableColumns === []) {
            throw new UnsupportedSqlException($sql, 'Cannot determine columns');
        }
        $sourceColumns = $listed !== [] ? $listed : $tableColumns;
        return match ($insert->sourceKind) {
            InsertSourceKind::Query => $this->fromQuery($insert, $source, $table, $tableColumns, $sourceColumns, $sql),
            InsertSourceKind::Values => $this->rows(array_map(
                fn ($row): array => $this->provided($row->valueSpans, $sourceColumns, $source, $table, $sql),
                $insert->valueRows,
            ), $table, $tableColumns),
            InsertSourceKind::Assignments => $this->rows([$this->assigned($insert, $source, $tableColumns)], $table, $tableColumns),
            InsertSourceKind::DefaultValues => new WriteSelect($this->row([], $table, $tableColumns)),
        };
    }

    /**
     * Returns the SELECT of rows the statement gives values, each row's AUTO_INCREMENT key as MySQL would give it.
     *
     * @param list<array<string, string>> $rows The expressions each row gives its columns
     * @param list<string> $tableColumns
     */
    public function rows(array $rows, string $table, array $tableColumns): WriteSelect
    {
        $relation = $this->relations->get($table);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $computed = $this->keys->computed($strategies, $rows);
        $before = $this->keys->before($this->relations, $table, $computed);
        $position = $computed === [] ? '' : ', %d AS ' . $this->quoter->quote(AutoIncrementKeys::POSITION);
        $selects = [];
        foreach ($rows as $index => $row) {
            $selects[] = $this->row($this->keys->settle($table, $strategies, $row, $computed), $table, $tableColumns) . sprintf($position, $index);
        }
        $columns = [...$tableColumns, ...$this->proposalColumns($table)->carried()];
        return $this->keys->sequence(new WriteSelect(implode(' UNION ALL ', $selects)), $columns, $before, $this->casts($table, $computed), $this->keys->marked($this->relations, $table));
    }

    /**
     * Returns, for each column, the cast of a key to the column's type, with `%s` for the key.
     *
     * @param list<string> $columns
     * @return array<string, string>
     */
    public function casts(string $table, array $columns): array
    {
        $relation = $this->relations->get($table);
        $types = $relation === null || isset($relation['viewSql']) ? [] : $relation['columnTypes'];
        $casts = [];
        foreach ($columns as $column) {
            $casts[$column] = str_replace('__ztd_key__', '%s', $this->stored('__ztd_key__', $column, $types[$column] ?? null, false));
        }
        return $casts;
    }

    /**
     * Returns the expressions a row of VALUES gives its columns, leaving out those written as `DEFAULT`, except an
     * AUTO_INCREMENT column under `NO_AUTO_VALUE_ON_ZERO`, which `DEFAULT` gives 0.
     *
     * An empty row, `()`, gives no column a value.
     *
     * @param list<Span> $values
     * @param list<string> $columns
     * @return array<string, string>
     * @throws InvalidStatementException
     */
    public function provided(array $values, array $columns, SourceText $source, string $table, string $sql): array
    {
        if ($values === []) {
            return [];
        }
        if (count($values) !== count($columns)) {
            throw new InvalidStatementException($sql, 'column_count_mismatch', sprintf('%d values for %d columns of %s.', count($values), count($columns), $table));
        }
        $provided = [];
        foreach ($columns as $index => $column) {
            $value = $this->isDefault($values[$index]) ? $this->keys->defaulted($this->relations, $table, $column) : $source->slice($values[$index]);
            if ($value !== null) {
                $provided[$column] = $value;
            }
        }
        return $provided;
    }

    /**
     * Returns the expressions `INSERT ... SET` gives its columns, leaving out those assigned `DEFAULT`, except an
     * AUTO_INCREMENT column under `NO_AUTO_VALUE_ON_ZERO`, which `DEFAULT` gives 0.
     *
     * @param list<string> $tableColumns
     * @return array<string, string>
     */
    public function assigned(InsertClause $insert, SourceText $source, array $tableColumns): array
    {
        $table = $this->relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $provided = [];
        foreach ($insert->assignments as $assignment) {
            [$column] = $this->declaredNames([$assignment->column], $tableColumns);
            unset($provided[$column]);
            $value = $assignment->isDefault ? $this->keys->defaulted($this->relations, $table, $column) : $source->slice($assignment->valueSpan);
            if ($value !== null) {
                $provided[$column] = $value;
            }
        }
        return $provided;
    }

    /**
     * Answers whether a value is the keyword `DEFAULT`.
     */
    public function isDefault(Span $value): bool
    {
        $tokens = $this->tokens->within($value);
        return count($tokens) === 1 && $tokens[0]->name === 'DEFAULT_SYM';
    }

    /**
     * Returns the SELECT of one row, with whether the row's AUTO_INCREMENT key was generated.
     *
     * @param array<string, string> $provided
     * @param list<string> $tableColumns
     */
    public function row(array $provided, string $table, array $tableColumns): string
    {
        $relation = $this->relations->get($table);
        $types = $relation === null || isset($relation['viewSql']) ? [] : $relation['columnTypes'];
        $defaults = $relation === null || isset($relation['viewSql']) ? [] : ($relation['columnDefaults'] ?? []);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $existing = $relation === null || isset($relation['viewSql']) ? [] : $relation['rows'];
        $generated = $this->identities->allocateMissing($table, $strategies, array_keys($provided), $existing);
        $selects = [];
        $omitted = [];
        foreach ((new InsertRowProjectionPlanner())->plan($tableColumns, $provided, $defaults, $generated) as $projection) {
            $column = $projection->targetColumn();
            $given = $projection->providedExpression();
            $expression = $given
                ?? $projection->defaultExpressionValue()
                ?? ($projection->generatedIdentityValue() !== null ? (string) $projection->generatedIdentityValue() : $this->missing($table, $column));
            $type = $types[$column] ?? null;
            $selects[] = $this->filled($this->stored($expression, $column, $type, $given !== null), $table, $column, $given !== null) . ' AS ' . $this->quoter->quote($column);
            $omitted[$column] = $given === null;
        }
        return 'SELECT ' . implode(', ', [...$selects, ...$this->keys->marking($this->keys->marked($this->relations, $table), $generated), ...$this->sources($table, $omitted)]);
    }

    /**
     * Returns the SELECT of the rows a query gives, read from a CTE that numbers its columns, with whether each row's
     * AUTO_INCREMENT key was generated.
     *
     * @param list<string> $tableColumns
     * @param list<string> $sourceColumns
     * @throws UnsupportedSqlException
     *
     * MySQL does not apply the column list of a CTE to the aggregates of a query WITH ROLLUP, so such a query is read
     * through a derived table first.
     */
    public function fromQuery(InsertClause $insert, SourceText $source, string $table, array $tableColumns, array $sourceColumns, string $sql): WriteSelect
    {
        if ($insert->querySpan === null) {
            throw new UnsupportedSqlException($sql, 'Failed to extract SELECT from INSERT ... SELECT');
        }
        $relation = $this->relations->get($table);
        $types = $relation === null || isset($relation['viewSql']) ? [] : $relation['columnTypes'];
        $defaults = $relation === null || isset($relation['viewSql']) ? [] : ($relation['columnDefaults'] ?? []);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $existing = $relation === null || isset($relation['viewSql']) ? [] : $relation['rows'];
        $starts = $this->identities->allocateSelectStarts($table, $strategies, $sourceColumns, $existing);
        $sourceName = $this->quoter->quote(self::SOURCE);
        $selects = [];
        $omitted = [];
        foreach ((new InsertSelectProjectionPlanner())->plan($tableColumns, $sourceColumns, $defaults, $starts) as $projection) {
            $index = $projection->sourceIndex();
            $start = $projection->generatedIdentityStart();
            $expression = match (true) {
                $index !== null => $sourceName . '.' . $this->quoter->quote('__ztd_insert_' . $index),
                $start !== null => $start . ' + ROW_NUMBER() OVER () - 1',
                default => $projection->defaultExpressionValue() ?? $this->missing($table, $projection->targetColumn()),
            };
            $type = $types[$projection->targetColumn()] ?? null;
            $stored = $this->stored($expression, $projection->targetColumn(), $type, $index !== null);
            $selects[] = $this->filled($stored, $table, $projection->targetColumn(), $index !== null) . ' AS ' . $this->quoter->quote($projection->targetColumn());
            $omitted[$projection->targetColumn()] = $index === null;
        }
        $computed = array_values(array_intersect(array_keys($strategies), $sourceColumns));
        if ($computed !== []) {
            $selects[] = 'ROW_NUMBER() OVER () AS ' . $this->quoter->quote(AutoIncrementKeys::POSITION);
        }
        $marked = $this->keys->marked($this->relations, $table);
        $selects = [...$selects, ...$this->keys->marking($marked, $starts), ...$this->sources($table, $omitted)];
        $aliases = array_map(fn (int $index): string => $this->quoter->quote('__ztd_insert_' . $index), array_keys($sourceColumns));
        $query = $source->slice($insert->querySpan);
        $rollup = array_filter($this->tokens->within($insert->querySpan), static fn (Token $token): bool => in_array($token->name, ['ROLLUP_SYM', 'WITH_ROLLUP_SYM'], true)) !== [];
        $select = new WriteSelect(
            'SELECT ' . implode(', ', $selects) . ' FROM ' . $sourceName,
            [$sourceName . ' (' . implode(', ', $aliases) . ') AS (' . ($rollup ? 'SELECT * FROM (' . $query . ') AS `__ztd_insert_query`' : $query) . ')'],
        );
        $columns = [...$tableColumns, ...$this->proposalColumns($table)->carried()];
        return $this->keys->sequence($select, $columns, $this->keys->before($this->relations, $table, $computed), $this->casts($table, $computed), $marked);
    }

    /**
     * Returns the value of a column the statement leaves out and that has no default: the implicit default of a NOT
     * NULL column where MySQL writes it ({@see ImplicitDefaults}), and NULL otherwise.
     */
    public function missing(string $table, string $column): string
    {
        $relation = $this->relations->get($table);
        $types = $relation === null || isset($relation['viewSql']) ? [] : $relation['columnTypes'];
        if (!$this->implicitDefaults->fills(ValueSource::Omitted) || !in_array($column, $this->fillable($table), true)) {
            return 'NULL';
        }
        return (new ZeroFill())->of($types[$column] ?? null);
    }

    /**
     * Returns the stored value of a column the statement gives a value, with a NULL replaced by the column's implicit
     * default where MySQL writes it ({@see ImplicitDefaults}), or the stored value as it is.
     */
    public function filled(string $stored, string $table, string $column, bool $given): string
    {
        if (!$given || !$this->implicitDefaults->fills(ValueSource::Given) || !in_array($column, $this->fillable($table), true)) {
            return $stored;
        }
        $relation = $this->relations->get($table);
        $type = $relation === null || isset($relation['viewSql']) ? null : ($relation['columnTypes'][$column] ?? null);
        return 'COALESCE(' . $stored . ', ' . $this->stored((new ZeroFill())->of($type), $column, $type, false) . ')';
    }

    /**
     * Returns the NOT NULL columns of a table that a NULL can be written to: those that are neither generated nor
     * AUTO_INCREMENT, which MySQL fills itself.
     *
     * @return list<string>
     */
    public function fillable(string $table): array
    {
        $relation = $this->relations->get($table);
        if ($relation === null || isset($relation['viewSql'])) {
            return [];
        }
        $generated = $relation['generatedExpressions'] ?? [];
        $strategies = $relation['identityStrategies'] ?? [];
        return array_values(array_filter(
            $relation['notNullColumns'] ?? [],
            static fn (string $column): bool => !isset($generated[$column]) && !isset($strategies[$column]),
        ));
    }

    /**
     * Returns the columns whose rows tell whether they take their own default: the NOT NULL columns a NULL can be
     * written to that have no default, which are left NULL when the statement leaves them out.
     */
    public function proposalColumns(string $table): ProposalColumns
    {
        $relation = $this->relations->get($table);
        $defaults = $relation === null || isset($relation['viewSql']) ? [] : ($relation['columnDefaults'] ?? []);
        return new ProposalColumns(array_values(array_filter(
            $this->fillable($table),
            static fn (string $column): bool => !array_key_exists($column, $defaults),
        )));
    }

    /**
     * Returns the select terms by which a row tells whether it leaves each of the table's proposal columns to its
     * default.
     *
     * @param array<string, bool> $omitted Whether the row leaves each column to its default, by column
     * @return list<string>
     */
    public function sources(string $table, array $omitted): array
    {
        $columns = $this->proposalColumns($table);
        return array_map(
            fn (string $column): string => (($omitted[$column] ?? true) ? '1' : '0') . ' AS ' . $this->quoter->quote($columns->omitted($column)),
            $columns->columns,
        );
    }

    /**
     * Returns the value a column of a written row holds.
     *
     * A value the statement gives the column is converted as MySQL converts a value it writes to the column
     * ({@see ColumnStorage::assign()}). A default or an AUTO_INCREMENT value is the column's own, which MySQL writes
     * without converting it again, so it is only cast to the column's type.
     */
    public function stored(string $expression, string $column, ?ColumnDeclaration $type, bool $given): string
    {
        if ($type === null) {
            return $expression;
        }
        return $given ? $this->storage->assign($expression, $column, $type) : $this->storage->render($expression, $type);
    }

    /**
     * Returns the listed columns spelled as the table declares them.
     *
     * @param list<string> $listed
     * @param list<string> $declared
     * @return list<string>
     */
    public function declaredNames(array $listed, array $declared): array
    {
        $names = [];
        foreach ($listed as $column) {
            $match = $column;
            foreach ($declared as $candidate) {
                if (strcasecmp($candidate, $column) === 0) {
                    $match = $candidate;
                    break;
                }
            }
            $names[] = $match;
        }
        return $names;
    }
}
