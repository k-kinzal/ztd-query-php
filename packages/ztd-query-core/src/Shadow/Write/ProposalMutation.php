<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * A mutation that writes the rows a write proposes, deciding each through its {@see WritePolicy}.
 *
 * Applying it with plain rows proposes each as given by the statement, except the columns the statement names for
 * every row as left out.
 */
interface ProposalMutation extends DataMutation
{
    /**
     * Writes the rows the policy admits, in order, and counts them when the policy counts.
     *
     * @param list<ProposedRow> $proposals
     *
     * @throws SimulationException When the database refuses a row
     */
    public function applyProposals(ShadowStore $store, array $proposals): void;

    /**
     * Returns the rows the last apply affected, as the policy counts them, or null when the policy leaves the count
     * to be read off the table.
     */
    public function affectedRows(): ?int;
}
