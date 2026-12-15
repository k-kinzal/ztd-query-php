<?php

declare(strict_types=1);

namespace ZtdQuery;

use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\AbortingTransactions;
use ZtdQuery\Platform\CopyTarget;
use ZtdQuery\Platform\ForeignKeySetting;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Shadow\CheckConstraintEnforcer;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ReferentialIntegrityEnforcer;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\ShadowApplication;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Rewrites and executes SQL against one session using an injected database platform.
 *
 * The executor owns execution policy. Session owns mutable virtual state, and
 * Platform supplies database semantics without creating or owning sessions.
 *
 * @visibility public
 * @example Accept database semantics through dependency injection
 *     $connect = static fn (\ZtdQuery\Connection\ConnectionInterface $connection, \ZtdQuery\Platform $platform): \ZtdQuery\QueryExecutor => new \ZtdQuery\QueryExecutor($connection, $platform);
 *     $connect instanceof \Closure // => true
 * @phpstan-import-type Row from StatementInterface
 */
final class QueryExecutor
{
    private readonly Session $session;
    private readonly SqlRewriter $rewriter;
    private readonly ShadowApplication $shadowApplication;
    private readonly ReferentialIntegrityEnforcer $referentialIntegrity;
    private readonly RewriteRefusal $refusals;
    private readonly ?ErrorDialect $errors;

    /**
     * Reflect a fresh catalog unless the caller supplies virtual session state.
     * Reflection failures propagate before the executor can be used.
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly Platform $platform,
        ZtdConfig $config = new ZtdConfig(),
        ?Session $session = null,
        private readonly ResultSelectRunner $resultSelectRunner = new ResultSelectRunner(),
    ) {
        $this->session = $session ?? new Session(
            registry: $platform->reflectSchema($connection),
            views: $platform->reflectViews($connection),
        );
        $this->rewriter = $platform->createRewriter($this->session->store(), $this->session->registry(), $this->session->views());
        $this->errors = $this->rewriter instanceof ErrorDialect ? $this->rewriter : null;
        $session = $this->session;
        $this->referentialIntegrity = new ReferentialIntegrityEnforcer(
            $this->session->registry(),
            $platform instanceof ForeignKeySetting ? static fn (): bool => $platform->enforcesForeignKeys($connection) : null,
            static fn (): bool => $session->inTransaction(),
        );
        $this->shadowApplication = new ShadowApplication(
            $this->session->store(),
            $this->referentialIntegrity,
            $this->session->registry(),
            $this->rewriter,
            $this->rewriter instanceof CheckConstraintDialect
                ? new CheckConstraintEnforcer($this->session->store(), $this->session->registry(), $this->rewriter, $connection)
                : null,
            $this->errors,
        );
        $this->refusals = new RewriteRefusal($config, $this->errors);
    }

    /**
     * Return the virtual state shared by statements executed through this executor.
     */
    public function session(): Session
    {
        return $this->session;
    }

    /**
     * Return the injected database semantics and optional capabilities.
     */
    public function platform(): Platform
    {
        return $this->platform;
    }

    /**
     * Writes a mutation into the shadow, and remembers the identity it produced.
     *
     * @param ShadowMutation $mutation Mutation to write
     * @param ResultSet $resultSet What the rewritten statement read back
     * @param string $sql Statement being simulated, for the refusal
     * @param GeneratedKeys $generated The keys the rows hold, read off the rows the statement produced ({@see GeneratedKeys::read()})
     * @param list<ProposedRow>|null $proposals The row each result row proposes, or null when the rows do not tell where their values come from
     *
     * @return MutationImpact What the statement came to
     *
     * @throws DatabaseException When the shadow refuses the statement
     */
    public function applyShadow(ShadowMutation $mutation, ResultSet $resultSet, string $sql, GeneratedKeys $generated = new GeneratedKeys(), ?array $proposals = null): MutationImpact
    {
        $impact = $this->shadowApplication->apply($mutation, $resultSet, $sql, $generated, $proposals);
        $this->session->rememberInsertId($this->shadowApplication->lastInsertIdOf($mutation, $impact, $generated->first()));
        $this->session->rememberGeneratedKey($generated->first());

        return $impact;
    }

    /**
     * Whether the plan's SQL should be executed against the database.
     */
    public function shouldExecute(RewritePlan $plan): bool
    {
        return $plan->kind() !== QueryKind::SKIPPED;
    }

    /**
     * Whether the plan requires post-execution processing via processExecutedStatement().
     */
    public function needsPostProcessing(RewritePlan $plan): bool
    {
        return $plan->kind() === QueryKind::WRITE_SIMULATED
            || $plan->kind() === QueryKind::DDL_SIMULATED;
    }

    /**
     * Create an empty write-simulated result for skipped writes.
     */
    public function createEmptyWriteResult(): ExecuteResult
    {
        return GenericExecuteResult::fromBufferedRows([], QueryKind::WRITE_SIMULATED);
    }

