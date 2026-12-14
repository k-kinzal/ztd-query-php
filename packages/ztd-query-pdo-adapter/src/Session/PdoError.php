<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;
use ZtdQuery\Adapter\Pdo\Driver\UnraisedError;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Exception\Database\DatabaseError;

/**
 * An error as PDO reports it: its error information, its message, and the warning or exception it raises.
 *
 * The error information is what errorInfo() answers: the SQLSTATE, the driver's error code and the driver's
 * message. PDO words the message of the exception or warning from them as
 * `SQLSTATE[<state>]: <description>: <code> <message>` (pdo_handle_error() in ext/pdo/pdo_dbh.c), leaving out
 * the code when the driver reports none.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class PdoError
{
    /**
     * Error code pdo_pgsql reports for every error of the server: libpq's PGRES_FATAL_ERROR.
     */
    private const POSTGRESQL_FATAL_ERROR = 7;

    /**
     * @param array{0: string, 1: int|null, 2: string|null} $info What errorInfo() answers for it
     * @param string $message The message of the exception or warning
     * @param Throwable|null $cause What the error came from
     */
    public function __construct(
        public readonly array $info,
        public readonly string $message,
        public readonly ?Throwable $cause = null,
    ) {
    }

    /**
     * Answers the error a driver reports for what the database reports.
     *
     * pdo_pgsql reports libpq's message, which puts the severity before PostgreSQL's message, the line it
     * points at, its detail and its hint after it, and PGRES_FATAL_ERROR as the code; the other drivers report the
     * database's code and message as they are.
     *
     * @param DatabaseError $error What the database reports
     * @param string $driver The PDO driver, such as `mysql`
     * @param string $statement The statement, as the application wrote it
     * @param Throwable|null $cause What the error came from
     */
    public static function of(DatabaseError $error, string $driver, string $statement, ?Throwable $cause = null): self
    {
        if ($driver !== 'pgsql') {
            return self::fromInfo([$error->sqlState, $error->driverErrorCode, $error->message], $cause);
        }
        $message = 'ERROR:  ' . $error->message . "\n"
            . ($error->position === null ? '' : (new PostgreSqlErrorCursor())->render($statement, $error->position))
            . ($error->detail === null ? '' : 'DETAIL:  ' . $error->detail . "\n")
            . ($error->hint === null ? '' : 'HINT:  ' . $error->hint . "\n");

        return self::fromInfo([$error->sqlState, self::POSTGRESQL_FATAL_ERROR, rtrim($message, "\r\n")], $cause);
    }

    /**
     * Answers the error a PDOException reports.
     *
     * An error the driver recorded without raising it carries no message, and is worded from its information.
     */
    public static function fromException(PDOException $exception): self
    {
        $info = self::reportedBy($exception);
        if ($exception instanceof UnraisedError && $info !== null) {
            return self::fromInfo($info, $exception);
        }

        return new self($info ?? [(string) $exception->getCode(), null, null], $exception->getMessage(), $exception);
    }

    /**
     * Answers the error whose information errorInfo() answers, worded as PDO words it.
     *
     * @param array{0: string, 1: int|null, 2: string|null} $info The SQLSTATE, the driver's error code and its message
     */
    public static function fromInfo(array $info, ?Throwable $cause = null): self
    {
        [$sqlState, $code, $supplement] = $info;
        $description = (new SqlStateDescriptions())->of($sqlState);
        $message = match (true) {
            $code !== null && $code !== 0 && $supplement !== null => sprintf('SQLSTATE[%s]: %s: %d %s', $sqlState, $description, $code, $supplement),
            $supplement !== null => sprintf('SQLSTATE[%s]: %s: %s', $sqlState, $description, $supplement),
            default => sprintf('SQLSTATE[%s]: %s', $sqlState, $description),
        };

        return new self($info, $message, $cause);
    }

    /**
     * Reads the error information a connection, a statement or an exception of the driver holds, when it holds an error.
     *
     * @param PDO|PDOStatement|PDOException $source What reported the error
     *
     * @return array{0: string, 1: int|null, 2: string|null}|null The information, or null when it holds none
     */
    public static function reportedBy(PDO|PDOStatement|PDOException $source): ?array
    {
        $info = $source instanceof PDOException ? $source->errorInfo : $source->errorInfo();
        $sqlState = $info[0] ?? null;
        if (!is_string($sqlState) || $sqlState === '' || $sqlState === '00000') {
            return null;
        }
        $code = $info[1] ?? null;
        $message = $info[2] ?? null;

        return [$sqlState, is_int($code) ? $code : null, is_string($message) ? $message : null];
    }

    /**
     * Raises the error as PDO raises it in an error mode: an exception, a warning, or nothing.
     *
     * PHP lets no code but its own raise E_WARNING, so the warning PDO raises in ERRMODE_WARNING is raised
     * as E_USER_WARNING, with the message PDO gives it.
     *
     * @param int $mode The connection's error mode, PDO::ATTR_ERRMODE
     * @param string $function The method PDO names in the warning, such as `PDO::exec()`
     *
     * @throws ZtdPdoException In ERRMODE_EXCEPTION
     */
    public function raise(int $mode, string $function): void
    {
        if ($mode === PDO::ERRMODE_EXCEPTION) {
            throw ZtdPdoException::reported($this->message, $this->info, $this->cause);
        }
        if ($mode === PDO::ERRMODE_WARNING) {
            trigger_error($function . ': ' . $this->message, E_USER_WARNING);
        }
    }
}
