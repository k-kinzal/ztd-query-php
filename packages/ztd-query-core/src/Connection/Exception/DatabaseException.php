<?php

declare(strict_types=1);

namespace ZtdQuery\Connection\Exception;

use RuntimeException;
use Throwable;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\SimulationException;

/**
 * Database exception that wraps driver-specific errors.
 *
 * This exception provides a unified interface for handling database errors
 * from different drivers (PDO, mysqli, SQLite3).
 *
 * When ZTD refused the statement in the database's place, the exception
 * carries what the database reports for that statement, so that an adapter
 * can present it the way its driver presents the database's own errors.
 */
class DatabaseException extends RuntimeException
{
    /**
     * Driver-specific error code.
     */
    private ?int $driverErrorCode;

    /**
     * @param string $message Exception message.
     * @param int|null $driverErrorCode Driver-specific error code.
     * @param int $code Exception code.
     * @param Throwable|null $previous Previous exception.
     * @param DatabaseError|null $databaseError What the database reports for a statement ZTD refused in its place,
     *     or null when the failure is not such a refusal
     */
    public function __construct(
        string $message,
        ?int $driverErrorCode = null,
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?DatabaseError $databaseError = null,
    ) {
        parent::__construct($message, $code, $previous);
        $this->driverErrorCode = $driverErrorCode;
    }

    /**
     * Passes a refusal on with what the database reports for the statement, where that is known.
     *
     * The refusal's own words come first; where it carries none, the dialect words it. A refusal the
     * database would not make, such as SQL ZTD cannot simulate, keeps ZTD's message and carries nothing.
     *
     * @param SimulationException $refusal The refusal ZTD raised
     * @param ErrorDialect|null $dialect Words refusals as the database does, or null when nothing does
     *
     * @return self The failure to pass on, with the refusal as its cause
     */
    public static function refusing(SimulationException $refusal, ?ErrorDialect $dialect = null): self
    {
        $error = $refusal->databaseError() ?? $dialect?->refusal($refusal);

        return new self(
            $error === null ? $refusal->getMessage() : $error->message,
            $error?->driverErrorCode,
            0,
            $refusal,
            $error,
        );
    }

    /**
     * Get the driver-specific error code.
     */
    public function getDriverErrorCode(): ?int
    {
        return $this->driverErrorCode;
    }

    /**
     * Answers what the database reports for the statement, when ZTD refused it in the database's place.
     *
     * @return DatabaseError|null What the database reports, or null when the failure is not such a refusal
     */
    public function databaseError(): ?DatabaseError
    {
        return $this->databaseError;
    }
}
