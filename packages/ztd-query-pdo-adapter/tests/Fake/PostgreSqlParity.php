<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Runs statements on PostgreSQL connections and describes what they return, for comparing ZtdPdo with the server.
 */
final class PostgreSqlParity
{
    /**
     * Creates a schema of its own and puts it first on the search path.
     *
     * @throws PDOException When the schema cannot be created.
     */
    public static function schema(PDO $pdo): string
    {
        $name = 'ztd_' . bin2hex(random_bytes(8));
        $pdo->exec(sprintf('CREATE SCHEMA "%s"', $name));
        $pdo->exec(sprintf('SET search_path TO "%s"', $name));

        return $name;
    }

    /**
     * Returns the sorted rows of a result, the number of rows changed, or that the statement failed.
     *
     * Only the failure is compared, because ZTD reports in its own words what it refuses. A write is told
     * apart by PostgreSQL's own result, which has no columns: ZTD answers a write with the select that
     * computed it, so its column count does not tell.
     *
     * @return array{string, int|string|list<string>}
     */
    public static function outcome(PDO $pdo, string $sql, ?bool $changes = null): array
    {
        try {
            $statement = self::query($pdo, $sql);
            if ($statement === false) {
                return ['error', 'failed'];
            }
            if ($changes ?? $statement->columnCount() === 0) {
                return ['changed', $statement->rowCount()];
            }

            return ['rows', self::sorted($statement)];
        } catch (PDOException) {
            return ['error', 'failed'];
        }
    }

    /**
     * Returns what a statement run with `query()`, `exec()` or `prepare()` and `execute()` gives, as outcome() does.
     *
     * @param list<scalar> $params The values `execute()` is given
     * @return array{string, int|string|list<string>}
     */
    public static function outcomeBy(PDO $pdo, string $method, string $sql, array $params = [], ?bool $changes = null): array
    {
        try {
            if ($method === 'exec') {
                $count = $pdo->exec($sql);

                return $count === false ? ['error', 'failed'] : ['changed', $count];
            }
            $statement = $method === 'prepare' ? $pdo->prepare($sql) : $pdo->query($sql);
            if ($statement === false || ($method === 'prepare' && !$statement->execute($params))) {
                return ['error', 'failed'];
            }
            if ($changes ?? $statement->columnCount() === 0) {
                return ['changed', $statement->rowCount()];
            }

            return ['rows', self::sorted($statement)];
        } catch (PDOException) {
            return ['error', 'failed'];
        }
    }

    /**
     * Runs a query; a refusal of ZtdPdo is a PDOException, as a failure of the server is.
     *
     * @throws PDOException When the server or ZTD refuses the statement.
     */
    public static function query(PDO $pdo, string $sql): PDOStatement|false
    {
        return $pdo->query($sql);
    }

    /**
     * Returns the rows a query reads, each encoded as JSON, sorted.
     *
     * @throws RuntimeException When the query returns no statement.
     * @return list<string>
     */
    public static function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new RuntimeException('No result: ' . $sql);
        }

        return self::sorted($statement);
    }

    /**
     * Encodes each row of a result as JSON and sorts them, so that rows compare without their order.
     *
     * @return list<string>
     */
    public static function sorted(PDOStatement $statement): array
    {
        $rows = [];
        foreach ($statement as $row) {
            $rows[] = (string) json_encode($row);
        }
        sort($rows);

        return $rows;
    }
}
