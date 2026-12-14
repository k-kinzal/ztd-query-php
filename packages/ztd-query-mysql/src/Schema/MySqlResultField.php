<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema;

use SqlSemantics\TypeHint;
use ZtdQuery\Schema\TableDefinition;

/**
 * The column definition MySQL sends in a result's metadata for a column read as it is from a table.
 *
 * The server sends the column's protocol type, its display length, its flags and its decimals.
 * A character column is converted to the connection's result character set, so the server sends
 * that set's collation and a length of the column's characters at its widest bytes per
 * character; this takes the bytes per character and leaves the collation to the caller. Other
 * columns are sent as binary (collation 63) with lengths of their own.
 *
 * The flags come from the column's type and the table's definition: NOT NULL, the primary key,
 * the unique keys, AUTO_INCREMENT, whether the column has a default, and TIMESTAMP for a
 * TIMESTAMP column that defaults to the current time. A session table does not keep its plain
 * indexes, its columns' collations or ON UPDATE clauses, so the flags those set (MULTIPLE_KEY and
 * PART_KEY of a plain index, BINARY of a binary collation, ON_UPDATE_NOW, and TIMESTAMP of a column
 * that is only updated to the current time) are not reported.
 *
 * @example Describe a VARCHAR read in a four-byte result character set
 *     (new \ZtdQuery\Platform\MySql\Schema\MySqlResultField())->type('VARCHAR(50)', 4) // => ['type' => 253, 'length' => 200, 'flags' => 0, 'decimals' => 0, 'charsetnr' => null]
 */
final class MySqlResultField
{
    private const NOT_NULL = 1;
    private const PRI_KEY = 2;
    private const UNIQUE_KEY = 4;
    private const MULTIPLE_KEY = 8;
    private const AUTO_INCREMENT = 512;
    private const TIMESTAMP = 1024;
    private const NO_DEFAULT_VALUE = 4096;
    private const PART_KEY = 16384;
    private const NUM = 32768;

    /**
     * The protocol type, the widest signed value's length and the widest unsigned one's, by integer type.
     */
    private const INTEGERS = [
        'TINYINT' => [1, 4, 3], 'INT1' => [1, 4, 3],
        'SMALLINT' => [2, 6, 5], 'INT2' => [2, 6, 5],
        'MEDIUMINT' => [9, 9, 8], 'MIDDLEINT' => [9, 9, 8], 'INT3' => [9, 9, 8],
        'INT' => [3, 11, 10], 'INTEGER' => [3, 11, 10], 'INT4' => [3, 11, 10],
        'BIGINT' => [8, 20, 20], 'INT8' => [8, 20, 20],
    ];

    /**
     * The protocol type and the length without a precision, by approximate numeric type.
     */
    private const APPROXIMATE = ['FLOAT' => [4, 12], 'FLOAT4' => [4, 12], 'DOUBLE' => [5, 22], 'DOUBLE PRECISION' => [5, 22], 'REAL' => [5, 22], 'FLOAT8' => [5, 22]];

    /**
     * The protocol type and the length without fractional seconds, by temporal type.
     */
    private const TEMPORAL = ['DATE' => [10, 10], 'DATETIME' => [12, 19], 'TIMESTAMP' => [7, 19], 'TIME' => [11, 10]];

    /**
     * The most bytes a value takes, by text type.
     */
    private const TEXTS = ['TINYTEXT' => 255, 'TEXT' => 65535, 'MEDIUMTEXT' => 16777215, 'LONGTEXT' => 4294967295];

    /**
     * The most bytes a value takes, by blob type.
     */
    private const BLOBS = ['TINYBLOB' => 255, 'BLOB' => 65535, 'MEDIUMBLOB' => 16777215, 'LONGBLOB' => 4294967295];

    /**
     * The metadata MySQL sends for a column of the table, or null for a type this does not describe.
     *
     * @param int $characterBytes The most bytes a character of the result character set takes.
     *
     * @return array{type: int, length: int, flags: int, decimals: int, charsetnr: int|null}|null The charset is null for a character column, which takes the result character set's collation.
     */
    public function of(TableDefinition $table, string $column, int $characterBytes): ?array
    {
        $nativeType = $table->columnTypes[$column] ?? null;
        $type = $nativeType === null ? null : $this->type($nativeType, $characterBytes);
        if ($type === null) {
            return null;
        }
        $notNull = in_array($column, $table->notNullColumns, true) || in_array($column, $table->primaryKeys, true);
        $increments = isset($table->identityStrategies[$column]);
        $flags = $type['flags'] | $this->keyFlags($table, $column)
            | ($notNull ? self::NOT_NULL : 0)
            | ($increments ? self::AUTO_INCREMENT : 0)
            | ($notNull && !$increments && !isset($table->columnDefaults[$column]) && !isset($table->generatedExpressions[$column]) ? self::NO_DEFAULT_VALUE : 0)
            | (in_array($type['type'], [1, 2, 3, 4, 5, 8, 9, 13], true) ? self::NUM : 0)
            | ($type['type'] === 7 && preg_match('/^(?:CURRENT_TIMESTAMP|NOW|LOCALTIME|LOCALTIMESTAMP)\b/i', $table->columnDefaults[$column] ?? '') === 1 ? self::TIMESTAMP : 0);

        return ['type' => $type['type'], 'length' => $type['length'], 'flags' => $flags, 'decimals' => $type['decimals'], 'charsetnr' => $type['charsetnr']];
    }

