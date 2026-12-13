<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo;

use PDOException;
use Throwable;

/**
 * ZTD-specific exception that extends PDOException.
 *
 * This allows users to catch either PDOException or ZtdPdoException
 * for ZTD-specific errors while maintaining compatibility with
 * existing PDO exception handling code.
 *
 * When the failure is one the database reported through PDO, the exception
 * carries the SQLSTATE as its code and PDO's error information, as the
 * PDOException that reported it does, so that code reading them sees what the
 * database said.
 * @visibility public
 * @example Catch ZTD failures as PDO exceptions
 *     $error = new \ZtdQuery\Adapter\Pdo\ZtdPdoException('Cannot simulate this statement');
 *     $error instanceof \PDOException // => true
 */
class ZtdPdoException extends PDOException
{
    /**
     * Binds the instance to what it will work from.
     *
     * @param string $message
     * @param int $code
     * @param ?Throwable $previous
     * @visibility public
     * @example Preserve the original database failure
     *     $cause = new \RuntimeException('Database failure');
     *     $error = new \ZtdQuery\Adapter\Pdo\ZtdPdoException('Simulation failed', 7, $cause);
     *     $error->getMessage() // => 'Simulation failed'
     *     $error->getCode() // => 7
     *     $error->getPrevious() === $cause // => true
     * @example Carry the SQLSTATE the database reported
     *     $reported = new \PDOException('SQLSTATE[22001]: String data, right truncated');
     *     $reported->errorInfo = ['22001', 7, 'ERROR:  value too long for type character varying(5)'];
     *     $error = new \ZtdQuery\Adapter\Pdo\ZtdPdoException('Simulation failed', 0, new \RuntimeException('Database failure', 0, $reported));
     *     $error->errorInfo // => ['22001', 7, 'ERROR:  value too long for type character varying(5)']
     */
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $cause = $previous;
        while ($cause !== null && !$cause instanceof PDOException) {
            $cause = $cause->getPrevious();
        }
        if ($code === 0 && $cause instanceof PDOException) {
            $this->code = $cause->getCode();
            $this->errorInfo = $cause->errorInfo;
        }
    }

    /**
     * Raises a failure the way PDO raises an error of the database: the SQLSTATE as the code, and the
     * SQLSTATE, the driver's error code and the database's message as the error information.
     *
     * @param string $message The message, as PDO words it, such as `SQLSTATE[23000]: Integrity constraint violation: 19 ...`
     * @param array{0: string, 1: int|null, 2: string|null} $errorInfo The SQLSTATE, the driver's error code and its message
     * @param Throwable|null $previous What the failure came from
     *
     * @return self The failure, as PDO would have raised it
     * @visibility public
     * @example Raise a repeated key as SQLite reports it
     *     $error = \ZtdQuery\Adapter\Pdo\ZtdPdoException::reported(
     *         'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t.id',
     *         ['23000', 19, 'UNIQUE constraint failed: t.id'],
     *     );
     *     $error->getCode() // => '23000'
     *     $error->errorInfo // => ['23000', 19, 'UNIQUE constraint failed: t.id']
     */
    public static function reported(string $message, array $errorInfo, ?Throwable $previous = null): self
    {
        $exception = new self($message, 0, $previous);
        $exception->code = $errorInfo[0];
        $exception->errorInfo = $errorInfo;

        return $exception;
    }
}
