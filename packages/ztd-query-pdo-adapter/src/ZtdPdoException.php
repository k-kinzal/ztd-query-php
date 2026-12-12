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
}
