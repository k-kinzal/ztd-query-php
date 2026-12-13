<?php

declare(strict_types=1);

namespace Tests\Fake;

use Override;
use PDO;
use PDOException;
use PDOStatement;

/**
 * A connection that answers the statements the MySQL equivalence tests send as a MySQL server would.
 *
 * Rows and counts come from an in-memory SQLite database. Once closed, the connection
 * fails every command with 2006, as mysqlnd does after the server closed it.
 *
 * - `COMMIT AND NO CHAIN RELEASE` answers a count of 0, and the server closes the connection.
 * - `CLOSE AFTER THE CHECK` answers a count of 0; the connection closes after the next command.
 * - `REFUSE THE CHECK` answers a count of 0; the next `DO 0` fails with 1792.
 * - `KILL CONNECTION_ID()` fails with 1317 and closes the connection.
 * - `LOSE THE CONNECTION` fails with 2013 and closes the connection.
 * - `SELEC 1` fails with the 1064 parse error, quoting the text.
 * - `SET PERSIST TRANSACTION READ ONLY` raises a driver warning and answers nothing, as
 *   mysqlnd does when MySQL answers its prepare with an OK packet.
 * - `WARN THEN ANSWER` raises a driver warning and still answers a count of 0.
 * - `SELECT 1` answers one row, any other `SELECT` one row holding its own length in bytes,
 *   and any other statement a count of 0.
 */
final class SimulatedMySqlConnection extends PDO
{
    /**
     * Whether the server has closed the connection.
     */
    public bool $closed = false;

    /**
     * Commands still answered before the connection closes, or null when it stays open.
     */
    public ?int $remaining = null;

    /**
     * Whether the next `DO 0` fails with an error other than a lost connection.
     */
    public bool $refuseCheck = false;

    /**
     * Commands the connection received, in order, including the one it failed.
     *
     * @var list<string>
     */
    public array $commands = [];

    /**
     * Opens the in-memory database the rows and counts come from.
     */
    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Answers a command sent without a result set: recreating the database, or checking the connection.
     */
    #[Override]
    public function exec(string $statement): int
    {
        $this->receive($statement);
        if ($statement === 'DO 0' && $this->refuseCheck) {
            $this->refuseCheck = false;
            throw self::failure('HY000', 1792, 'Cannot execute statement in a READ ONLY transaction.');
        }
        return 0;
    }

    /**
     * Answers the statement under test.
     *
     * @param int|null $fetchMode Ignored
     * @param mixed ...$fetchModeArgs Ignored
     */
    #[Override]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->receive($query);
        $statement = strtoupper(preg_replace('/\s+/', ' ', trim($query)) ?? $query);
        if ($statement === 'COMMIT AND NO CHAIN RELEASE') {
            $this->closed = true;
        } elseif ($statement === 'CLOSE AFTER THE CHECK') {
            $this->remaining = 1;
        } elseif ($statement === 'REFUSE THE CHECK') {
            $this->refuseCheck = true;
        } elseif ($statement === 'KILL CONNECTION_ID()') {
            $this->closed = true;
            throw self::failure('70100', 1317, 'Query execution was interrupted');
        } elseif ($statement === 'LOSE THE CONNECTION') {
            $this->closed = true;
            throw self::failure('HY000', 2013, 'Lost connection to MySQL server during query');
        } elseif ($statement === 'SET PERSIST TRANSACTION READ ONLY') {
            return $this->warn();
        } elseif ($statement === 'WARN THEN ANSWER') {
            $this->warn();
        } elseif ($statement === 'SELEC 1') {
            throw self::failure('42000', 1064, "You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'SELEC 1' at line 1");
        }
        $sql = match (true) {
            $statement === 'SELECT 1' => 'SELECT 1',
            str_starts_with($statement, 'SELECT ') => 'SELECT ' . strlen($query),
            default => 'PRAGMA user_version = 0',
        };
        $answer = parent::query($sql);
        if ($answer === false) {
            throw self::failure('HY000', 0, "SQLite refused {$sql}");
        }
        return $answer;
    }

    /**
     * Raises a genuine PDO warning, the way a driver reports a reply it cannot read, and answers nothing.
     */
    public function warn(): false
    {
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
        try {
            $answer = parent::query('NOT A STATEMENT');
        } finally {
            $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
        if ($answer !== false) {
            throw self::failure('HY000', 0, 'SQLite answered a statement it should refuse');
        }
        return false;
    }

    /**
     * Records a command, fails it when the connection is closed, and closes the connection when its last command arrived.
     */
    public function receive(string $command): void
    {
        $this->commands[] = $command;
        if ($this->remaining !== null && $this->remaining-- <= 0) {
            $this->closed = true;
            $this->remaining = null;
        }
        if ($this->closed) {
            throw self::failure('HY000', 2006, 'MySQL server has gone away');
        }
    }

    /**
     * Builds the exception PDO throws for a server or client error.
     */
    public static function failure(string $state, int $code, string $message): PDOException
    {
        $failure = new PDOException("SQLSTATE[{$state}]: {$message}");
        $failure->errorInfo = [$state, $code, $message];
        return $failure;
    }
}
