<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;

/**
 * Runs a statement and answers with what it was refused, for comparing ZtdPdo's refusal with the server's own.
 */
final class Refusal
{
    /**
     * Returns the SQLSTATE, the driver's error code and the message a statement was refused with, or an empty list
     * when it ran.
     *
     * @return list<int|string|null>
     */
    public static function of(PDO $pdo, string $sql): array
    {
        try {
            $pdo->exec($sql);
        } catch (PDOException $exception) {
            $info = $exception->errorInfo ?? [];

            return [
                is_string($info[0] ?? null) ? $info[0] : (string) $exception->getCode(),
                is_int($info[1] ?? null) ? $info[1] : null,
                is_string($info[2] ?? null) ? $info[2] : $exception->getMessage(),
            ];
        }

        return [];
    }
}
