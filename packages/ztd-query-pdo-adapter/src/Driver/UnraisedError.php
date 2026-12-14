<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Driver;

use PDOException;
use PDOStatement;

/**
 * An error the driver recorded on a statement without raising it, because the connection's error mode let it
 * answer false instead.
 *
 * It carries the statement's error information, as a PDOException the driver raises does, and no message of
 * its own: the session words the message from the information, as PDO words it.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class UnraisedError extends PDOException
{
    /**
     * Keeps the error information the statement recorded.
     *
     * @param array{0: string, 1: int|null, 2: string|null} $errorInfo The SQLSTATE, the driver's error code and its message
     */
    public function __construct(array $errorInfo)
    {
        parent::__construct('');
        $this->code = $errorInfo[0];
        $this->errorInfo = $errorInfo;
    }

    /**
     * Answers the error a statement recorded, when it recorded one.
     *
     * @return self|null The error, or null when the statement's last operation succeeded
     */
    public static function recordedBy(PDOStatement $statement): ?self
    {
        $info = $statement->errorInfo();
        $sqlState = $info[0] ?? null;
        if (!is_string($sqlState) || $sqlState === '' || $sqlState === '00000') {
            return null;
        }
        $code = $info[1] ?? null;
        $message = $info[2] ?? null;

        return new self([$sqlState, is_int($code) ? $code : null, is_string($message) ? $message : null]);
    }
}
