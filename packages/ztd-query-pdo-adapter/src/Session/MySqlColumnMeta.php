<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use PDO;
use PDOException;
use ZtdQuery\Platform\MySql\Schema\MySqlResultField;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;

/**
 * The column metadata PDO's MySQL driver reports for the columns a read takes as they are from session tables.
 *
 * ZTD reads a table from a CTE, of which the server sends metadata of its own: the types and lengths of the values
 * the CTE holds, and no key flags, so INT and BOOLEAN came back as LONGLONG. For a column read as it is from a
 * session table, getColumnMeta() reports what pdo_mysql derives from the metadata MySQL sends for the table's
 * column instead: its native_type, its pdo_type, its flags (not_null, primary_key, multiple_key, unique_key and
 * blob), its len and its precision. The name and the table are the server's, since the CTE that stands for the
 * table has the table's name and the columns' names.
 *
 * MySQL sends a character column in the connection's result character set, at that set's widest bytes per
 * character. PDO does not say which set that is, so it is read from the server when ZTD is created; a character
 * column is reported as the server reports it when the set cannot be read.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class MySqlColumnMeta
{
    /**
     * The native_type pdo_mysql names each protocol type with; it names JSON only from PHP 8.3 on, so a JSON column keeps the one the server reported.
     */
    private const NATIVE_TYPES = [
        0 => 'DECIMAL', 1 => 'TINY', 2 => 'SHORT', 3 => 'LONG', 4 => 'FLOAT', 5 => 'DOUBLE', 6 => 'NULL',
        7 => 'TIMESTAMP', 8 => 'LONGLONG', 9 => 'INT24', 10 => 'DATE', 11 => 'TIME', 12 => 'DATETIME', 13 => 'YEAR',
        14 => 'NEWDATE', 16 => 'BIT', 246 => 'NEWDECIMAL', 247 => 'ENUM', 248 => 'SET', 249 => 'TINY_BLOB',
        250 => 'MEDIUM_BLOB', 251 => 'LONG_BLOB', 252 => 'BLOB', 253 => 'VAR_STRING', 254 => 'STRING', 255 => 'GEOMETRY',
    ];

    /**
     * The protocol types pdo_mysql reports as PDO::PARAM_INT: BIT, YEAR and the integers.
     */
    private const INTEGERS = [16, 13, 1, 2, 9, 3, 8];

    /**
     * The flag each column flag pdo_mysql names is reported for, in the order it lists them.
     */
    private const FLAGS = ['not_null' => 1, 'primary_key' => 2, 'multiple_key' => 8, 'unique_key' => 4, 'blob' => 16];

    /**
     * @param QueryExecutor $executor The session whose tables the reads take their columns from
     * @param int|null $characterBytes The most bytes a character of the connection's result character set takes, or
     *     null when it is not known
     */
    public function __construct(private readonly QueryExecutor $executor, private readonly ?int $characterBytes)
    {
    }

    /**
     * Describe the columns read from the session tables of a MySQL connection, reading its result character set.
     *
     * @return self|null Null when the connection is not to MySQL
     */
    public static function forConnection(PDO $pdo, QueryExecutor $executor, ErrorReporting $reporting): ?self
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return null;
        }
        try {
            $statement = $reporting->silently(static fn () => $pdo->query('SELECT MAXLEN FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = @@SESSION.character_set_results'));
            $bytes = $statement === false ? false : $statement->fetchColumn();
        } catch (PDOException) {
            $bytes = false;
        }

        return new self($executor, is_numeric($bytes) && (int) $bytes > 0 ? (int) $bytes : null);
    }

    /**
     * The metadata to report for the column at the position of a read's result, given what the driver reports.
     *
     * @param array{name: string, table?: string, native_type?: string, len: int, flags: array<int, string>, precision: int<0, max>, pdo_type: 0|1|2|3|4|5|6|536870912|1073741824|2147483648} $meta What the driver reports for the column
     * @param RewritePlan|null $plan The plan of the read, or null when ZTD did not rewrite it
     * @param int $columnCount The number of columns in the result
     *
     * @return array{name: string, table?: string, native_type?: string, len: int, flags: array<int, string>, precision: int<0, max>, pdo_type: 0|1|2|3|4|5|6|536870912|1073741824|2147483648}
     */
    public function describe(array $meta, ?RewritePlan $plan, int $column, int $columnCount): array
    {
        $origins = $plan?->resultColumns() ?? [];
        $origin = count($origins) === $columnCount ? $origins[$column] ?? null : null;
        $table = $origin === null ? null : $this->executor->session()->registry()->get($origin->table);
        $field = $origin === null || $table === null ? null : (new MySqlResultField())->of($table, $origin->column, $this->characterBytes ?? 1);
        if ($field === null || ($field['charsetnr'] === null && $this->characterBytes === null)) {
            return $meta;
        }
        $nativeType = self::NATIVE_TYPES[$field['type']] ?? null;
        $integer = in_array($field['type'], self::INTEGERS, true) && ($field['type'] !== 8 || PHP_INT_SIZE === 8);
        $described = $nativeType === null ? $meta : ['native_type' => $nativeType, ...$meta];
        if ($nativeType !== null) {
            $described['native_type'] = $nativeType;
        }
        $described['pdo_type'] = $integer ? PDO::PARAM_INT : PDO::PARAM_STR;
        $described['flags'] = array_keys(array_filter(self::FLAGS, static fn (int $flag): bool => ($field['flags'] & $flag) !== 0));
        $described['len'] = $field['length'];
        $described['precision'] = max(0, $field['decimals']);

        return $described;
    }
}
