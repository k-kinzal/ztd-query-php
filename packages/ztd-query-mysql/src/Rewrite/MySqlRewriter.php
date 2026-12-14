<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite;

use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionDatabase;
use ZtdQuery\Platform\MySql\Rewrite\Error\MySqlErrors;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector;
use ZtdQuery\Platform\MySql\Shadow\MySqlAutoIncrementCounter;
use ZtdQuery\Platform\MySql\Shadow\MySqlInsertId;
use ZtdQuery\Platform\MySql\Shadow\MySqlMutationResolver;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Transaction\MySqlTransactionStatementParser;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Rewrite\FirstBrokenCheckSelect;
use ZtdQuery\Rewrite\MultiRewritePlan;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\RewriteStateCommitter;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\InsertIdDialect;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Sql\TransactionStatement;

/**
 * MySQL rewrite implementation for ZTD.
 *
 * Reads each statement with the MySQL grammar through SQL Semantics, against the relations the session holds, and
 * rewrites it from that analysis: reads to read shadow CTEs, writes to the SELECT of the rows they leave.
 *
 * @visibility public
 * @example Compose a MySQL rewriter with caller-owned state
 *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
 *     $rewriter->rewrite('SELECT 1')->sql() // => 'SELECT 1'
 */
final class MySqlRewriter implements SqlRewriter, RewriteStateCommitter, CheckConstraintDialect, ErrorDialect, InsertIdDialect
{
    private MySqlStatementAnalyzer $analyzer;
    private TableDefinitionRegistry $registry;
    private StatementRewriter $statements;
    private ShadowIdentityAllocator $identities;
    private SessionDatabase $database;

    /**
     * Binds the session state the rewrites read and change, and the analyzer that reads the server's SQL.
     *
     * With a reflector of the session's connection, the session follows the server's current database: the tables of
     * each database are kept apart, and a statement reads and writes those of the database current when it runs.
     *
     * @visibility public
     * @example Bind schema and shadow data
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->rewrite('SELECT 1')->kind() // => \ZtdQuery\Rewrite\QueryKind::READ
     */
    public function __construct(
        ShadowStore $shadowStore,
        TableDefinitionRegistry $registry,
        ?ViewDefinitionSet $views = null,
        ?MySqlStatementAnalyzer $analyzer = null,
        ?CastRenderer $castRenderer = null,
        ?MySqlSchemaReflector $reflector = null,
    ) {
        $this->analyzer = $analyzer ?? new MySqlStatementAnalyzer();
        $this->registry = $registry;
        $castRenderer ??= new MySqlCastRenderer();
        $views ??= new ViewDefinitionSet();
        $this->identities = new ShadowIdentityAllocator();
        $this->database = new SessionDatabase($this->analyzer, $shadowStore, $registry, $views, $reflector);
        $this->statements = new StatementRewriter(
            $this->analyzer,
            new MySqlQueryGuard($this->analyzer),
            new MySqlMutationResolver($shadowStore, $registry, $this->analyzer, $castRenderer),
            $registry,
            $shadowStore,
            $views,
            $this->identities,
            $castRenderer,
            $this->database,
        );
    }

    /**
     * Records that the client may have switched the session's current database outside SQL, as
     * `mysqli::select_db()` and `mysqli::change_user()` do.
     *
     * The rewriter asks the server for its current database before it reads the next statement.
     */
    public function currentDatabaseChanged(): void
    {
        $this->database->changed();
    }

