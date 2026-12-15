<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\RowCounting;
use ZtdQuery\Shadow\Write\RowRequirement;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * A write policy of no database, composed of the requirements and the counting a test gives it.
 */
final class FakeWritePolicy implements WritePolicy
{
    /**
     * @param list<RowRequirement> $requirements Judge a row, in order
     */
    public function __construct(
        private readonly array $requirements = [],
        private readonly RowCounting $counting = new FakeRowCounting(),
    ) {
    }

    /**
     * Returns the first refusal a requirement gives the row.
     */
    public function refusal(ProposedRow $row): ?SimulationException
    {
        foreach ($this->requirements as $requirement) {
            $refusal = $requirement->refusal($row);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Returns the counting the test gave.
     */
    public function counting(): RowCounting
    {
        return $this->counting;
    }
}
