<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli;
use mysqli_result;
use Override;
use stdClass;

/**
 * A result that reports the column metadata it is given in place of what the server sent.
 *
 * ZTD reads a table from a CTE, of which the server sends metadata of its own: the types and
 * lengths of the values the CTE holds, no table, no database and no key flags. The metadata of
 * a column read as it is from a table is given instead, so fetch_fields(), fetch_field_direct()
 * and fetch_field() report it as they report it for the table. Every other property is the
 * server's, and so is everything the result holds.
 *
 * The procedural mysqli_fetch_field*() functions read the server's metadata.
 *
 * @visibility ZtdQuery\Adapter\Mysqli
 */
final class MysqliDescribedResult extends mysqli_result
{
    /**
     * Take the result of the statement the connection ran last, as mysqli_store_result() or mysqli_use_result() does.
     *
     * @param list<array<string, int|string>|null> $columns The properties to report for each column by position, null to report the server's.
     */
    public function __construct(mysqli $mysql, int $result_mode, private readonly array $columns)
    {
        parent::__construct($mysql, $result_mode);
    }

    /**
     * {@inheritDoc}
     *
     * @return list<stdClass>
     */
    #[Override]
    public function fetch_fields(): array
    {
        $fields = [];
        foreach (parent::fetch_fields() as $index => $field) {
            $fields[] = $this->described($field, $index);
        }

        return $fields;
    }

    /**
     * {@inheritDoc}
     *
     * @return stdClass|false
     */
    #[Override]
    public function fetch_field_direct(int $index): object|false
    {
        $field = parent::fetch_field_direct($index);

        return $field === false ? false : $this->described($field, $index);
    }

    /**
     * {@inheritDoc}
     *
     * @return stdClass|false
     */
    #[Override]
    public function fetch_field(): object|false
    {
        $field = parent::fetch_field();

        return $field === false ? false : $this->described($field, $this->current_field - 1);
    }

    /**
     * Report the given metadata of the column at the position in place of the server's.
     */
    public function described(object $field, int $index): stdClass
    {
        return (object) [...get_object_vars($field), ...($this->columns[$index] ?? [])];
    }
}
