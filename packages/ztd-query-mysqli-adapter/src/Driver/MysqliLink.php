<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Driver;

use mysqli;
use WeakReference;
use ZtdQuery\Connection\Exception\DatabaseException;

/**
 * Refers to the connection the session runs its statements on.
 *
 * A ZtdMysqli is itself that connection and owns the session, so the session refers to it
 * weakly: a strong reference would be a cycle that keeps the connection open after the
 * application has dropped it, where mysqli closes a connection as soon as it is dropped.
 */
final class MysqliLink
{
    /**
     * @var WeakReference<mysqli>|null
     */
    private readonly ?WeakReference $weak;

    private readonly ?mysqli $strong;

    /**
     * Refer to the connection, weakly when it owns the session.
     */
    public function __construct(mysqli $connection, bool $ownsSession = false)
    {
        $this->weak = $ownsSession ? WeakReference::create($connection) : null;
        $this->strong = $ownsSession ? null : $connection;
    }

    /**
     * Return the connection.
     *
     * @throws DatabaseException When the connection that owned the session has been dropped.
     */
    public function connection(): mysqli
    {
        return $this->strong ?? $this->weak?->get() ?? throw new DatabaseException('mysqli object is already closed');
    }
}
