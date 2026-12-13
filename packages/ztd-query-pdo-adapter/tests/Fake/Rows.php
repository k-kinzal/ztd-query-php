<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use RuntimeException;

/**
 * Reads the rows of a query, failing when the query does not run.
 */
final class Rows
{
    /**
     * Returns every row the query returns, fetched in the given mode.
     *
     * @return array<mixed>
     * @throws RuntimeException When the query does not return a result.
     */
    public static function of(PDO $pdo, string $sql, int $mode = PDO::FETCH_ASSOC): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new RuntimeException('The query returned no result: ' . $sql);
        }

        return $statement->fetchAll($mode);
    }
}
