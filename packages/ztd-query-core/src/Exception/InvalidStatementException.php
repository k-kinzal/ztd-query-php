<?php

declare(strict_types=1);

namespace ZtdQuery\Exception;

/**
 * Refuses a statement ZTD simulates and will not let through.
 *
 * A simulated write or schema change never reaches the database, so ZTD
 * decides itself whether to refuse it, holding the session's tables. A
 * platform raises this when the statement cannot be bound against those
 * tables, such as an UPDATE of a column the table does not have, or breaks a
 * rule the platform checks on the database's behalf, such as a table with no
 * stored column. The refusal is ZTD's judgment modeled on the database, not
 * an answer from the database.
 *
 * The reason is a stable code naming the rule the statement breaks, such as
 * `unknown_column` or `duplicate_alias`, so that callers can tell rejections
 * apart without reading the message.
 */
final class InvalidStatementException extends SimulationException
{
    /** @var string The statement being rejected, as written */
    private string $sql;

    /** @var string The code of the rule the statement breaks */
    private string $reason;

    /**
     * @param string $sql The statement being rejected, as written
     * @param string $reason The code of the rule the statement breaks
     * @param string $detail What in the statement breaks the rule
     */
    public function __construct(string $sql, string $reason, string $detail)
    {
        parent::__construct(sprintf('ZTD Invalid Statement: %s', $detail));
        $this->sql = $sql;
        $this->reason = $reason;
    }

    /**
     * Answers the statement being rejected.
     *
     * @return string The statement, as written
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Answers the code of the rule the statement breaks.
     *
     * @return string A code such as `unknown_column`
     */
    public function getReason(): string
    {
        return $this->reason;
    }
}
