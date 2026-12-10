<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\ParameterReference;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Binding\WriteTarget;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\TableDeclaration;

/**
 * Immutable CST-anchored semantic overlay derived for an analyzed SQL statement.
 *
 * Every binding, declaration, CTE, write target, parameter, and diagnostic is
 * anchored to byte spans in the original SQL text rather than a separate AST.
 *
 * @visibility public
 * @example Constructing an empty overlay for a statement
 *     (new \SqlSemantics\Overlay\Overlay(\SqlSemantics\Overlay\StatementKind::Select, new \SqlSemantics\Overlay\Span(0, 8)))->kind->value // => 'select'
 */
final class Overlay
{
    /**
     * @param list<TableDeclaration> $declarations Relation declarations introduced by DDL
     * @param list<SchemaEffect> $schemaEffects Declarative catalog effects of DDL statements
     * @param list<CteDefinition> $ctes Common Table Expressions defined in the statement
     * @param list<TableReference> $tableReferences All table references in source order
     * @param list<ColumnReference> $columnReferences All column references in source order
     * @param list<WriteTarget> $writeTargets DML mutation targets
     * @param list<ParameterReference> $parameters Bound parameter markers in source order
     * @param RowShape|null $shape Output row shape when the statement returns rows
     * @param list<Diagnostic> $diagnostics Static semantic diagnostics in derivation order
     */
    public function __construct(
        public readonly StatementKind $kind,
        public readonly Span $span,
        public readonly array $declarations = [],
        public readonly array $schemaEffects = [],
        public readonly array $ctes = [],
        public readonly array $tableReferences = [],
        public readonly array $columnReferences = [],
        public readonly array $writeTargets = [],
        public readonly array $parameters = [],
        public readonly ?RowShape $shape = null,
        public readonly array $diagnostics = [],
    ) {
    }

    /**
     * Reports whether any error-severity diagnostic was recorded.
     */
    public function hasErrors(): bool
    {
        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->severity === DiagnosticSeverity::Error) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns all table references whose span falls within the given span.
     *
     * @return list<TableReference>
     */
    public function tableReferencesIn(Span $span): array
    {
        $result = [];
        foreach ($this->tableReferences as $reference) {
            if ($span->contains($reference->span)) {
                $result[] = $reference;
            }
        }

        return $result;
    }

    /**
     * Returns all column references whose span falls within the given span.
     *
     * @return list<ColumnReference>
     */
    public function columnReferencesIn(Span $span): array
    {
        $result = [];
        foreach ($this->columnReferences as $reference) {
            if ($span->contains($reference->span)) {
                $result[] = $reference;
            }
        }

        return $result;
    }

    /**
     * Returns table references that do not resolve to a CTE or derived table.
     *
     * @return list<TableReference>
     */
    public function externalTableReferences(): array
    {
        $result = [];
        foreach ($this->tableReferences as $reference) {
            if ($reference->resolution !== TableResolutionKind::CommonTable
                && $reference->resolution !== TableResolutionKind::Derived
            ) {
                $result[] = $reference;
            }
        }

        return $result;
    }
}
