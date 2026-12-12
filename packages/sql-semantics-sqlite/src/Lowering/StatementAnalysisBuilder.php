<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use function count;
use function ctype_digit;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\ParameterKind;
use SqlSemantics\Binding\ParameterReference;
use SqlSemantics\Binding\QueryScope;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Clause\WriteClause;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

use function substr;

/**
 * Mutable internal accumulator that assembles an immutable `StatementAnalysis` during CST traversal.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class StatementAnalysisBuilder
{
    /**
     * Statement classification derived from the parsed CST.
     */
    public StatementKind $statementKind = StatementKind::Admin;

    /**
     * Output result shape of the statement (for SELECT or DML RETURNING), or null when none.
     */
    public ?RowShape $resultShape = null;

    /**
     * Table and view declarations introduced by this statement.
     *
     * @var list<TableDeclaration>
     */
    public array $declarations = [];

    /**
     * CTE definitions introduced in this statement.
     *
     * @var list<CteDefinition>
     */
    public array $ctes = [];

    /**
     * Table and view references bound during analysis.
     *
     * @var list<TableReference>
     */
    public array $tables = [];

    /**
     * Column references bound during analysis.
     *
     * @var list<ColumnReference>
     */
    public array $columns = [];

    /**
     * DML write targets bound during analysis.
     *
     * @var list<WriteTarget>
     */
    public array $writes = [];

    /**
     * Parameter placeholder references discovered in the CST.
     *
     * @var list<ParameterReference>
     */
    public array $parameters = [];

    /**
     * DDL schema effects emitted by this statement.
     *
     * @var list<SchemaEffect>
     */
    public array $schemaEffects = [];

    /**
     * Semantic diagnostics collected during analysis.
     *
     * @var list<Diagnostic>
     */
    public array $diagnostics = [];

    /**
     * Indexes into `$diagnostics` of the errors that stand whichever CTEs the statement reads.
     *
     * @var array<int, true>
     */
    public array $unconditional = [];

    /**
     * Hierarchical query scopes recorded during analysis.
     *
     * @var list<QueryScope>
     */
    public array $scopes = [];

    /**
     * `WITH` clauses recorded during analysis.
     *
     * @var list<WithClause>
     */
    public array $withClauses = [];

    /**
     * Structured DML write clauses recorded during analysis.
     *
     * @var list<WriteClause>
     */
    public array $writeClauses = [];

    private readonly Span $span;

    private int $nextPosition = 1;

    private int $nextScopeId = 1;

    /**
     * Creates an statement analysis builder anchored to the statement root span.
     */
    public function __construct(?Span $span = null)
    {
        $this->span = $span ?? new Span(0, 0);
    }

    /**
     * Allocates and records a new lexical `QueryScope`, returning its assigned identifier.
     */
    public function openScope(?int $parentId, QueryScopeKind $kind, Span $span, ?string $label = null): int
    {
        $id = $this->nextScopeId++;
        $this->scopes[] = new QueryScope($id, $parentId, $kind, $span, $label);

        return $id;
    }

    /**
     * Records a `WITH` clause header and its definitions.
     */
    public function addWithClause(WithClause $withClause): void
    {
        $this->withClauses[] = $withClause;
    }

    /**
     * Records a structured DML write clause.
     */
    public function addWriteClause(WriteClause $writeClause): void
    {
        $this->writeClauses[] = $writeClause;
    }

    /**
     * Records a CTE definition.
     */
    public function addCte(CteDefinition $cte): void
    {
        $this->ctes[] = $cte;
    }

    /**
     * Records a table or view reference.
     */
    public function addTable(TableReference $table): void
    {
        $this->tables[] = $table;
    }

    /**
     * Records a column reference.
     */
    public function addColumn(ColumnReference $column): void
    {
        $this->columns[] = $column;
    }

    /**
     * Records a DML write target.
     */
    public function addWrite(WriteTarget $write): void
    {
        $this->writes[] = $write;
    }

    /**
     * Records a schema effect (CREATE/ALTER/DROP) and any accompanying declaration.
     */
    public function addSchemaEffect(SchemaEffect $effect): void
    {
        $this->schemaEffects[] = $effect;
        if ($effect->declaration !== null) {
            $this->declarations[] = $effect->declaration;
        }
    }

    /**
     * Records an error diagnostic anchored to a source span.
     */
    public function addError(DiagnosticCode $code, string $message, Span $span): void
    {
        $this->diagnostics[] = new Diagnostic($code, $message, $span, DiagnosticSeverity::Error);
    }

    /**
     * Records an error in the scope a `WITH` clause defines, which stands whichever CTEs the statement reads.
     *
     * A `WITH` clause maps each name to one relation. Two CTEs named alike leave that mapping undefined, so no name
     * in the clause's scope can be resolved, even in `WITH c AS (SELECT 1), c AS (SELECT 2) SELECT 3`, which reads
     * neither of them.
     */
    public function addUnconditionalError(DiagnosticCode $code, string $message, Span $span): void
    {
        $this->unconditional[count($this->diagnostics)] = true;
        $this->addError($code, $message, $span);
    }

    /**
     * Records a SQLite parameter placeholder token (`?`, `?NNN`, `:name`, `@name`, `$name`).
     */
    public function addParameter(string $raw, Span $span): void
    {
        if ($raw === '?') {
            $pos = $this->nextPosition++;
            $this->parameters[] = new ParameterReference($span, ParameterKind::Positional, $raw, $pos, null);

            return;
        }
        if ($raw[0] === '?' && ctype_digit(substr($raw, 1))) {
            $pos = (int) substr($raw, 1);
            if ($pos >= $this->nextPosition) {
                $this->nextPosition = $pos + 1;
            }
            $this->parameters[] = new ParameterReference($span, ParameterKind::Numbered, $raw, $pos, null);

            return;
        }
        $pos = $this->nextPosition++;
        $this->parameters[] = new ParameterReference($span, ParameterKind::Named, $raw, $pos, substr($raw, 1));
    }

    /**
     * Downgrades to warnings the diagnostics recorded inside CTEs the statement never reads.
     *
     * SQLite resolves a CTE only when the statement reads it, directly or through another CTE it reads, so an
     * error inside an unread CTE does not reject the statement: `WITH c AS (SELECT nosuch FROM nosuch) SELECT 1`
     * runs. The diagnostics stay, as warnings.
     */
    public function downgradeUnreadCteDiagnostics(): void
    {
        $read = [];
        do {
            $changed = false;
            foreach ($this->tables as $table) {
                if ($table->cte !== null && !isset($read[$table->cte->span->start]) && !$this->insideUnreadCte($table->span, $read)) {
                    $read[$table->cte->span->start] = true;
                    $changed = true;
                }
            }
        } while ($changed);
        foreach ($this->diagnostics as $index => $diagnostic) {
            if (isset($this->unconditional[$index])) {
                continue;
            }
            if ($diagnostic->severity === DiagnosticSeverity::Error && $diagnostic->span !== null && $this->insideUnreadCte($diagnostic->span, $read)) {
                $this->diagnostics[$index] = new Diagnostic($diagnostic->code, $diagnostic->message, $diagnostic->span, DiagnosticSeverity::Warning);
            }
        }
    }

    /**
     * Answers whether a span lies inside a CTE that is not among the CTEs read so far.
     *
     * @param array<int, true> $read Start offsets of the CTEs found to be read
     */
    public function insideUnreadCte(Span $span, array $read): bool
    {
        foreach ($this->ctes as $cte) {
            if (!isset($read[$cte->span->start]) && $cte->span->contains($span)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Finalizes and returns the immutable `StatementAnalysis`.
     */
    public function build(): StatementAnalysis
    {
        $this->downgradeUnreadCteDiagnostics();

        return new StatementAnalysis(
            $this->statementKind,
            $this->span,
            $this->declarations,
            $this->schemaEffects,
            $this->ctes,
            $this->tables,
            $this->columns,
            $this->writes,
            $this->parameters,
            $this->resultShape,
            $this->diagnostics,
            $this->scopes,
            $this->withClauses,
            $this->writeClauses,
        );
    }
}
