<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Exception\SimulationException;

/**
 * A rule of the database that a row must keep to be written, such as a NOT NULL constraint.
 */
interface RowRequirement
{
    /**
     * Returns the refusal the database gives the row, or null when the row keeps the requirement.
     */
    public function refusal(ProposedRow $row): ?SimulationException;
}
