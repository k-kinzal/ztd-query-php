<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow;

use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\StatementKind;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Resolves the ShadowMutation of an analyzed MySQL statement.
 */
final class MySqlMutationResolver
{
    private CastRenderer $castRenderer;

    /**
     * Binds the shadow store, the registry and the analyzer.
     */
    public function __construct(
        private ShadowStore $shadowStore,
        private TableDefinitionRegistry $registry,
        private MySqlStatementAnalyzer $analyzer = new MySqlStatementAnalyzer(),
        ?CastRenderer $castRenderer = null,
    ) {
        $this->castRenderer = $castRenderer ?? new MySqlCastRenderer();
    }

    /**
     * Resolves the mutation of an analyzed write or schema change, or returns null for any other statement.
     *
     * ALTER TABLE is applied to the context the statement was analyzed in.
     *
     * @throws UnknownSchemaException When the statement targets a table the session does not know.
     * @throws UnsupportedSqlException When the statement cannot be simulated.
     * @throws InvalidStatementException When the statement would leave a table without a column.
     */
    public function resolveStatement(Statement $statement, string $sql, ?AnalysisContext $context = null): ?ShadowMutation
    {
        $write = $statement->writeClauses()[0] ?? null;
        $effect = $statement->schemaEffects()[0] ?? null;
        $rows = new Resolution\RowMutationResolver($this->registry, $this->shadowStore);
        $tables = new Resolution\TableMutationResolver($this->registry, $this->analyzer, $this->castRenderer);
        return match (true) {
            $write instanceof InsertClause => (new Resolution\InsertMutationResolver($this->registry))->resolveInsert($statement, $write, $sql),
            $write instanceof UpdateClause => $rows->resolveUpdate($write->targets, $sql),
            $write instanceof DeleteClause => $rows->resolveDelete($write->targets, $sql),
            $statement->tree()->find('truncate_stmt') !== [] => $tables->resolveTruncate($statement, $sql),
            $effect === null => null,
            $statement->kind() === StatementKind::CreateTable => $tables->resolveCreateTable($statement, $effect, $sql),
            $statement->kind() === StatementKind::DropTable => $tables->resolveDropTable($statement->schemaEffects(), $sql),
            $statement->kind() === StatementKind::AlterTable => $tables->resolveAlterTable($statement, $effect, $context ?? $this->analyzer->semantics()->context([]), $sql),
            default => null,
        };
    }
}
