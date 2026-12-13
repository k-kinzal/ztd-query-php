<?php

declare(strict_types=1);

namespace Tests\Fake;

use Closure;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use RuntimeException;

/**
 * Reads the rows of queries run on a connection, failing when a query returns no result.
 */
final class MysqliRows
{
    /**
     * Returns every row the query returns, as associative arrays.
     *
     * @return array<mixed>
     * @throws RuntimeException When the query returns no result.
     */
    public static function of(mysqli $connection, string $sql): array
    {
        $result = $connection->query($sql);
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('The query returned no result: ' . $sql);
        }

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Returns every row a prepared statement returns for the parameters, as associative arrays.
     *
     * @param list<string|int> $params
     * @return array<mixed>
     * @throws RuntimeException When the statement returns no result.
     */
    public static function prepared(mysqli $connection, string $sql, array $params): array
    {
        $statement = $connection->prepare($sql);
        if ($statement === false || !$statement->execute($params)) {
            throw new RuntimeException('The statement did not run: ' . $sql);
        }
        $result = $statement->get_result();
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('The statement returned no result: ' . $sql);
        }

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Returns the error code and SQLSTATE of the exception the call throws, or null when it throws none.
     *
     * @param Closure(): mixed $call
     * @return array{int, string}|null
     */
    public static function failure(Closure $call): ?array
    {
        try {
            $call();
        } catch (mysqli_sql_exception $exception) {
            return [$exception->getCode(), $exception->getSqlState()];
        }

        return null;
    }
}
