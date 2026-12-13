<?php

declare(strict_types=1);

namespace Tests\Fake;

use mysqli_result;

/**
 * Reads the column metadata of a result, to compare it with another's.
 */
final class MysqliFields
{
    /**
     * The metadata fetch_fields() reports, one array per column.
     *
     * @return list<array<string, mixed>>
     */
    public static function of(mysqli_result $result): array
    {
        return array_map(self::field(...), $result->fetch_fields());
    }

    /**
     * The metadata fetch_field_direct() reports for every column, one array per column.
     *
     * @return list<array<string, mixed>>
     */
    public static function direct(mysqli_result $result): array
    {
        $fields = [];
        foreach (range(0, $result->field_count - 1) as $index) {
            $field = $result->fetch_field_direct($index);
            $fields[] = $field === false ? [] : self::field($field);
        }

        return $fields;
    }

    /**
     * The metadata successive fetch_field() calls report, one array per column.
     *
     * @return list<array<string, mixed>>
     */
    public static function successive(mysqli_result $result): array
    {
        $fields = [];
        while (($field = $result->fetch_field()) !== false) {
            $fields[] = self::field($field);
        }

        return $fields;
    }

    /**
     * The metadata of one column, in the order mysqli reports its properties.
     *
     * @return array<string, mixed>
     */
    public static function field(object $field): array
    {
        $metadata = [];
        foreach (['name', 'orgname', 'table', 'orgtable', 'def', 'db', 'catalog', 'max_length', 'length', 'charsetnr', 'flags', 'type', 'decimals'] as $property) {
            $metadata[$property] = $field->{$property} ?? null;
        }

        return $metadata;
    }
}
