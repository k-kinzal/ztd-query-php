<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Schema\CheckConstraint;

/**
 * Dialect that names the table it asks about and refuses with the name of the constraint.
 */
final class FakeCheckDialect implements CheckConstraintDialect
{
    /**
     * {@inheritDoc}
     */
    public function checkQuery(string $tableName, array $checks): string
    {
        return 'PROBE ' . $tableName . ' ' . implode(',', array_keys($checks));
    }

    /**
     * {@inheritDoc}
     */
    public function failingRowQuery(string $tableName, array $columns): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered, ?array $failingRow = null): SimulationException
    {
        return new CheckViolationException($sql, $tableName, $check->name ?? '', ($altered ? 'altered ' : 'broken ') . ($check->name ?? ''), 'HY000', 3819);
    }
}
