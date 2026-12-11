<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\ParameterKind;
use SqlSemantics\Binding\ParameterReference;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteTarget;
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
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class StatementAnalysisBuilder
{
    /**
     * Classified kind of the top-level SQL statement.
     */
    public StatementKind $statementKind = StatementKind::Admin;

    /**
     * Output row shape produced by SELECT or VALUES statements.
     */
    public ?RowShape $resultShape = null;

    /**
     * @var list<TableDeclaration>
     */
    public array $declarations = [];

    /**
     * @var list<CteDefinition>
     */
    public array $ctes = [];

    /**
     * @var list<TableReference>
     */
    public array $tables = [];

    /**
     * @var list<ColumnReference>
     */
    public array $columns = [];

    /**
     * @var list<WriteTarget>
     */
    public array $writes = [];

    /**
     * @var list<ParameterReference>
     */
    public array $parameters = [];

    /**
     * @var list<SchemaEffect>
     */
    public array $schemaEffects = [];

    /**
     * @var list<Diagnostic>
     */
    public array $diagnostics = [];

    private readonly Span $span;

    private int $nextPosition = 1;

    /**
     * Creates an statement analysis builder anchored to the statement root span.
     */
    public function __construct(?Span $span = null)
    {
        $this->span = $span ?? new Span(0, 0);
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
     * Records a MySQL parameter placeholder token (`?` or `:name`).
     */
    public function addParameter(string $raw, Span $span): void
    {
        $pos = $this->nextPosition++;
        if ($raw === '?') {
            $this->parameters[] = new ParameterReference($span, ParameterKind::Positional, $raw, $pos, null);

            return;
        }
        $name = $raw !== '' && $raw[0] === ':' ? substr($raw, 1) : $raw;
        $this->parameters[] = new ParameterReference($span, ParameterKind::Named, $raw, $pos, $name);
    }

    /**
     * Finalizes and returns the immutable `StatementAnalysis`.
     */
    public function build(): StatementAnalysis
    {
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
        );
    }
}
