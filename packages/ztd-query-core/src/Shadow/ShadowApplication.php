<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\RewriteStateCommitter;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\InsertIdDialect;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Mutation\Row\ResultSetMutation;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\Write\ProposalMutation;
use ZtdQuery\Shadow\Write\ProposedRow;

/**
 * Writes one simulated statement into the shadow, all of it or none of it.
 *
 * A statement that is refused part-way through must leave the shadow as it
 * was, or every later statement is simulated against a state the database
 * would never have been in, so the shadow is taken back to the snapshot
 * before the refusal is passed on.
 *
 * What comes out through here is a driver-shaped failure. A caller went
 * through an adapter that looks like PDO or mysqli, and a simulation-specific
 * exception surfacing there would be a type it has no reason to know about.
 */
final class ShadowApplication
{
    /**
     * @param ShadowStore $shadowStore Shadow the statement is written into
     * @param ReferentialIntegrityEnforcer $referentialIntegrity Carries the consequences outward
     * @param TableDefinitionRegistry $registry Answers what a table declares
     * @param SqlRewriter $rewriter Rewriter whose own state moves on with a committed insert
     * @param CheckConstraintEnforcer|null $checks Refuses rows that break a CHECK constraint, or null when the dialect cannot tell
     * @param ErrorDialect|null $errors Words a refusal the way the database words it, or null when nothing does
     */
    public function __construct(
        private readonly ShadowStore $shadowStore,
        private readonly ReferentialIntegrityEnforcer $referentialIntegrity,
        private readonly TableDefinitionRegistry $registry,
        private readonly SqlRewriter $rewriter,
        private readonly ?CheckConstraintEnforcer $checks = null,
        private readonly ?ErrorDialect $errors = null,
    ) {
    }

    /**
     * Writes a mutation into the shadow and answers what it came to.
     *
     * The rewriter's own state is committed with the keys the rows hold, once an insert is written.
     *
     * @param ShadowMutation $mutation Mutation to write
     * @param ResultSet $resultSet What the rewritten statement read back, without the marker of generated keys
     * @param string $sql Statement being simulated, for the refusal
     * @param GeneratedKeys $generated The keys the rows hold, read off the rows the statement produced
     * @param list<ProposedRow>|null $proposals The row each result row proposes, telling where its values come from, or null when the rows do not tell
     *
     * @return MutationImpact What the statement came to
     *
     * @throws DatabaseException When the shadow refuses the statement
     */
    public function apply(ShadowMutation $mutation, ResultSet $resultSet, string $sql, GeneratedKeys $generated = new GeneratedKeys(), ?array $proposals = null): MutationImpact
    {
        $before = $this->shadowStore->get($mutation->tableName());
        $snapshot = $this->shadowStore->snapshot();
        $definitions = $this->registry->snapshot();
        $rowChecks = $this->checks?->forStatement($sql);
        try {
            $this->write($mutation, $resultSet, $rowChecks, $proposals);
            $this->referentialIntegrity->synchronize(
                $snapshot,
                $this->shadowStore,
                $mutation,
                $resultSet->rows,
                $sql,
            );
            $this->checks?->enforce($snapshot, $definitions, $sql, $rowChecks);
        } catch (SimulationException $refusal) {
            $this->shadowStore->restore($snapshot);
            $this->registry->restore($definitions);

            throw DatabaseException::refusing($refusal, $this->errors);
        } catch (DatabaseException $failure) {
            $this->shadowStore->restore($snapshot);
            $this->registry->restore($definitions);

            throw $failure;
        }

        $impact = new MutationImpact(
            $mutation,
            $before,
            $resultSet->rows,
            $this->shadowStore->get($mutation->tableName()),
        );
        if ($impact->isInsertLike() && $this->rewriter instanceof RewriteStateCommitter) {
            $this->rewriter->commitRewriteState($generated);
        }

        return $impact;
    }

    /**
     * Writes a mutation into the shadow, having it ask about each row it writes where it can.
     *
     * @param ShadowMutation $mutation Mutation to write
     * @param ResultSet $resultSet What the rewritten statement read back
     * @param StatementRowChecks|null $rowChecks Answers whether a row keeps the CHECK constraints of its table, or null when the dialect cannot tell
     * @param list<ProposedRow>|null $proposals The row each result row proposes, or null when the rows do not tell where their values come from
     *
     * @throws SimulationException When the mutation refuses a row
     */
    public function write(ShadowMutation $mutation, ResultSet $resultSet, ?StatementRowChecks $rowChecks, ?array $proposals = null): void
    {
        if ($rowChecks !== null && $mutation instanceof RowCheckedMutation) {
            $mutation->checkRowsWith($rowChecks);
        }
        if ($proposals !== null && $mutation instanceof ProposalMutation) {
            $mutation->applyProposals($this->shadowStore, $proposals);
        } elseif ($mutation instanceof ResultSetMutation) {
            $mutation->applyResultSet($this->shadowStore, $resultSet);
        } else {
            $mutation->apply($this->shadowStore, $resultSet->rows);
        }
    }

    /**
     * Answers the identity a driver would report for a simulated insert.
     *
     * A table says which column a database numbers; where it says nothing and
     * the key is one column, that column is what a database would have
     * numbered. Only the last row counts, which is what lastInsertId() means.
     * A rewriter with its own rule for the identity, an InsertIdDialect, is
     * asked instead.
     *
     * @param ShadowMutation $mutation Mutation that was written
     * @param MutationImpact $impact What it came to
     * @param int|null $generatedKey The first key the statement generated, read off the rows it produced
     *
     * @return string|null The identity, or null when nothing was inserted or nothing was numbered
     */
    public function lastInsertIdOf(ShadowMutation $mutation, MutationImpact $impact, ?int $generatedKey = null): ?string
    {
        if ($this->rewriter instanceof InsertIdDialect) {
            return $this->rewriter->insertIdOf($generatedKey, $impact, $this->registry->get($mutation->tableName()));
        }
        if (!$impact->isInsertLike()) {
            return null;
        }

        $definition = $this->registry->get($mutation->tableName());
        $identityColumns = $definition !== null ? array_keys($definition->identityStrategies) : [];
        if ($identityColumns === [] && $definition !== null && count($definition->primaryKeys) === 1) {
            $identityColumns = $definition->primaryKeys;
        }
        $identityColumn = $identityColumns[0] ?? null;
        $returningRows = $impact->returningRows();
        $lastRow = $returningRows[count($returningRows) - 1] ?? null;
        $identityValue = $identityColumn !== null && $lastRow !== null
            ? ($lastRow[$identityColumn] ?? null)
            : null;

        return is_int($identityValue) || is_string($identityValue) ? (string) $identityValue : null;
    }
}
