<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;

/**
 * Observes what a write comes to on a connection: whether it fails, how many rows it affects, and the rows a query
 * reads afterwards.
 *
 * Which error a failure reports is not observed: ZTD must fail where the database fails, not with the same error.
 */
final class WriteObservation
{
    /**
     * Runs the setup statements, then the write, and returns whether the write failed, the rows it affected, and the
     * rows the read returns afterwards.
     *
     * @param list<string> $setup
     *
     * @return array{bool, int|null, array<mixed>}
     */
    public static function of(PDO $pdo, array $setup, string $write, string $read): array
    {
        foreach ($setup as $statement) {
            $pdo->exec($statement);
        }
        try {
            $count = $pdo->exec($write);
            $failed = false;
        } catch (PDOException) {
            $count = null;
            $failed = true;
        }

        return [$failed, $count === false ? null : $count, Rows::of($pdo, $read, PDO::FETCH_NUM)];
    }
}
