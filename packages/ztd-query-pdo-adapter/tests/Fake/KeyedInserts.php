<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;

/**
 * Runs inserts that give a generated key column NULL, 0 or a value, and answers what the table holds after them, or
 * how the first refused one was refused, for comparing ZtdPdo with the server.
 */
final class KeyedInserts
{
    /**
     * Run the statements, each SQL text or a prepared SQL text with its parameters, then answer the rows of the table,
     * ordered by id, as JSON of strings; or the SQLSTATE and driver code of the first statement refused.
     *
     * @param list<string|array{string, list<mixed>}> $statements
     */
    public static function outcome(PDO $connection, array $statements, string $table = 'numbered'): string
    {
        try {
            foreach ($statements as $statement) {
                if (is_array($statement)) {
                    $connection->prepare($statement[0])->execute($statement[1]);
                    continue;
                }
                $connection->exec($statement);
            }
        } catch (PDOException $exception) {
            return sprintf('refused %s %s', $exception->getCode(), json_encode($exception->errorInfo[1] ?? null));
        }
        $read = $connection->query("SELECT id, name FROM $table ORDER BY id");
        $rows = $read === false ? [] : $read->fetchAll(PDO::FETCH_NUM);

        $strings = [];
        foreach ($rows as $row) {
            $values = [];
            foreach (is_array($row) ? $row : [] as $value) {
                $values[] = is_scalar($value) ? (string) $value : null;
            }
            $strings[] = $values;
        }

        return (string) json_encode($strings);
    }

    /**
     * Run the statements as outcome() runs them, and answer what lastInsertId() reported after each one, followed by
     * the outcome.
     *
     * @param list<string|array{string, list<mixed>}> $statements
     */
    public static function reported(PDO $connection, array $statements, string $table = 'numbered'): string
    {
        $reported = [];
        foreach ($statements as $statement) {
            $refused = self::refusal($connection, $statement);
            if ($refused !== null) {
                return implode(' ', [...$reported, $refused]);
            }
            $reported[] = (string) $connection->lastInsertId();
        }

        return implode(' ', [...$reported, self::outcome($connection, [], $table)]);
    }

    /**
     * Run one statement, SQL text or a prepared SQL text with its parameters, and answer how it was refused, or null
     * when it ran.
     *
     * @param string|array{string, list<mixed>} $statement
     */
    public static function refusal(PDO $connection, string|array $statement): ?string
    {
        try {
            if (is_array($statement)) {
                $connection->prepare($statement[0])->execute($statement[1]);
            } else {
                $connection->exec($statement);
            }
        } catch (PDOException $exception) {
            return sprintf('refused %s %s', $exception->getCode(), json_encode($exception->errorInfo[1] ?? null));
        }

        return null;
    }
}
