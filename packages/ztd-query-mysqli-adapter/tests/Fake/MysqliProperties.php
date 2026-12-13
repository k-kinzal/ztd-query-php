<?php

declare(strict_types=1);

namespace Tests\Fake;

use mysqli;
use mysqli_stmt;

/**
 * Reads the state properties of a connection or a statement, to compare them with another's.
 */
final class MysqliProperties
{
    /**
     * The state a connection reports about its last statement.
     *
     * @return array{affected_rows: int|string, insert_id: int|string, errno: int, error: string, error_list: array<int, array<string, int|string>>, sqlstate: string, field_count: int, warning_count: int, info: string|null}
     */
    public static function connection(mysqli $connection): array
    {
        /** @var array<int, array<string, int|string>> $errors */
        $errors = $connection->error_list;

        return [
            'affected_rows' => $connection->affected_rows,
            'insert_id' => $connection->insert_id,
            'errno' => $connection->errno,
            'error' => $connection->error,
            'error_list' => $errors,
            'sqlstate' => $connection->sqlstate,
            'field_count' => $connection->field_count,
            'warning_count' => $connection->warning_count,
            'info' => $connection->info,
        ];
    }

    /**
     * The state a statement reports about its last execution.
     *
     * @return array{affected_rows: int|string, insert_id: int|string, num_rows: int|string, param_count: int, field_count: int, errno: int, error: string, error_list: array<int, array<string, int|string>>, sqlstate: string}
     */
    public static function statement(mysqli_stmt $statement): array
    {
        /** @var array<int, array<string, int|string>> $errors */
        $errors = $statement->error_list;

        return [
            'affected_rows' => $statement->affected_rows,
            'insert_id' => $statement->insert_id,
            'num_rows' => $statement->num_rows,
            'param_count' => $statement->param_count,
            'field_count' => $statement->field_count,
            'errno' => $statement->errno,
            'error' => $statement->error,
            'error_list' => $errors,
            'sqlstate' => $statement->sqlstate,
        ];
    }
}
