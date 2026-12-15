<?php

declare(strict_types=1);

namespace ZtdQuery\Rewrite;

use RuntimeException;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\Write\ProposalColumns;

/**
 * Represents the rewrite outcome for a single SQL statement.
 */
final class RewritePlan
{
    /**
     * Rewritten SQL string.
     *
     * @var string
     */
    private string $sql;

    /**
     * Classified kind of the SQL statement.
     *
     * @var QueryKind
     */
    private QueryKind $kind;

    /**
     * Mutation to apply after execution when simulating writes.
     *
     * @var ShadowMutation|null
     */
    private ?ShadowMutation $mutation;

    private ?ReturningProjection $returningProjection;

    private AffectedRowsMode $affectedRowsMode;

    /**
     * @var list<ResultColumnOrigin|null>
     */
    private array $resultColumns;

    private GeneratedKeys $generatedKeys;

    private ProposalColumns $proposalColumns;

    /**
     * @param string $sql Rewritten SQL.
     * @param QueryKind $kind Classified kind of the statement.
     * @param ShadowMutation|null $mutation Optional mutation to apply after execution.
     * @param ReturningProjection|null $returningProjection Optional client-visible write projection.
     * @param AffectedRowsMode $affectedRowsMode Observable affected-row convention.
     * @param list<ResultColumnOrigin|null> $resultColumns The session table column each result column reads as it is, null for the others.
     * @param GeneratedKeys $generatedKeys The generated key column whose keys the statement's rows tell, when it inserts into one.
     * @param ProposalColumns $proposalColumns The columns whose source and implicit default the statement's rows tell, for the write policy of its mutation.
     */
    public function __construct(
        string $sql,
        QueryKind $kind,
        ?ShadowMutation $mutation = null,
        ?ReturningProjection $returningProjection = null,
        AffectedRowsMode $affectedRowsMode = AffectedRowsMode::Changed,
        array $resultColumns = [],
        GeneratedKeys $generatedKeys = new GeneratedKeys(),
        ProposalColumns $proposalColumns = new ProposalColumns(),
    ) {
        $this->sql = $sql;
        $this->kind = $kind;
        $this->mutation = $mutation;
        $this->returningProjection = $returningProjection;
        $this->affectedRowsMode = $affectedRowsMode;
        $this->resultColumns = $resultColumns;
        $this->generatedKeys = $generatedKeys;
        $this->proposalColumns = $proposalColumns;
    }

    /**
     * Get rewritten SQL.
     */
    public function sql(): string
    {
        return $this->sql;
    }

    /**
     * Get statement kind for routing decisions.
     */
    public function kind(): QueryKind
    {
        return $this->kind;
    }

    /**
     * Get the mutation for write simulation, if any.
     */
    public function mutation(): ?ShadowMutation
    {
        return $this->mutation;
    }

    /**
     * Answers the mutation a simulated write must carry.
     *
     * A plan whose kind says the write was simulated and that carries no
     * mutation describes nothing the shadow could be told, so the statement
     * is refused rather than read back as though it had been simulated.
     *
     * @return ShadowMutation The mutation
     *
     * @throws RuntimeException When the plan carries none
     */
    public function requireMutation(): ShadowMutation
    {
        if ($this->mutation === null) {
            throw new RuntimeException('ZTD Write Protection: Missing shadow mutation for write simulation.');
        }

        return $this->mutation;
    }

    /**
     * Returning projection.
     *
     * @return ?ReturningProjection
     */
    public function returningProjection(): ?ReturningProjection
    {
        return $this->returningProjection;
    }

    /**
     * Affected rows mode.
     *
     * @return AffectedRowsMode
     */
    public function affectedRowsMode(): AffectedRowsMode
    {
        return $this->affectedRowsMode;
    }

    /**
     * The session table column each result column of a read reads as it is, by position.
     *
     * A column computed from others, or read from anything but a session table, has null. A plan
     * that does not know its result columns has none at all.
     *
     * @return list<ResultColumnOrigin|null>
     */
    public function resultColumns(): array
    {
        return $this->resultColumns;
    }

    /**
     * Answers the generated key column the statement inserts into, whose rows tell which keys were generated.
     *
     * Which key a row gets can depend on values only known when the statement runs, so the keys are read off the rows
     * the statement produced ({@see GeneratedKeys::read()}). A plan that inserts into no such column has none.
     */
    public function generatedKeys(): GeneratedKeys
    {
        return $this->generatedKeys;
    }

    /**
     * Answers the columns whose source and implicit default the statement's rows tell.
     *
     * Whether a column takes its own default can differ from one row of the statement to the next, and its implicit
     * default is evaluated by the database, so both are read off the rows the statement produced
     * ({@see ProposalColumns::read()}). A plan whose rows tell nothing of this names no column.
     */
    public function proposalColumns(): ProposalColumns
    {
        return $this->proposalColumns;
    }
}