    /**
     * Answers the transaction statement a statement is, if it is one.
     *
     * @param string $sql Statement as it was written
     *
     * @return TransactionStatement|null What it does to the transaction, or null when it is not one
     */
    public function transactionStatement(string $sql): ?TransactionStatement
    {
        return $this->rewriter->transactionStatement($sql);
    }

    /**
     * Refuses to commit the session's transaction while a key declared deferred is left dangling.
     *
     * A key declared `DEFERRABLE INITIALLY DEFERRED` is checked when the
     * transaction commits, not at each statement. A database that aborts
     * transactions ({@see AbortingTransactions}) ends the transaction when it
     * refuses the commit, so the session's transaction is rolled back before
     * the refusal is thrown; the caller rolls back the connection's. Any other
     * leaves it open, as it was.
     *
     * @param TransactionStatement|null $statement Statement that would commit, or null for a commit through the driver
     *
     * @throws DatabaseException When a key declared deferred is left dangling
     */
    public function assertCommittable(?TransactionStatement $statement = null): void
    {
        $start = $this->session->transactionStart();
        if (
            $start === null
            || $this->session->isTransactionAborted()
            || ($statement !== null && !$this->session->transactionOutcome($statement)->commits())
        ) {
            return;
        }

        try {
            $this->referentialIntegrity->assertDeferredHold($start, $this->session->store(), 'COMMIT');
        } catch (ForeignKeyViolationException $refusal) {
            if ($this->refusedCommitRollsBack()) {
                $this->session->rollBackTransaction();
            }

            throw DatabaseException::refusing($refusal, $this->errors);
        }
    }

    /**
     * Marks the session's transaction aborted where the database aborts a transaction once a statement in it fails.
     *
     * PostgreSQL does ({@see AbortingTransactions}): after a failed statement
     * it refuses every statement until the transaction is rolled back, or
     * rolled back to a savepoint declared before the failure, and a COMMIT
     * rolls it back. MySQL and SQLite let the transaction go on, so nothing is
     * marked for them.
     */
    public function abortTransaction(): void
    {
        if ($this->platform instanceof AbortingTransactions) {
            $this->session->abortTransaction();
        }
    }

    /**
     * Refuses a statement in a transaction a failed statement has aborted, as PostgreSQL refuses it.
     *
     * COMMIT, ROLLBACK and ROLLBACK TO SAVEPOINT may still run.
     *
     * @param TransactionStatement|null $statement Statement about to run, when it is a transaction statement
     *
     * @throws DatabaseException When the transaction is aborted and the statement may not run in it
     */
    public function assertNotAborted(?TransactionStatement $statement = null): void
    {
        if (
            !$this->session->isTransactionAborted()
            || ($statement !== null && $this->session->transactionOutcome($statement)->permittedAfterFailure())
        ) {
            return;
        }

        $message = 'current transaction is aborted, commands ignored until end of transaction block';

        throw new DatabaseException($message, databaseError: new DatabaseError('25P02', null, $message));
    }

    /**
     * Reports whether the database ends a transaction whose commit it refuses, rolling it back.
     */
    public function refusedCommitRollsBack(): bool
    {
        return $this->platform instanceof AbortingTransactions;
    }

    /**
     * Answers what a COPY statement is written against, where everything it needs is known.
     *
     * @param string $relation Relation as the statement named it
     * @param string|null $fields Column list as the statement wrote it, or null for every column
     *
     * @return CopyTarget|null The target, or null when the dialect has no COPY or the table is undescribed
     */
    public function copyTarget(string $relation, ?string $fields): ?CopyTarget
    {
        $support = $this->platform->copySupport();
        if ($support === null) {
            return null;
        }
        $definition = $this->session->tableDefinition($support->tableName($relation));
        if ($definition === null) {
            return null;
        }

        return $support->target($relation, $fields, $definition);
    }

    /**
     * Rewrite SQL using the configured rewriter.
     *
     * Applies the configured refusal policy to unsupported SQL and unknown schemas.
     * Any other refusal is refused whatever the policy: a statement the platform
     * refuses as invalid would let a write the database cannot carry out pass
     * unnoticed, and a statement naming a table the session dropped would reach
     * the physical table the session dropped. A refusal is passed on with what
     * the database reports for the statement, where the platform knows it.
     *
     * @throws DatabaseException When config is Exception mode and rewrite fails, or the platform refuses the statement.
     */
    public function rewrite(string $sql): RewritePlan
    {
        try {
            return $this->rewriter->rewrite($sql);
        } catch (UnsupportedSqlException $e) {
            return $this->refusals->forUnsupported($e, $sql);
        } catch (UnknownSchemaException $e) {
            return $this->refusals->forUnknownSchema($e, $sql, $this->rewriter->emptyResultSelect());
        } catch (SimulationException $e) {
            throw DatabaseException::refusing($e, $this->errors);
        }
    }

