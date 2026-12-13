<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\SimulationException;

/**
 * Words a repeated key as MySQL error 1062, and reads a refusal out of a message that starts with `ZTD:`.
 */
final class FakeErrorDialect implements ErrorDialect
{
    /**
     * {@inheritDoc}
     */
    public function refusal(SimulationException $refusal): ?DatabaseError
    {
        return $refusal instanceof DuplicateKeyException
            ? new DatabaseError('23000', 1062, sprintf("Duplicate entry '1' for key '%s.%s'", $refusal->getTableName(), $refusal->getKeyName()))
            : null;
    }

    /**
     * {@inheritDoc}
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        return str_starts_with($message, 'ZTD:') ? new DatabaseError('23000', 19, substr($message, 4)) : null;
    }
}
