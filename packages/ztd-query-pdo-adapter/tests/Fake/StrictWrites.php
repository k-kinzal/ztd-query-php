<?php

declare(strict_types=1);

namespace Tests\Fake;

use Closure;
use PDO;
use PDOException;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * Runs writes to a SQLite STRICT table natively and through ZtdPdo, and observes everything a caller can see of them,
 * to compare the two (https://www.sqlite.org/stricttables.html).
 */
final class StrictWrites
{
    /**
     * Crosses values with the statements that write them (INSERT of row 2, UPDATE of row 1) and the ways of passing
     * them: an SQL literal, bindValue() as PDO::PARAM_STR, execute(), or bindValue() as PDO::PARAM_LOB.
     *
     * @param array<string, array{0: string, 1: string|int|float, 2?: list<string>}> $values Each value: the column's
     *     type, the value, and the ways of passing it when not the first three
     *
     * @return array<string, array{string, string|int|float, string, string}>
     */
    public static function crossed(array $values): array
    {
        $cases = [];
        foreach ($values as $name => $value) {
            foreach (['INSERT', 'UPDATE'] as $statement) {
                foreach ($value[2] ?? ['literal', 'bindValue', 'execute'] as $api) {
                    $cases[sprintf('%s, %s, %s', $name, $statement, $api)] = [$value[0], $value[1], $statement, $api];
                }
            }
        }

        return $cases;
    }

    /**
     * Answers the write of a value of crossed() into the readings table.
     *
     * @return Closure(PDO): (int|false)
     */
    public static function write(string $statement, string $api, string|int|float $value): Closure
    {
        $sql = $statement === 'INSERT' ? 'INSERT INTO readings (id, value) VALUES (2, %s)' : 'UPDATE readings SET value = %s WHERE id = 1';

        return static function (PDO $pdo) use ($sql, $api, $value): int|false {
            if ($api === 'literal') {
                return $pdo->exec(sprintf($sql, is_string($value) ? $pdo->quote($value) : var_export($value, true)));
            }
            $prepared = $pdo->prepare(sprintf($sql, '?'));
            if ($api === 'execute') {
                return $prepared->execute([$value]) ? $prepared->rowCount() : false;
            }
            $prepared->bindValue(1, $value, $api === 'bindValue as PARAM_LOB' ? PDO::PARAM_LOB : PDO::PARAM_STR);

            return $prepared->execute() ? $prepared->rowCount() : false;
        };
    }

    /**
     * Runs a write and answers what it returned, what it threw, and what the readings table holds afterwards, with
     * the storage class of its value column.
     *
     * The class of an exception is not compared: ZtdPdo throws ZtdPdoException, which is a PDOException.
     *
     * @param Closure(PDO): (int|bool) $write
     *
     * @return array<string, mixed>
     */
    public static function outcome(PDO $pdo, Closure $write): array
    {
        $returned = null;
        $thrown = null;
        try {
            $returned = $write($pdo);
        } catch (PDOException $exception) {
            $thrown = ['code' => $exception->getCode(), 'errorInfo' => $exception->errorInfo, 'message' => $exception->getMessage()];
        }
        $read = $pdo->query('SELECT *, typeof(value) FROM readings ORDER BY id');

        return ['returned' => $returned, 'thrown' => $thrown, 'rows' => $read === false ? false : $read->fetchAll(PDO::FETCH_NUM)];
    }

    /**
     * Opens a connection whose STRICT readings table has a value column of the type, holding row 1 with the value 7
     * (x'07' in a BLOB column).
     *
     * @param string $notNull ` NOT NULL`, or the empty string for a nullable column
     */
    public static function seeded(string $type, string $notNull, bool $ztd): PDO
    {
        $pdo = self::connection(sprintf('CREATE TABLE readings (id INTEGER PRIMARY KEY, value %s%s) STRICT', $type, $notNull), $ztd);
        $pdo->exec($type === 'BLOB' ? "INSERT INTO readings (id, value) VALUES (1, x'07')" : 'INSERT INTO readings (id, value) VALUES (1, 7)');

        return $pdo;
    }

    /**
     * Opens a connection whose table is declared physically, used natively or wrapped in ZtdPdo.
     */
    public static function connection(string $schema, bool $ztd): PDO
    {
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $raw->exec($schema);

        return $ztd ? ZtdPdo::fromPdo($raw) : $raw;
    }
}