    /**
     * Answers the refusal a failure the database reported for a rewritten statement stands for.
     *
     * ZTD decides some refusals while the database runs the rewritten statement, by making the database
     * fail it with a message ZTD chose. An adapter asks here before it presents a failure of a rewritten
     * statement, so that such a refusal is presented as what the database reports for the statement as
     * written.
     *
     * @param string $message The message the database reported, as the driver gives it
     *
     * @return DatabaseError|null What the database reports for the statement as written, or null when the
     *     message is the database's own
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        return $this->errors?->raisedRefusal($message);
    }

    /**
     * @return list<string>
     */
    public function splitStatements(string $sql): array
    {
        return $this->rewriter->splitStatements($sql);
    }

    /**
     * Process an already-executed statement based on the rewrite plan.
     *
     * This method handles post-execution logic like shadow application for write queries.
     * Use this when you need to control statement preparation and execution externally.
     *
     * @param RewritePlan $plan The rewrite plan from rewrite().
     * @param StatementInterface $statement The already-executed statement.
     * @return ExecuteResult The execution result.
     *
     * @throws DatabaseException When the shadow refuses the statement
     */
    public function processExecutedStatement(RewritePlan $plan, StatementInterface $statement): ExecuteResult
    {
        if ($plan->kind() === QueryKind::READ) {
            return GenericExecuteResult::fromStatement($statement, QueryKind::READ);
        }

        [$resultSet, $generated, $proposals] = $this->readWrite($plan, $this->resultSelectRunner->readResultSet($statement, $this->platform->resultColumnTypeResolver()));
        $rows = $resultSet->rows;

        $mutation = $plan->requireMutation();
        $impact = $this->applyShadow($mutation, $resultSet, $plan->sql(), $generated, $proposals);
        $returningProjection = $plan->returningProjection();
        $resultRows = $returningProjection !== null
            ? $returningProjection->project($impact->returningRows())
            : $rows;

        return GenericExecuteResult::fromBufferedRows(
            $resultRows,
            QueryKind::WRITE_SIMULATED,
            $impact->affectedRowCount($plan->affectedRowsMode()),
            $returningProjection !== null,
        );
    }

    /**
     * Run result-select query and apply shadow mutation.
     *
     * This method executes a result-select query using the provided executor,
     * then applies the mutation from the rewrite plan to the shadow store.
     *
     * @param RewritePlan $plan The rewrite plan containing the SQL and mutation.
     * @param callable(string): (StatementInterface|false) $executor Function to execute SQL.
     * @return array<int, Row> The affected rows.
     * @throws UnsupportedSqlException When the plan carries no mutation to write.
     *
     * @throws DatabaseException When the shadow refuses the statement
     */
    public function runResultSelectAndApplyShadow(RewritePlan $plan, callable $executor): array
    {
        $mutation = $plan->requireMutation();

        [$resultSet, $generated, $proposals] = $this->readWrite($plan, $this->resultSelectRunner->runResultSet(
            $plan->sql(),
            $executor,
            $this->platform->resultColumnTypeResolver(),
        ));
        $this->applyShadow($mutation, $resultSet, $plan->sql(), $generated, $proposals);

        return $resultSet->rows;
    }

    /**
     * Execute an exec-style statement with ZTD rewriting and shadow application.
     *
     * @param string $sql The original SQL statement.
     * @return int|false The number of affected rows, or false on failure.
     * @throws DatabaseException When config is Exception mode and rewrite fails.
     */
    public function execStatement(string $sql): int|false
    {
        $plan = $this->rewrite($sql);

        if ($plan->kind() === QueryKind::SKIPPED) {
            return 0;
        }

        if ($plan->kind() === QueryKind::READ) {
            $stmt = $this->connection->query($plan->sql());
            if ($stmt === false) {
                return false;
            }
            return $stmt->rowCount();
        }

        $mutation = $plan->requireMutation();

        $statement = $this->connection->query($plan->sql());
        if ($statement === false) {
            return false;
        }
        [$resultSet, $generated, $proposals] = $this->readWrite($plan, $this->resultSelectRunner->readResultSet($statement, $this->platform->resultColumnTypeResolver()));
        $impact = $this->applyShadow($mutation, $resultSet, $sql, $generated, $proposals);

        return $impact->affectedRowCount($plan->affectedRowsMode());
    }

    /**
     * Takes what a write's rows carry for ZTD off them: the keys they were generated, and where their values come from.
     *
     * @return array{ResultSet, GeneratedKeys, list<ProposedRow>|null}
     */
    public function readWrite(RewritePlan $plan, ResultSet $resultSet): array
    {
        [$resultSet, $generated] = $plan->generatedKeys()->read($resultSet);
        [$resultSet, $proposals] = $plan->proposalColumns()->read($resultSet);

        return [$resultSet, $generated, $proposals];
    }
}
