<?php

declare(strict_types=1);

namespace Tests\Fake;

use JsonException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

/**
 * Runs statements against the integration server, natively or through ZTD, and records what each returned, so that
 * the two can be compared.
 */
final class MysqliTranscript
{
    /**
     * Runs the statements in a database of their own that holds the base table `users` with (1, 'a') and (2, 'b'),
     * and returns what each returned: its rows as JSON, `ok`, or the error code MySQL reports.
     *
     * The rows of `users` are inserted through the connection under test, since ZTD does not read the rows a table
     * physically holds.
     *
     * @param list<string> $statements Statements to run, in order
     * @param bool $ztd Whether to run them through ZTD rather than natively
     *
     * @return list<string> One line per statement: the statement and what it returned
     *
     * @throws JsonException When a row cannot be encoded
     */
    public static function of(array $statements, bool $ztd): array
    {
        [$host, $username, $password, , $port] = MysqliServer::credentials();
        $database = 'ztd_transcript_' . bin2hex(random_bytes(4));
        $raw = new mysqli($host, $username, $password, null, $port);
        $raw->query("CREATE DATABASE `{$database}`");
        $raw->select_db($database);
        try {
            $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
            $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
            $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
            $transcript = [];
            foreach ($statements as $sql) {
                try {
                    $result = $connection->query($sql);
                    $outcome = $result instanceof mysqli_result ? json_encode($result->fetch_all(), JSON_THROW_ON_ERROR) : 'ok';
                } catch (mysqli_sql_exception $exception) {
                    $outcome = 'error ' . $exception->getCode();
                }
                $transcript[] = "{$sql} => {$outcome}";
            }

            return $transcript;
        } finally {
            $raw->query("DROP DATABASE `{$database}`");
            $raw->close();
        }
    }
}
