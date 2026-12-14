<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\Diagnostic;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\MySql\Schema\Create\TableElements;

/**
 * MySQL's checks of the keys a `CREATE TABLE` declares, in the order MySQL 8.0.44, 8.4.7 and 9.1.0 apply them.
 *
 * MySQL first drops each index it would create for a foreign key that another key can serve, because the columns of
 * the one begin the columns of the other. It then takes the remaining keys in the order they are declared, and
 * refuses the first key that:
 *
 * - is a second primary key (error 1068);
 * - is named `PRIMARY` without being the primary key (error 1280);
 * - has the name of a key before it (error 1061); a key without a name takes its first column's name, with the first
 *   suffix `_2`, `_3`, ... that no key before it has, so a name given later can repeat it; a functional key without
 *   a name takes none a later key can repeat;
 * - names a column the table lacks (error 1072, reported by the analysis), or a column twice (error 1060), in the
 *   order the key names its columns.
 *
 * The foreign keys themselves are checked after every key, by {@see CreateTableChecks::foreignKeys()}.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class CreateTableKeys
{
    /**
     * @param list<Diagnostic> $errors The statement's errors, in the order the analysis found them
     */
    public function __construct(
        private TableElements $elements,
        private array $errors,
        private string $sql,
    ) {
    }

    /**
     * Returns the refusal of the first key MySQL refuses, or null when it refuses none.
     */
    public function refusal(): ?InvalidStatementException
    {
        $names = [];
        $primary = false;
        foreach ($this->kept() as $key) {
            if ($key['type'] === 'primary' && $primary) {
                return CreateTableChecks::refusal($this->sql, 'multiple_primary_key', '42000', 1068, 'Multiple primary key defined');
            }
            $primary = $primary || $key['type'] === 'primary';
            $name = $key['name'];
            if ($name !== null && $key['type'] !== 'primary' && strcasecmp($name, 'PRIMARY') === 0) {
                return CreateTableChecks::refusal($this->sql, 'invalid_key_name', '42000', 1280, sprintf("Incorrect index name '%s'", $name));
            }
            if ($name !== null && $key['type'] !== 'primary' && isset($names[strtolower($name)])) {
                return CreateTableChecks::refusal($this->sql, 'duplicate_key_name', '42000', 1061, sprintf("Duplicate key name '%s'", $name));
            }
            $column = $this->columnRefusal($key['node'], $key['columns']);
            if ($column !== null) {
                return $column;
            }
            $first = $key['columns'][0] ?? null;
            $name ??= $first === null ? null : DeclaredTable::freeName($first, $names);
            if ($name !== null) {
                $names[strtolower($name)] = [];
            }
        }

        return null;
    }

    /**
     * Returns the keys MySQL checks, in the order they are declared: every key but the foreign keys, and but the
     * indexes of foreign keys that another key can serve.
     *
     * Each key is compared with the keys before it that are not dropped, up to the first that one of the two makes
     * needless: of an index for a foreign key and another key whose columns begin with its columns, the index is
     * dropped; of two such indexes, the one with fewer columns, or else the earlier one.
     *
     * @return list<array{type: string, name: ?string, columns: list<?string>, node: Node, generated: bool}>
     */
    public function kept(): array
    {
        $keys = array_values(array_filter($this->elements->keys, static fn (array $key): bool => $key['type'] !== 'foreign'));
        $dropped = [];
        foreach ($keys as $i => $key) {
            foreach (array_slice($keys, 0, $i) as $j => $other) {
                if (isset($dropped[$j]) || !self::serves($key, $other)) {
                    continue;
                }
                if (!$other['generated'] || ($key['generated'] && count($key['columns']) < count($other['columns']))) {
                    $dropped[$i] = true;
                } else {
                    $dropped[$j] = true;
                }
                break;
            }
        }

        return array_values(array_filter($keys, static fn (int $i): bool => !isset($dropped[$i]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Answers whether one of two keys, at least one of them the index of a foreign key, makes the other needless:
     * the columns of the index begin the columns of the other key, compared as MySQL compares column names.
     *
     * @param array{columns: list<?string>, generated: bool} $a
     * @param array{columns: list<?string>, generated: bool} $b
     */
    public static function serves(array $a, array $b): bool
    {
        if (!$a['generated']) {
            if (!$b['generated']) {
                return false;
            }
            [$a, $b] = [$b, $a];
        } elseif ($b['generated'] && count($a['columns']) > count($b['columns'])) {
            [$a, $b] = [$b, $a];
        }
        if (count($a['columns']) > count($b['columns'])) {
            return false;
        }
        foreach ($a['columns'] as $index => $column) {
            if ($column === null || $b['columns'][$index] === null || strcasecmp($column, $b['columns'][$index]) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the refusal of the first column of a key that the table lacks or that the key names again, or null.
     *
     * @param list<?string> $columns
     */
    public function columnRefusal(Node $key, array $columns): ?InvalidStatementException
    {
        $seen = [];
        $parts = TableElements::keyParts($key);
        foreach ($columns as $index => $column) {
            $span = ($parts[$index] ?? null)?->span() ?? [-1, -1];
            foreach ($this->errors as $error) {
                if ($error->span !== null && $span[0] <= $error->span->start && $error->span->end <= $span[1]) {
                    return new InvalidStatementException($this->sql, $error->code->value, $error->message);
                }
            }
            if ($column !== null && isset($seen[strtolower($column)])) {
                return CreateTableChecks::refusal($this->sql, 'duplicate_column', '42S21', 1060, sprintf("Duplicate column name '%s'", $column));
            }
            if ($column !== null) {
                $seen[strtolower($column)] = true;
            }
        }

        return null;
    }

    /**
     * Returns the refusal of a foreign key that references as many columns as it has (error 1239).
     */
    public static function mismatch(?string $name, string $sql): InvalidStatementException
    {
        return CreateTableChecks::refusal($sql, 'foreign_key_definition', '42000', 1239, sprintf("Incorrect foreign key definition for '%s': Key reference and table reference don't match", $name ?? 'foreign key without name'));
    }
}
