<?php

declare(strict_types=1);

namespace ZtdQuery\Exception;

use Throwable;

/**
 * Refuses a statement ZTD cannot simulate.
 *
 * ZTD never writes to the database, so a statement it cannot work out the
 * effect of is refused rather than run. The statement is carried whole,
 * because what a caller needs in order to act on this is which statement was
 * refused, not only that one was.
 */
final class UnsupportedSqlException extends SimulationException
{
    /** @var string The category of a statement whose kind ZTD does not simulate at all */
    private const STATEMENT_KIND = 'Statement type not supported';

    /** @var string The statement being refused, as written */
    private string $sql;

    /** @var string What about it ZTD cannot simulate */
    private string $category;

    /** @var bool Whether ZTD refuses the statement whatever it says, as one it never simulates */
    private bool $notSimulated = false;

    /**
     * @param string $sql The statement being refused, as written
     * @param string $category What about it ZTD cannot simulate
     * @param Throwable|null $previous What made this impossible, where something did
     */
    public function __construct(string $sql, string $category = 'Unsupported', ?Throwable $previous = null)
    {
        parent::__construct(sprintf('ZTD Write Protection: %s SQL statement.', $category), 0, $previous);
        $this->sql = $sql;
        $this->category = $category;
    }

    /**
     * Refuses a statement ZTD never simulates, whatever it says.
     *
     * That is a statement of a kind ZTD does not simulate at all, such as GRANT or CREATE VIEW, or one
     * whose effect ZTD can never work out, such as a statement reading a file on the server. It is told
     * apart from a statement ZTD simulates that is written in a way ZTD cannot simulate.
     *
     * @param string $sql The statement being refused, as written
     * @param string $category What about it ZTD never simulates; by default its kind, `Statement type not supported`
     *
     * @return self The refusal, for which isNotSimulated() answers true
     */
    public static function notSimulated(string $sql, string $category = self::STATEMENT_KIND): self
    {
        $refusal = new self($sql, $category);
        $refusal->notSimulated = true;

        return $refusal;
    }

    /**
     * Answers whether the statement is refused as one ZTD never simulates, whatever it says.
     *
     * @return bool True for a refusal made by notSimulated(), false for any other reason
     */
    public function isNotSimulated(): bool
    {
        return $this->notSimulated;
    }

    /**
     * Answers the statement being refused.
     *
     * @return string The statement, as written
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Answers what about the statement ZTD cannot simulate.
     *
     * @return string What was refused
     */
    public function getCategory(): string
    {
        return $this->category;
    }
}
