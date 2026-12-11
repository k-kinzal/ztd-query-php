<?php

declare(strict_types=1);

namespace SqlSemantics;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\ParameterReference;
use SqlSemantics\Binding\QueryScope;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Clause\WriteClause;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;

/**
 * Immutable semantic analysis facts derived for a single SQL statement.
 *
 * Every binding, declaration, CTE, write target, parameter, and diagnostic is
 * anchored to byte spans in the original SQL text rather than a separate AST.
 *
 * @visibility public
 * @example Constructing an empty statement analysis
 *     (new \SqlSemantics\StatementAnalysis(\SqlSemantics\StatementKind::Select, new \SqlSemantics\Span(0, 8)))->kind->value // => 'select'
 */
final class StatementAnalysis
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
     * @param list<QueryScope> $scopes Lexical query scopes in traversal order
     * @param list<WithClause> $withClauses WITH clauses anchored to their source spans
     * @param list<WriteClause> $writeClauses Structured DML write clauses in source order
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
        public readonly array $scopes = [],
        public readonly array $withClauses = [],
        public readonly array $writeClauses = [],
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
