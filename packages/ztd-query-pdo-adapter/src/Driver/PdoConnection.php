<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Driver;

use PDO;
use PDOException;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Platform\SqlPlaceholderEscaper;

/**
 * PDO adapter implementing ConnectionInterface for ZTD layer.
 *
 * This class wraps a PDO instance and provides the minimal interface
 * required by the ZTD session for executing queries.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class PdoConnection implements ConnectionInterface
{
    private PDO $pdo;

    /**
     * Binds the instance to what it will work from.
     *
     * @param PDO $pdo
     * @param SqlPlaceholderEscaper|null $escaper Writes the SQL ZTD runs so that PDO::query() reads no
     *     placeholder in it, when PDO::query() reads placeholders; null leaves the SQL as it is
     */
    public function __construct(PDO $pdo, private readonly ?SqlPlaceholderEscaper $escaper = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * Reports whether the driver emulates prepared statements; a driver without the attribute does not.
     *
     * PDO::query() reads placeholders only when the driver prepares on the server, and PDO::exec() never
     * does: an emulated query() and every exec() send the SQL as it is written.
     */
    public static function emulatesPrepares(PDO $pdo): bool
    {
        try {
            return (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseException On database error when PDO is in exception mode.
     */
    public function query(string $sql): StatementInterface|false
    {
        try {
            $stmt = $this->pdo->query($this->escaper === null || self::emulatesPrepares($this->pdo) ? $sql : $this->escaper->escape($sql));
            if ($stmt === false) {
                return false;
            }

            return new PdoStatement($stmt);
        } catch (PDOException $e) {
            throw new DatabaseException(
                $e->getMessage(),
                is_int($e->errorInfo[1] ?? null) ? $e->errorInfo[1] : null,
                (int) $e->getCode(),
                $e
            );
        }
    }

}
