<?php

declare(strict_types=1);

namespace ZtdQuery\Exception;

use RuntimeException;
use ZtdQuery\Exception\Database\DatabaseError;

/**
 * Base type for failures produced by ZTD simulation rather than the driver.
 *
 * A refusal raised where the database's words are known, by a platform, carries them; one raised by the
 * core, which knows no database, carries none, and the platform describes it once it is raised.
 */
abstract class SimulationException extends RuntimeException
{
    /**
     * Answers what the database reports for the statement this refuses, where the refusal carries it.
     *
     * @return DatabaseError|null What the database reports, or null when the refusal does not carry it
     */
    public function databaseError(): ?DatabaseError
    {
        return null;
    }
}