    /**
     * The flags the table's primary key and unique keys give the column.
     *
     * Every column of a key is PART_KEY, and of the primary key PRI_KEY. The first column of a
     * unique key is UNIQUE_KEY when the key has no other column, and MULTIPLE_KEY when it has.
     */
    public function keyFlags(TableDefinition $table, string $column): int
    {
        $flags = in_array($column, $table->primaryKeys, true) ? self::PRI_KEY | self::PART_KEY : 0;
        foreach ($table->uniqueConstraints as $columns) {
            if (in_array($column, $columns, true)) {
                $flags |= self::PART_KEY | ($columns[0] !== $column ? 0 : (count($columns) === 1 ? self::UNIQUE_KEY : self::MULTIPLE_KEY));
            }
        }

        return $flags;
    }

    /**
     * The protocol type, length, decimals, type flags and collation MySQL sends for a declared type.
     *
     * @return array{type: int, length: int, flags: int, decimals: int, charsetnr: int|null}|null
     */
    public function type(string $nativeType, int $characterBytes): ?array
    {
        $declared = strtoupper(trim($nativeType, " \n\r\t\v\x00"));
        if (preg_match('/^([A-Z0-9]+(?: PRECISION| VARYING)?)\s*(?:\(\s*(\d+)\s*(?:,\s*(\d+)\s*)?\))?/', $declared, $match) !== 1) {
            return null;
        }
        $size = ($match[2] ?? '') === '' ? null : (int) $match[2];
        $scale = ($match[3] ?? '') === '' ? null : (int) $match[3];
        $described = $this->numeric($match[1], $size, $scale, str_contains($declared, ' UNSIGNED'), str_contains($declared, ' ZEROFILL'))
            ?? $this->character($match[1], $size, $nativeType, $characterBytes);
        if ($described === null && isset(self::TEMPORAL[$match[1]])) {
            [$type, $length] = self::TEMPORAL[$match[1]];
            $fraction = $type === 10 ? 0 : $size ?? 0;
            $described = [$type, $length + ($fraction > 0 ? $fraction + 1 : 0), 128, $fraction, 63];
        }

        return $described === null ? null : ['type' => $described[0], 'length' => $described[1], 'flags' => $described[2], 'decimals' => $described[3], 'charsetnr' => $described[4]];
    }

    /**
     * The protocol type, length, type flags, decimals and collation of a numeric type, or null for another type.
     *
     * An integer type's length is its display width, the widest value of the type when the
     * declaration gives none; YEAR and BIT are numbers to the server as well.
     *
     * @return array{int, int, int, int, int}|null
     */
    public function numeric(string $base, ?int $size, ?int $scale, bool $unsigned, bool $zerofill): ?array
    {
        $unsigned = $unsigned || $zerofill;
        $sign = ($unsigned ? 32 : 0) | ($zerofill ? 64 : 0);
        if (isset(self::INTEGERS[$base])) {
            [$type, $signed, $positive] = self::INTEGERS[$base];

            return [$type, $size ?? ($unsigned ? $positive : $signed), $sign, 0, 63];
        }
        $approximate = $base === 'FLOAT' && ($size ?? 0) > 24 ? 'DOUBLE' : $base;
        if (isset(self::APPROXIMATE[$approximate])) {
            [$type, $length] = self::APPROXIMATE[$approximate];

            return $scale === null ? [$type, $length, $sign, 31, 63] : [$type, $size ?? 0, $sign, $scale, 63];
        }
        if (in_array($base, ['DECIMAL', 'DEC', 'NUMERIC', 'FIXED'], true)) {
            return $this->decimal($size ?? 10, $scale ?? 0, $unsigned);
        }

        return match ($base) {
            'BOOL', 'BOOLEAN' => [1, 1, 0, 0, 63],
            'BIT' => [16, max(1, (int) $size), 32, 0, 63],
            'YEAR' => [13, 4, 96, 0, 63],
            default => null,
        };
    }

    /**
     * The protocol type, length, type flags, decimals and collation of a DECIMAL of the precision and scale.
     *
     * Its length counts the digits, the decimal point when there is a fraction, and the sign when it is signed.
     *
     * @return array{int, int, int, int, int}
     */
    public function decimal(int $precision, int $scale, bool $unsigned): array
    {
        return [246, $precision + ($scale > 0 ? 1 : 0) + ($unsigned ? 0 : 1), $unsigned ? 32 : 0, $scale, 63];
    }

    /**
     * The protocol type, length, type flags, decimals and collation of a string type, or null for another type.
     *
     * A character column is sent in the result character set, at its widest bytes per character,
     * and with the set's collation, so its collation is left null. A binary one is sent as it is.
     *
     * @return array{int, int, int, int, int|null}|null
     */
    public function character(string $base, ?int $size, string $nativeType, int $characterBytes): ?array
    {
        if (isset(self::TEXTS[$base]) && $size === null) {
            return [252, min(self::TEXTS[$base] * $characterBytes, 4294967295), 16, 0, null];
        }
        if (isset(self::BLOBS[$base]) && $size === null) {
            return [252, self::BLOBS[$base], 144, 0, 63];
        }
        $members = in_array($base, ['ENUM', 'SET'], true) ? array_map('mb_strlen', TypeHint::fromDeclaredType($nativeType)->enumValues) : [];

        return match ($base) {
            'CHAR', 'CHARACTER', 'NCHAR' => [254, ($size ?? 1) * $characterBytes, 0, 0, null],
            'VARCHAR', 'CHARACTER VARYING', 'NVARCHAR' => $size === null ? null : [253, $size * $characterBytes, 0, 0, null],
            'BINARY' => [254, $size ?? 1, 128, 0, 63],
            'VARBINARY' => $size === null ? null : [253, $size, 128, 0, 63],
            'JSON' => [245, 4294967295, 144, 0, 63],
            'ENUM' => [254, max([0, ...$members]) * $characterBytes, 256, 0, null],
            'SET' => [254, max(0, array_sum($members) + count($members) - 1) * $characterBytes, 2048, 0, null],
            default => null,
        };
    }
}
