<?php

declare(strict_types=1);

namespace Tests\Fake;

/**
 * Sequences of inserts whose AUTO_INCREMENT key is only known when the statement runs: a bound parameter, an
 * expression, or a row of INSERT ... SELECT. Each sequence ends with what shows where the counter stands: a plain
 * insert, after the rows are deleted where they would otherwise decide the next key.
 */
final class RuntimeKeyStatements
{
    private const INSERT = 'INSERT INTO numbered (id, name) VALUES (?, ?)';
    private const INSERT_TWO = 'INSERT INTO numbered (id, name) VALUES (?, ?), (?, ?)';
    private const PLAIN = "INSERT INTO numbered (name) VALUES ('p')";

    /**
     * The sequences by name, each statement SQL text or a prepared SQL text with its parameters.
     *
     * @return array<string, list<string|array{string, list<mixed>}>>
     */
    public static function all(): array
    {
        return [
            'a parameter bound to NULL' => [[self::INSERT, [null, 'a']], [self::INSERT, [null, 'b']], self::PLAIN],
            'a parameter bound to 0' => [[self::INSERT, [0, 'a']], [self::INSERT, [0, 'b']], self::PLAIN],
            'a parameter bound to a key' => [[self::INSERT, [7, 'a']], self::PLAIN],
            'a parameter bound to a key, then to NULL, in one statement' => [[self::INSERT_TWO, [7, 'a', null, 'b']], self::PLAIN],
            'a parameter bound to the next key, then to NULL, in one statement' => [[self::INSERT_TWO, [1, 'a', null, 'b']], self::PLAIN],
            'a parameter bound to NULL, then to a key, in one statement' => [[self::INSERT_TWO, [null, 'a', 7, 'b']], self::PLAIN],
            'parameters bound to NULL, then the rows deleted' => [[self::INSERT_TWO, [null, 'a', null, 'b']], 'DELETE FROM numbered', self::PLAIN],
            'a parameter bound to a key, then the row deleted' => [[self::INSERT, [7, 'a']], 'DELETE FROM numbered', self::PLAIN],
            'a parameter bound to NULL after a generated key' => [self::PLAIN, [self::INSERT, [null, 'a']], self::PLAIN],
            'an expression' => ["INSERT INTO numbered (id, name) VALUES (IF(1 = 1, NULL, 1), 'a'), (2 + 3, 'b'), (NULLIF(1, 1), 'c')", self::PLAIN],
            'an expression for a key, then the row deleted' => ["INSERT INTO numbered (id, name) VALUES (2 * 4, 'a')", 'DELETE FROM numbered', self::PLAIN],
            'INSERT ... SELECT of NULL keys' => ["INSERT INTO numbered (id, name) SELECT NULL, 'a' UNION ALL SELECT NULL, 'b' UNION ALL SELECT NULL, 'c'", self::PLAIN],
            'INSERT ... SELECT of a key and NULL keys' => ["INSERT INTO numbered (id, name) SELECT 7, 'a' UNION ALL SELECT NULL, 'b' UNION ALL SELECT 0, 'c'", self::PLAIN],
            'INSERT ... SELECT of NULL keys, then the rows deleted' => ["INSERT INTO numbered (id, name) SELECT NULL, 'a' UNION ALL SELECT NULL, 'b'", 'DELETE FROM numbered', self::PLAIN],
            'INSERT ... SELECT of the table' => [self::PLAIN, self::PLAIN, 'INSERT INTO numbered (id, name) SELECT NULL, name FROM numbered', self::PLAIN],
            'NULL, a key, NULL and 0 in one statement' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a'), (5, 'b'), (NULL, 'c'), (0, 'd')", self::PLAIN],
            'a key, then NULL, in one statement' => ["INSERT INTO numbered (id, name) VALUES (10, 'a'), (NULL, 'b')", self::PLAIN],
            'INSERT ... SELECT of five rows without the key' => ["INSERT INTO numbered (name) SELECT 'a' UNION ALL SELECT 'b' UNION ALL SELECT 'c' UNION ALL SELECT 'd' UNION ALL SELECT 'e'", self::PLAIN],
            'an UPDATE after a parameter bound to NULL' => [[self::INSERT, [null, 'a']], "UPDATE numbered SET name = 'b'"],
        ];
    }
}