    /**
     * Returns the transaction command a statement is, or null for any other statement.
     *
     * @visibility public
     * @example Recognize transaction commands independently of query classification
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->transactionStatement('START TRANSACTION') instanceof \ZtdQuery\Sql\TransactionStatement // => true
     *     $rewriter->transactionStatement('SELECT 1') // => null
     */
    public function transactionStatement(string $sql): ?TransactionStatement
    {
        return (new MySqlTransactionStatementParser($this->analyzer))->parse($sql);
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnsupportedSqlException When SQL is empty, unparseable, or multi-statement.
     * @throws UnknownSchemaException When SQL references unknown tables/columns.
     * @visibility public
     * @example Reject multiple statements on the single-statement API
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->rewrite('SELECT 1; SELECT 2') // throws \ZtdQuery\Exception\UnsupportedSqlException: Multi-statement
     */
    public function rewrite(string $sql): RewritePlan
    {
        $this->database->follow();
        $statements = $this->analyzer->split($sql);
        if ($statements === []) {
            throw new UnsupportedSqlException($sql, 'Empty or unparseable');
        }
        if (count($statements) !== 1) {
            throw new UnsupportedSqlException($sql, 'Multi-statement');
        }
        return $this->statements->rewriteStatement($statements[0], $sql);
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnsupportedSqlException When SQL is empty or unparseable.
     * @throws UnknownSchemaException When SQL references unknown tables/columns.
     * @visibility public
     * @example Produce an ordered multi-statement plan
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $plans = $rewriter->rewriteMultiple('SELECT 1; SELECT 2');
     *     $plans->count() // => 2
     *     $plans->get(1)?->sql() // => 'SELECT 2'
     */
    public function rewriteMultiple(string $sql): MultiRewritePlan
    {
        $this->database->follow();
        $statements = $this->splitStatements($sql);
        if ($statements === []) {
            throw new UnsupportedSqlException($sql, 'Empty or unparseable');
        }
        $plans = [];
        foreach ($statements as $statement) {
            if ($this->database->pending()) {
                throw new UnsupportedSqlException($sql, 'USE followed by other statements in one multi-statement');
            }
            $plans[] = $this->statements->rewriteStatement($statement, $statement);
        }
        return new MultiRewritePlan($plans);
    }

    /**
     * {@inheritDoc}
     *
     * @visibility public
     * @example Split statements while preserving quoted semicolons
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->splitStatements("SELECT ';'; SELECT 2") // => ["SELECT ';'", 'SELECT 2']
     */
    public function splitStatements(string $sql): array
    {
        return $this->analyzer->split($sql);
    }

    /**
     * Commits the state a rewrite reserved, such as AUTO_INCREMENT values, after its plan has run, and moves the
     * AUTO_INCREMENT counter where MySQL's stands after the statement: past every key its rows hold, generated or
     * given, and past the keys it reserved but did not use ({@see MySqlAutoIncrementCounter}).
     *
     * @visibility public
     * @example Commit rewrite state after execution
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->rewrite('SELECT 1');
     *     $rewriter->commitRewriteState();
     *     $rewriter->rewrite('SELECT 2')->sql() // => 'SELECT 2'
     */
    public function commitRewriteState(GeneratedKeys $generated = new GeneratedKeys()): void
    {
        $next = (new MySqlAutoIncrementCounter())->after($generated);
        if ($generated->table !== null && $generated->column !== null && $next !== null) {
            $this->identities->observe($generated->table, $generated->column, $next - 1);
        }
        $this->identities->commitProjection($generated);
    }

    /**
     * Returns a SELECT that produces no result rows.
     *
     * @visibility public
     * @example Produce a SELECT with no rows
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->emptyResultSelect() // => 'SELECT 1 FROM DUAL WHERE FALSE'
     */
    public function emptyResultSelect(): string
    {
        return 'SELECT 1 FROM DUAL WHERE FALSE';
    }
    /**
     * Asks MySQL which CHECK constraint of a table the session's rows break first.
     *
     * MySQL evaluates the constraints of a table in the order of their names, ignoring case.
     *
     * {@inheritDoc}
     */
    public function checkQuery(string $tableName, array $checks): string
    {
        uksort($checks, static function (int $a, int $b) use ($checks): int {
            $order = strcasecmp($checks[$a]->name ?? '', $checks[$b]->name ?? '');

            return $order !== 0 ? $order : $a <=> $b;
        });

        return $this->rewrite((new FirstBrokenCheckSelect())->select((new MySqlIdentifierQuoter())->quote($tableName), $checks))->sql();
    }

    /**
     * MySQL does not describe the row it refuses, so there is nothing to ask.
     *
     * {@inheritDoc}
     */
    public function failingRowQuery(string $tableName, array $columns): ?string
    {
        return null;
    }

    /**
     * Refuses a statement as MySQL refuses a row breaking a CHECK constraint: error 3819 naming the constraint.
     *
     * {@inheritDoc}
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered, ?array $failingRow = null): SimulationException
    {
        $name = $check->name ?? $tableName;

        return new CheckViolationException($sql, $tableName, $name, sprintf("Check constraint '%s' is violated.", $name), 'HY000', 3819);
    }
    /**
     * Words a refusal as MySQL words the error it reports for the same statement, naming tables in the current
     * database.
     *
     * {@inheritDoc}
     *
     * @visibility public
     * @example Word a repeated key as MySQL error 1062
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $error = $rewriter->refusal(new \ZtdQuery\Exception\DuplicateKeyException('INSERT INTO t VALUES (1)', 't', 'PRIMARY', ['id' => 1]));
     *     $error?->driverErrorCode // => 1062
     *     $error?->message // => "Duplicate entry '1' for key 't.PRIMARY'"
     */
    public function refusal(SimulationException $refusal): ?DatabaseError
    {
        return (new MySqlErrors($this->registry, $this->analyzer->database()))->refusal($refusal);
    }

    /**
     * {@inheritDoc}
     *
     * ZTD makes MySQL fail no rewritten statement in its place, so no failure stands for a refusal.
     *
     * @visibility public
     * @example No MySQL error stands for a refusal
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $rewriter->raisedRefusal("Unknown column 'x' in 'field list'") // => null
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        return null;
    }

    /**
     * {@inheritDoc}
     *
     * MySQL reports the first key a statement generated, not the last, and 0 after a write that inserted nothing.
     *
     * @visibility public
     * @example Report the first key a multi-row insert generated
     *     $rewriter = new \ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry());
     *     $table = new \ZtdQuery\Schema\TableDefinition(['id'], [], ['id'], [], [], identityStrategies: ['id' => \ZtdQuery\Schema\Key\IdentityGenerationStrategy::Sequence]);
     *     $inserted = new \ZtdQuery\Shadow\Mutation\MutationImpact(new \ZtdQuery\Shadow\Mutation\Row\InsertMutation('t'), [], [], [['id' => 1], ['id' => 2]]);
     *     $rewriter->insertIdOf(1, $inserted, $table) // => '1'
     */
    public function insertIdOf(?int $generatedKey, MutationImpact $impact, ?TableDefinition $table): ?string
    {
        return (new MySqlInsertId())->of($generatedKey, $impact, $table);
    }
}
