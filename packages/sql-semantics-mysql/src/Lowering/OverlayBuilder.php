<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\ParameterKind;
use SqlSemantics\Overlay\Binding\ParameterReference;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\WriteTarget;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Overlay;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\StatementKind;

use function substr;

/**
 * Mutable internal accumulator that assembles an immutable `Overlay` during CST traversal.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class OverlayBuilder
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
     * Creates an overlay builder anchored to the statement root span.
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
     * Finalizes and returns the immutable `Overlay`.
     */
    public function build(): Overlay
    {
        return new Overlay(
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
