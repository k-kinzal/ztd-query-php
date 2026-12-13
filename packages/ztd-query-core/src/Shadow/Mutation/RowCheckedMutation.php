<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation;

/**
 * A mutation that checks the CHECK constraints of each row it writes, at the point the database checks them.
 *
 * A mutation that is not one leaves its rows to be checked once it is written, all together.
 */
interface RowCheckedMutation extends ShadowMutation
{
    /**
     * Sets what the mutation asks about each row it writes, for its next apply.
     *
     * @param RowChecks $checks Answers whether a row keeps the CHECK constraints of its table
     */
    public function checkRowsWith(RowChecks $checks): void;
}
