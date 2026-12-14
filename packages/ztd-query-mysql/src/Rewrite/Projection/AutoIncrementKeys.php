<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Shadow\Row\GeneratedKeys;

/**
 * Gives the rows of an INSERT the AUTO_INCREMENT keys MySQL would give them when the statement lists the column.
 *
 * MySQL generates a key for a row that gives an AUTO_INCREMENT column NULL, or 0 unless `sql_mode` has
 * `NO_AUTO_VALUE_ON_ZERO`, as it does for a row that leaves the column out. It inserts the rows one at a time: a
 * generated key is the counter, and a row that gives itself a key at or past the counter moves the counter past it
 * (https://dev.mysql.com/doc/refman/8.4/en/example-auto-increment.html).
 *
 * Where every row gives the column a literal, the keys are known before the statement runs: a NULL or a 0 that
 * generates is left out, so the row is given the next value, and a literal key moves the counter. Where a row gives
 * it a parameter or an expression, the keys are computed as the statement runs. The rows carry their position as
 * `__ztd_row`, and a generated key is `n + max(before, max(k - m))`, where n rows have been given no key so far, and
 * the maximum is taken over each earlier row given key k after m rows given none.
 *
 * Either way, each row carries under {@see GeneratedKeys::MARKER} whether its key was generated, so the key MySQL
 * reports for the statement, and how far its counter moves, are read off the rows the statement produced.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class AutoIncrementKeys
{
    /**
     * The result column that carries each row's position among the rows of the statement.
     */
    public const POSITION = '__ztd_row';

    private const SOURCE = '__ztd_keys';

    private MySqlIdentifierQuoter $quoter;

    /**
     * Binds the allocator of AUTO_INCREMENT values, and whether a 0 generates a key as a NULL does.
     */
    public function __construct(private ShadowIdentityAllocator $identities, private bool $zeroGenerates = true)
    {
        $this->quoter = new MySqlIdentifierQuoter();
    }

    /**
     * Returns the AUTO_INCREMENT column of a table, whose rows carry whether their key was generated, or null when the
     * table has none.
     */
    public function marked(ShadowRelations $relations, string $table): ?string
    {
        $relation = $relations->get($table);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);

        return array_key_first($strategies);
    }

    /**
     * Returns the select-list item that tells whether a row's key was generated.
     */
    public function marker(string $generated): string
    {
        return $generated . ' AS ' . $this->quoter->quote(GeneratedKeys::MARKER);
    }

    /**
     * Returns the select-list items that tell whether a row's key was generated, which a row has when its table has
     * an AUTO_INCREMENT column.
     *
     * @param string|null $marked The AUTO_INCREMENT column, or null when the table has none
     * @param array<string, int> $generated Each column the row is given a key for => the key, or its first for a query
     * @return list<string>
     */
    public function marking(?string $marked, array $generated): array
    {
        return $marked === null ? [] : [$this->marker(isset($generated[$marked]) ? '1' : '0')];
    }

    /**
     * Returns the AUTO_INCREMENT columns some row gives a value only known when the statement runs.
     *
     * @param array<string, IdentityGenerationStrategy> $strategies
     * @param list<array<string, string>> $rows The expressions each row gives its columns
     * @return list<string>
     */
    public function computed(array $strategies, array $rows): array
    {
        $computed = [];
        foreach (array_keys($strategies) as $column) {
            foreach ($rows as $row) {
                if (isset($row[$column]) && !$this->generates($row[$column]) && $this->literal($row[$column]) === null) {
                    $computed[] = $column;
                    break;
                }
            }
        }
        return $computed;
    }

    /**
     * Returns the expressions of a row with its keys settled: a NULL or 0 that generates a key is left out where the
     * key is known before the statement runs, and given as NULL where it is computed, as is a key the row leaves out.
     * A literal key moves the counter.
     *
     * @param array<string, IdentityGenerationStrategy> $strategies
     * @param array<string, string> $provided
     * @param list<string> $computed
     * @return array<string, string>
     */
    public function settle(string $table, array $strategies, array $provided, array $computed): array
    {
        foreach (array_keys($strategies) as $column) {
            if (in_array($column, $computed, true)) {
                $provided[$column] ??= 'NULL';
                continue;
            }
            if (!isset($provided[$column])) {
                continue;
            }
            if ($this->generates($provided[$column])) {
                unset($provided[$column]);
                continue;
            }
            $literal = $this->literal($provided[$column]);
            if ($literal !== null) {
                $this->identities->observe($table, $column, $literal);
            }
        }
        return $provided;
    }

    /**
     * Returns the largest key of each computed column before the statement, the one its first generated key follows.
     *
     * @param list<string> $computed
     * @return array<string, int>
     */
    public function before(ShadowRelations $relations, string $table, array $computed): array
    {
        $relation = $relations->get($table);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $existing = $relation === null || isset($relation['viewSql']) ? [] : $relation['rows'];
        $before = [];
        foreach ($computed as $column) {
            if (isset($strategies[$column])) {
                $before[$column] = $this->identities->nextValue($table, $column, $strategies[$column], $existing) - 1;
            }
        }
        return $before;
    }

    /**
     * Reads the rows of a SELECT that carry their position, with each computed key that generates replaced by the
     * key MySQL would generate, and whether the key of the marked column was generated.
     *
     * @param list<string> $columns The columns of the rows, in order, without the position or the marker
     * @param array<string, int> $before Each computed column => the largest key before the statement
     * @param array<string, string> $casts Each computed column => the cast of its key to the column's type, with `%s`
     *     for the key
     * @param string|null $marked The column whose rows carry whether their key was generated, or null when none does
     */
    public function sequence(WriteSelect $select, array $columns, array $before, array $casts, ?string $marked = null): WriteSelect
    {
        if ($before === []) {
            return $select;
        }
        $position = $this->quoter->quote(self::POSITION);
        $order = 'ORDER BY ' . $position;
        $inner = [];
        $selects = [];
        foreach ($columns as $column) {
            $quoted = $this->quoter->quote($column);
            if (!array_key_exists($column, $before)) {
                $selects[] = $quoted . ' AS ' . $quoted;
                continue;
            }
            $given = $this->quoter->quote(self::SOURCE . '_given_' . $column);
            $none = $this->quoter->quote(self::SOURCE . '_none_' . $column);
            $inner[] = ($this->zeroGenerates ? 'NULLIF(' . $quoted . ', 0)' : $quoted) . ' AS ' . $given;
            $inner[] = 'SUM(' . ($this->zeroGenerates ? 'NULLIF(' . $quoted . ', 0)' : $quoted) . ' IS NULL) OVER (' . $order . ') AS ' . $none;
            $start = (string) $before[$column];
            $largest = 'COALESCE(MAX(' . $given . ' - ' . $none . ') OVER (' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), ' . $start . ')';
            $key = 'COALESCE(' . $given . ', ' . $none . ' + GREATEST(' . $start . ', ' . $largest . '))';
            $selects[] = sprintf($casts[$column] ?? '%s', $key) . ' AS ' . $quoted;
            $selects = $column === $marked ? [...$selects, $this->marker('(' . $given . ' IS NULL)')] : $selects;
        }
        $marker = $this->quoter->quote(GeneratedKeys::MARKER);
        $selects = $marked !== null && !array_key_exists($marked, $before) ? [...$selects, $this->marker($marker)] : $selects;
        $rows = $this->quoter->quote(self::SOURCE . '_rows');
        $numbered = $this->quoter->quote(self::SOURCE);

        return new WriteSelect(
            'SELECT ' . implode(', ', $selects) . ' FROM (SELECT ' . $rows . '.*, ' . implode(', ', $inner) . ' FROM (' . $select->select . ') AS ' . $rows . ') AS ' . $numbered . ' ' . $order,
            $select->ctes,
        );
    }

    /**
     * Returns the value `DEFAULT` gives a column, or null when it gives the column's own default: an AUTO_INCREMENT
     * column is given 0 under `NO_AUTO_VALUE_ON_ZERO`, which keeps it, and otherwise generates a key.
     */
    public function defaulted(ShadowRelations $relations, string $table, string $column): ?string
    {
        $relation = $relations->get($table);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        return !$this->zeroGenerates && isset($strategies[$column]) ? '0' : null;
    }

    /**
     * Answers whether a value generates a key: a literal NULL, or a literal 0 unless `NO_AUTO_VALUE_ON_ZERO` is set.
     */
    public function generates(string $expression): bool
    {
        $trimmed = trim($expression, " \n\r\t\v\x00");
        return strcasecmp($trimmed, 'NULL') === 0 || ($this->zeroGenerates && $this->literal($trimmed) === 0);
    }

    /**
     * Returns the integer a literal stands for, or null when the value is not an integer literal.
     */
    public function literal(string $expression): ?int
    {
        $trimmed = trim($expression, " \n\r\t\v\x00");
        if (preg_match('/^[+-]?\d+$/', $trimmed) !== 1) {
            return null;
        }
        $value = filter_var($trimmed, FILTER_VALIDATE_INT);
        return is_int($value) ? $value : null;
    }
}
