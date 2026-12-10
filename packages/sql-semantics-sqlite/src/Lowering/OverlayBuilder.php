<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use function ctype_digit;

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
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class OverlayBuilder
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
