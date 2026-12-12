<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

/**
 * Turns the values a write SELECT computes into the values the table would store.
 *
 * The SELECT becomes a subquery, and each column that writes a value is read from it through the conversion its
 * table column applies on storage ({@see ColumnStorage}); the other columns are read as they are. Reading the value
 * from the subquery evaluates the written expression once, however often the conversion names it, and leaves the
 * statement's parameters where they were.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StoredRow
{
    private const SOURCE = '__ztd_stored';

    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations, which declare the columns written to.
     */
    public function __construct(private ShadowRelations $relations)
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Wraps a write SELECT so that each column that writes a value holds the value its table column stores.
     *
     * The SELECT is returned as it is when no column it writes converts what is written to it.
     *
     * @param list<string> $columns The names of the SELECT's result columns, in order
     * @param array<string, string> $written Each result column that writes a value => the table column it writes
     */
    public function of(WriteSelect $select, string $table, array $columns, array $written): WriteSelect
    {
        $relation = $this->relations->get($table);
        if ($relation === null || isset($relation['viewSql']) || $written === [] || $columns === []) {
            return $select;
        }
        $held = $this->relations->name($table) ?? $table;
        $types = $relation['columnTypes'];
        $strategies = $relation['identityStrategies'] ?? [];
        $source = $this->quoter->quote(self::SOURCE);
        $stored = new ColumnStorage();
        $selects = [];
        $converts = false;
        foreach ($columns as $column) {
            $reference = $source . '.' . $this->quoter->quote($column);
            $target = $written[$column] ?? null;
            $expression = match (true) {
                $target === null => $reference,
                ($strategies[$target] ?? null) === IdentityGenerationStrategy::MaxValue => $stored->rowid('+' . $reference),
                default => $stored->of('+' . $reference, $types[$target] ?? null, $held, $target),
            };
            $converts = $converts || ($target !== null && $expression !== '+' . $reference);
            $selects[] = $expression . ' AS ' . $this->quoter->quote($column);
        }
        if (!$converts) {
            return $select;
        }

        return new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (' . $select->select . ') AS ' . $source, $select->ctes);
    }
}
