<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite;

use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\CreateTableChecks;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\RemovedTables;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\ResultColumnOrigins;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionDatabase;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\MySqlLoadDataProjector;
use ZtdQuery\Platform\MySql\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowCtes;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowedStatement;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Shadow\MySqlMutationResolver;
use ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\ParameterMarkers;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\ProposalColumns;

/**
 * Builds the read projection and mutation plan for one MySQL statement.
 *
 * The statement is analyzed once, against the relations the session holds, and every step works from that
 * analysis: its kind, its diagnostics, the tables it reads and the spans of its clauses. Positional parameters are
 * carried through the rewrite as markers and bound again, in the order the statement binds them, at the end.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class StatementRewriter
{
    private const NO_ROWS = 'SELECT 1 FROM DUAL WHERE FALSE';

    /**
     * Binds the session state and the collaborators of the rewrite.
     */
    public function __construct(
        private MySqlStatementAnalyzer $analyzer,
        private MySqlQueryGuard $guard,
        private MySqlMutationResolver $mutationResolver,
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore,
        private ViewDefinitionSet $views,
        private ShadowIdentityAllocator $identities,
        private CastRenderer $castRenderer,
        private ?SessionDatabase $database = null,
    ) {
    }

    /**
     * Builds the read projection and mutation plan for one MySQL statement.
     *
     * @throws UnknownSchemaException When the statement names a table the session does not know.
     * @throws UnsupportedSqlException When the statement cannot be simulated.
     * @throws InvalidStatementException When ZTD refuses the statement as invalid against the session's relations.
     * @throws RemovedTableException When the statement reads or writes a table the session dropped.
     */
    public function rewriteStatement(string $stmtSql, string $originalSql): RewritePlan
    {
        $catalog = new SessionCatalog($this->analyzer, $this->registry, $this->shadowStore, $this->views);
        $context = $catalog->context();
        $statement = $this->analyzer->analyze($stmtSql, $context);
        $databases = $statement === null ? [] : $catalog->databasesOf($statement);
        if ($databases !== []) {
            $context = $catalog->context($databases);
            $statement = $this->analyzer->analyze($stmtSql, $context);
        }
        if ($statement === null) {
            throw new UnsupportedSqlException($originalSql, 'Cannot analyze', $this->analyzer->failure($stmtSql, $context));
        }
        if ($this->guard->loadsData($statement)) {
            return $this->rewriteStatement((new MySqlLoadDataProjector($this->registry, $this->analyzer->decoder()))->project($statement, $stmtSql), $originalSql);
        }
        $kind = $this->guard->kindOf($statement);
        $validator = new StatementValidator();
        if ($kind === null) {
            if ($catalog->knowsRelations()) {
                $validator->assertNoMissingTable($statement, $originalSql);
            }
            throw UnsupportedSqlException::notSimulated($originalSql);
        }
        if ($this->guard->runsAsWritten($statement)) {
            $this->database?->ranAsWritten($statement);
            return new RewritePlan($stmtSql, QueryKind::READ);
        }
        $this->database?->assertNoTableOfAnotherDatabase($statement, $originalSql);
        if ($kind === QueryKind::READ || $kind === QueryKind::WRITE_SIMULATED) {
            (new RemovedTables($this->registry, $this->shadowStore, $this->views, $this->analyzer->database()))->assertNoneNamed($statement, $originalSql);
        }
        if ($kind === QueryKind::READ) {
            if ($catalog->knowsRelations()) {
                $validator->assertKnownTables($statement, $originalSql);
            }
            return new RewritePlan($this->bound($this->read($statement), $statement), QueryKind::READ, resultColumns: (new ResultColumnOrigins($this->registry, $this->analyzer->database()))->of($statement));
        }
        if ($kind === QueryKind::DDL_SIMULATED) {
            return $this->ddl($statement, $validator, $context, $stmtSql, $originalSql);
        }
        $validator->assertInsertable($statement, $originalSql, $catalog->knowsRelations());
        $validator->assertDeleteTargets($statement, $originalSql);
        if ($catalog->knowsRelations()) {
            $validator->assertValid($statement, $originalSql);
        }
        return $this->write($statement, $stmtSql);
    }

    /**
     * Returns a read statement edited to read the shadow, its parameters not yet bound again.
     */
    public function read(Statement $statement): string
    {
        [$relations, $shadowed] = $this->shadowed($statement);
        return $shadowed->read((new ShadowCtes($relations, $this->analyzer, $this->castRenderer))->for($statement, $shadowed->declaredNames()));
    }

    /**
     * Builds the plan of a simulated INSERT, REPLACE, UPDATE, DELETE or TRUNCATE.
     *
     * @throws UnsupportedSqlException
     * @throws UnknownSchemaException
     * @throws InvalidStatementException
     */
    public function write(Statement $statement, string $sql): RewritePlan
    {
        $mutation = $this->mutationResolver->resolveStatement($statement, $sql);
        $clause = $statement->writeClauses()[0] ?? null;
        if ($clause === null) {
            return new RewritePlan(self::NO_ROWS, QueryKind::WRITE_SIMULATED, $mutation, affectedRowsMode: AffectedRowsMode::None);
        }
        [$relations, $shadowed, $source] = $this->shadowed($statement);
        $select = match (true) {
            $clause instanceof InsertClause => $this->insert($statement, $clause, $relations, $source, $sql),
            $clause instanceof UpdateClause => (new Projection\UpdateProjection($relations, $statement, $source, $this->castRenderer, $this->storage()))->of($clause, $sql),
            $clause instanceof DeleteClause => (new Projection\DeleteProjection($relations, $source, $statement))->of($clause),
            default => throw new UnsupportedSqlException($sql, 'Statement type not supported by transformer'),
        };
        $ctes = (new ShadowCtes($relations, $this->analyzer, $this->castRenderer))->for($statement, $shadowed->declaredNames());
        return new RewritePlan(
            $this->bound($shadowed->select($ctes, $select->ctes, $this->lenient($select->select, $statement)), $statement),
            QueryKind::WRITE_SIMULATED,
            $mutation,
            generatedKeys: $clause instanceof InsertClause ? $this->generatedKeys($relations, $clause) : new GeneratedKeys(),
            proposalColumns: $clause instanceof InsertClause ? $this->proposalColumns($statement, $relations, $clause) : new ProposalColumns(),
        );
    }

    /**
     * Returns the columns whose rows tell whether the INSERT or REPLACE leaves them to their default.
     */
    public function proposalColumns(Statement $statement, ShadowRelations $relations, InsertClause $insert): ProposalColumns
    {
        $table = $relations->name($insert->target->name->name) ?? $insert->target->name->name;

        return (new Projection\InsertProjection($relations, $this->identities, $this->castRenderer, new StatementTokens($statement)))->proposalColumns($table);
    }

    /**
     * Returns the AUTO_INCREMENT column an INSERT or REPLACE writes, whose rows carry whether their key was generated,
     * with how many rows the statement lists: those of `VALUES`, one for `SET` or `DEFAULT VALUES`, and none for the
     * rows of a query, which MySQL cannot count before it runs.
     */
    public function generatedKeys(ShadowRelations $relations, InsertClause $insert): GeneratedKeys
    {
        $table = $relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $column = (new Projection\AutoIncrementKeys($this->identities))->marked($relations, $table);
        $listed = match ($insert->sourceKind) {
            InsertSourceKind::Values => count($insert->valueRows),
            InsertSourceKind::Query => 0,
            InsertSourceKind::Assignments, InsertSourceKind::DefaultValues => 1,
        };

        return $column === null ? new GeneratedKeys() : new GeneratedKeys($table, $column, $listed);
    }

    /**
     * Answers whether a 0 given to an AUTO_INCREMENT column generates a key, which it does unless the session's
     * `sql_mode` has `NO_AUTO_VALUE_ON_ZERO`.
     */
    public function zeroGenerates(): bool
    {
        return !in_array('NO_AUTO_VALUE_ON_ZERO', array_map(static fn (string $mode): string => strtoupper(trim($mode, " \n\r\t\v\x00")), explode(',', $this->analyzer->sqlMode())), true);
    }

    /**
     * Returns when MySQL writes a NOT NULL column's implicit default in place of a NULL for the statement: by the
     * session's strict mode, whether the statement carries IGNORE, and whether it writes a single row of `VALUES`,
     * `SET` or `DEFAULT VALUES`.
     */
    public function implicitDefaults(Statement $statement, InsertClause $insert): ImplicitDefaults
    {
        $modes = array_map(static fn (string $mode): string => strtoupper(trim($mode, " \n\r\t\v\x00")), explode(',', $this->analyzer->sqlMode()));
        $singleRow = match ($insert->sourceKind) {
            InsertSourceKind::Values => count($insert->valueRows) === 1,
            InsertSourceKind::Query => false,
            InsertSourceKind::Assignments, InsertSourceKind::DefaultValues => true,
        };

        return new ImplicitDefaults(
            strict: array_intersect($modes, ['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES']) !== [],
            ignore: $this->mutationResolver->ignores($statement),
            singleRow: $singleRow,
        );
    }

    /**
     * Returns what stores a value a statement gives a column, reading names under the session's `sql_mode`.
     */
    public function storage(): ColumnStorage
    {
        return new ColumnStorage($this->castRenderer, $this->analyzer->parser());
    }

    /**
     * Returns the SELECT of a write, run without strict mode when the write carries `IGNORE`.
     *
     * Strict mode refuses a value that does not fit its column, but `IGNORE` turns that refusal into a warning, and
     * MySQL then stores the value as it does outside strict mode: clipped, cut or zeroed. The SELECT stores the
     * values it writes as MySQL does ({@see ColumnStorage::assign()}), so with `IGNORE` it runs under the session's
     * `sql_mode` without `STRICT_TRANS_TABLES` and `STRICT_ALL_TABLES`, set for that SELECT alone.
     */
    public function lenient(string $select, Statement $statement): string
    {
        $modes = array_values(array_filter(
            array_map(static fn (string $value): string => trim($value, " \n\r\t\v\x00"), explode(',', $this->analyzer->sqlMode())),
            static fn (string $mode): bool => $mode !== '',
        ));
        $lenient = array_values(array_filter($modes, static fn (string $mode): bool => !in_array(strtoupper($mode), ['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'], true)));
        if ($lenient === $modes || !$this->mutationResolver->ignores($statement) || preg_match('/^\s*SELECT\b/i', $select) !== 1) {
            return $select;
        }
        return (string) preg_replace('/^\s*SELECT\b/i', "SELECT /*+ SET_VAR(sql_mode = '" . implode(',', $lenient) . "') */", $select, 1);
    }

    /**
     * Builds the SELECT of an INSERT or REPLACE, with what ON DUPLICATE KEY UPDATE would change.
     *
     * @throws UnsupportedSqlException
     * @throws InvalidStatementException
     */
    public function insert(Statement $statement, InsertClause $insert, ShadowRelations $relations, SourceText $source, string $sql): WriteSelect
    {
        $this->identities->beginProjection();
        $tokens = new StatementTokens($statement);
        $select = (new Projection\InsertProjection($relations, $this->identities, $this->castRenderer, $tokens, $this->storage(), $this->zeroGenerates(), $this->implicitDefaults($statement, $insert)))->of($insert, $source, $sql);
        if ($insert->upsert === null) {
            return $select;
        }
        $table = $relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $relation = $relations->get($table);
        $keys = $relation === null || isset($relation['viewSql']) ? [] : array_values($relation['candidateKeys'] ?? []);
        return (new Projection\UpsertProjection($statement, $source, $tokens, $this->castRenderer, $this->storage()))->of(
            $select,
            $insert,
            $insert->upsert,
            $table,
            $relations->columns($table) ?? [],
            array_map('array_values', $keys),
            $relation === null || isset($relation['viewSql']) ? [] : $relation['columnTypes'],
            [...($this->generatedKeys($relations, $insert)->column === null ? [] : [GeneratedKeys::MARKER]), ...$this->proposalColumns($statement, $relations, $insert)->carried()],
        );
    }

    /**
     * Checks a simulated DDL statement as MySQL does, in MySQL's order, and plans its change of the schema.
     *
     * @throws UnsupportedSqlException When the change cannot be simulated.
     * @throws UnknownSchemaException When the statement names a table the session does not know.
     * @throws InvalidStatementException When MySQL refuses the statement.
     */
    public function ddl(Statement $statement, StatementValidator $validator, ?AnalysisContext $context, string $stmtSql, string $originalSql): RewritePlan
    {
        if ((new CreateTableChecks($this->analyzer->semantics()->profile()->grammar))->assertValid($statement, $validator->errors($statement), $this->registry, $originalSql, $this->queryColumns($statement, $context))) {
            $validator->assertValid($statement, $originalSql);
        }
        return $this->schemaChange($statement, $context, $stmtSql, $originalSql);
    }

    /**
     * Builds the plan of a simulated CREATE TABLE, DROP TABLE or ALTER TABLE.
     *
     * @throws UnsupportedSqlException
     * @throws UnknownSchemaException
     * @throws InvalidStatementException
     */
    public function schemaChange(Statement $statement, ?AnalysisContext $context, string $stmtSql, string $originalSql): RewritePlan
    {
        $mutation = $this->mutationResolver->resolveStatement($statement, $stmtSql, $context);
        $query = $statement->declarations()[0]->querySpan ?? null;
        if ($query !== null) {
            $select = $this->analyzer->analyze(SourceText::of($statement)->slice($query), $context);
            if ($select === null) {
                throw new UnsupportedSqlException($originalSql, 'Cannot analyze the query of CREATE TABLE ... AS SELECT');
            }
            return new RewritePlan($this->bound($this->read($select), $statement), QueryKind::DDL_SIMULATED, $mutation);
        }
        if (!$mutation instanceof AlterTableMutation) {
            return new RewritePlan(self::NO_ROWS, QueryKind::DDL_SIMULATED, $mutation, affectedRowsMode: AffectedRowsMode::None);
        }
        $select = $this->analyzer->analyze($mutation->resultSelect(), $context);
        if ($select === null) {
            throw new UnsupportedSqlException($originalSql, 'Unsupported ALTER TABLE operation');
        }
        return new RewritePlan($this->read($select), QueryKind::DDL_SIMULATED, $mutation, affectedRowsMode: AffectedRowsMode::None);
    }

    /**
     * Returns the names of the columns the query of `CREATE TABLE ... AS SELECT` returns, or null when the statement
     * has no query or the query cannot be analyzed.
     *
     * @return list<string>|null
     */
    public function queryColumns(Statement $statement, ?AnalysisContext $context): ?array
    {
        $query = $statement->declarations()[0]->querySpan ?? null;
        $shape = $query === null ? null : $this->analyzer->analyze(SourceText::of($statement)->slice($query), $context)?->shape();
        if ($shape === null || !$shape->complete) {
            return null;
        }
        $names = [];
        foreach ($shape->fields as $field) {
            if ($field->name === null) {
                return null;
            }
            $names[] = $field->name;
        }

        return $names;
    }

    /**
     * Returns the shadowed relations, and the statement with its source edited to read them.
     *
     * @return array{ShadowRelations, ShadowedStatement, SourceText}
     */
    public function shadowed(Statement $statement): array
    {
        $relations = new ShadowRelations((new Context\TableContextBuilder($this->registry, $this->shadowStore->getAll(), $this->views))->buildTableContext());
        $source = (new ShadowCtes($relations, $this->analyzer, $this->castRenderer))->edits()->apply($statement, SourceText::of($statement));
        return [$relations, new ShadowedStatement($statement, $source), $source];
    }

    /**
     * Returns rewritten SQL with the statement's positional parameters bound again in the order it binds them.
     *
     * @throws UnsupportedSqlException
     */
    public function bound(string $sql, Statement $statement): string
    {
        return (new ParameterMarkers($this->analyzer))->restore($sql, SourceText::of($statement)->positionalCount());
    }
}
