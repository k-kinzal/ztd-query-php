<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;

/**
 * Runs a statement and answers how it was refused, for comparing ZtdPdo's refusal with the server's.
 */
final class Failure
{
    /**
     * Returns the message the statement was refused with, or an empty string when it was not refused.
     */
    public static function of(PDO $pdo, string $sql): string
    {
        try {
            $pdo->query($sql);
        } catch (PDOException $exception) {
            return $exception->getMessage();
        }

        return '';
    }

    /**
     * Runs a statement with `exec()` and answers the message it was refused with, or an empty string, and the number
     * of rows it changed, or null when it was refused.
     *
     * @return array{string, int|null}
     */
    public static function orCount(PDO $pdo, string $sql): array
    {
        try {
            $count = $pdo->exec($sql);
        } catch (PDOException $exception) {
            return [$exception->getMessage(), null];
        }

        return ['', $count === false ? null : $count];
    }
}
