<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use PDO;
use PDOStatement;

/**
 * What errorCode() and errorInfo() answer for a connection or a statement.
 *
 * PDO keeps the error of the last operation of a connection, and apart from it the error of the last
 * operation of each statement. ZTD carries an operation out on statements of its own or refuses it without
 * reaching the driver at all, so the driver's own error information does not tell what happened; it is kept
 * here instead. Where an operation was handed to the driver as it was, the driver's own information is
 * answered.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class ErrorState
{
    /**
     * @var array{0: string, 1: int|null, 2: string|null}|null The error of the last operation, or null to answer the driver's
     */
    private ?array $info = null;

    /**
     * Starts an operation, which has failed in nothing yet.
     */
    public function clear(): void
    {
        $this->info = ['00000', null, null];
    }

    /**
     * Answers the driver's own error information from here on, because the operation was handed to it.
     */
    public function delegate(): void
    {
        $this->info = null;
    }

    /**
     * Answers the driver's own error information once an operation handed to the driver failed, which
     * leaves its error there; one that succeeded leaves the error of the last operation as it was, as a
     * PDO transaction method does.
     */
    public function delegateUnless(bool $succeeded): void
    {
        if (!$succeeded) {
            $this->info = null;
        }
    }

    /**
     * Records the error the operation failed with, where there is one.
     *
     * @param array{0: string, 1: int|null, 2: string|null}|null $info The SQLSTATE, the driver's error code and
     *     its message, or null when nothing failed
     */
    public function fail(?array $info): void
    {
        if ($info !== null) {
            $this->info = $info;
        }
    }

    /**
     * Answers the error information of the last operation, where it is kept here.
     *
     * @return array{0: string, 1: int|null, 2: string|null}|null The information, or null to answer the driver's
     */
    public function recorded(): ?array
    {
        return $this->info;
    }

    /**
     * Returns what errorInfo() answers: the failure recorded here, or else what the driver reports.
     *
     * @param PDO|PDOStatement $native The connection or statement of the driver
     *
     * @return array{0: string|null, 1: int|null, 2: string|null}
     */
    public function info(PDO|PDOStatement $native): array
    {
        /**
         * @var array{0: string|null, 1: int|null, 2: string|null}
         */
        return $this->info ?? $native->errorInfo();
    }
}
