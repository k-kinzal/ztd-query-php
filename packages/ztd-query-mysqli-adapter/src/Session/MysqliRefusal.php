<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli;
use mysqli_sql_exception;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Connection\Exception\DatabaseException;

/**
 * Fails a call ZTD refused as mysqli fails a statement MySQL rejects, in the report mode mysqli_report() set.
 *
 * ZTD refuses a statement MySQL would reject, such as a duplicate key or a syntax error, before or after the SQL it
 * runs, so the server reports no error for it. The connection raises the refusal's error with SIGNAL instead, which
 * sets errno, error and sqlstate to MySQL's, throws a mysqli_sql_exception under MYSQLI_REPORT_STRICT, and raises a
 * warning under MYSQLI_REPORT_ERROR alone.
 *
 * SIGNAL takes a message of at most 128 characters, so a longer one, as a syntax error's or a foreign key's, is cut to
 * its first 128 characters in error and in the warning; the mysqli_sql_exception carries it whole.
 *
 * @example Fail a refused query as MySQL fails it
 *     $container = \Testcontainers\Testcontainers::run(\Container\MySqlRelease::fromEnvironment());
 *     $endpoint = $container->getData(\Container\Endpoint::class);
 *     $connection = new \mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
 *     $error = new \ZtdQuery\Exception\Database\DatabaseError('23000', 1062, "Duplicate entry '1' for key 'users.PRIMARY'");
 *     $failure = new \ZtdQuery\Connection\Exception\DatabaseException($error->message, 1062, 0, null, $error);
 *     mysqli_report(MYSQLI_REPORT_OFF);
 *     (new \ZtdQuery\Adapter\Mysqli\Session\MysqliRefusal($connection))->fail(new \ZtdQuery\Adapter\Mysqli\ZtdMysqliException($error->message, 0, $failure), 'query') // => false
 *     [$connection->errno, $connection->sqlstate, $connection->error] // => [1062, '23000', "Duplicate entry '1' for key 'users.PRIMARY'"]
 *     mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
 *     $connection->close();
 */
final class MysqliRefusal
{
    /**
     * @param mysqli $connection The connection the refused statement was sent on
     */
    public function __construct(private readonly mysqli $connection)
    {
    }

    /**
     * Fail the call with the MySQL error the refusal answers, raising it with the mysqli method of the name.
     *
     * The method names the call mysqli reports the error from, as query or real_query; it is given the SIGNAL.
     *
     * @return false Under MYSQLI_REPORT_OFF and MYSQLI_REPORT_ERROR
     * @throws mysqli_sql_exception Under MYSQLI_REPORT_STRICT, with MySQL's code, SQLSTATE and whole message
     * @throws ZtdMysqliException The refusal itself, when it answers no MySQL error or mysqli has no method of the name
     */
    public function fail(ZtdMysqliException $refusal, string $method): bool
    {
        $failure = $refusal->getPrevious();
        $error = $failure instanceof DatabaseException ? $failure->databaseError() : null;
        if ($error === null || $error->driverErrorCode === null) {
            throw $refusal;
        }
        $text = mb_substr($error->message, 0, 128, 'UTF-8');
        $signal = sprintf(
            "SIGNAL SQLSTATE '%s' SET MYSQL_ERRNO = %d, MESSAGE_TEXT = '%s'",
            mysqli_real_escape_string($this->connection, $error->sqlState),
            $error->driverErrorCode,
            mysqli_real_escape_string($this->connection, $text),
        );
        try {
            (new ReflectionMethod(mysqli::class, $method))->invoke($this->connection, $signal);
        } catch (ReflectionException) {
            throw $refusal;
        } catch (mysqli_sql_exception $reported) {
            if ($text === $error->message) {
                throw $reported;
            }
            $whole = new mysqli_sql_exception($error->message, $reported->getCode());
            (new ReflectionProperty(mysqli_sql_exception::class, 'sqlstate'))->setValue($whole, $reported->getSqlState());
            throw $whole;
        }

        return false;
    }
}
