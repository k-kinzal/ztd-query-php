<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Exception\SimulationException;

/**
 * One rule of a database that a row must keep to be written, such as its NOT NULL constraints, for a
 * {@see WritePolicy} to compose.
 */
interface RowRequirement
{
    /**
     * Returns the refusal the database gives the row, or null when the row keeps the requirement.
     */
    public function refusal(ProposedRow $row): ?SimulationException;
}
