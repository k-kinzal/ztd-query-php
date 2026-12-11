<?php

declare(strict_types=1);

namespace SqlSemantics;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\ParameterReference;
use SqlSemantics\Binding\QueryScope;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Clause\WriteClause;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;

/**
 * A read-only analyzed SQL statement pairing lossless source text with its semantic bindings.
 *
 * @visibility public
 * @example Reading the source SQL and statement kind from any analyzed statement
 *     $describe = static fn (\SqlSemantics\Statement $statement): array => [$statement->toString(), $statement->kind()->value];
 *     is_callable($describe) // => true
 */
interface Statement
{
    /**
     * Returns the exact source SQL preserved byte-for-byte from the CST.
     */
    public function toString(): string;

    /**
     * Returns the classified kind of the SQL statement.
     */
    public function kind(): StatementKind;

    /**
     * Returns the root source span of the statement.
     */
    public function span(): Span;

    /**
     * Returns the output row shape when the statement produces rows.
     */
    public function shape(): ?RowShape;

    /**
     * Returns the ordered output columns produced by this statement.
     *
     * @return list<Field>
     */
    public function fields(): array;

    /**
     * Looks up the first output column matching `$name` under the dialect's identifier rules.
     */
    public function field(string $name): ?Field;

    /**
     * Returns table or view declarations introduced by this statement.
     *
     * @return list<TableDeclaration>
     */
    public function declarations(): array;

    /**
     * Returns declarative catalog effects of DDL statements.
     *
     * @return list<SchemaEffect>
     */
    public function schemaEffects(): array;

    /**
     * Returns Common Table Expressions defined in the statement.
     *
     * @return list<CteDefinition>
     */
    public function ctes(): array;

    /**
     * Returns all table references in source order.
     *
     * @return list<TableReference>
     */
    public function tableReferences(): array;

    /**
     * Returns all column references in source order.
     *
     * @return list<ColumnReference>
     */
    public function columnReferences(): array;

    /**
     * Returns DML mutation targets.
     *
     * @return list<WriteTarget>
     */
    public function writeTargets(): array;

    /**
     * Returns parameter placeholders in source order.
     *
     * @return list<ParameterReference>
     */
    public function parameters(): array;

    /**
     * Returns static semantic diagnostics in derivation order.
     *
     * @return list<Diagnostic>
     */
    public function diagnostics(): array;

    /**
     * Reports whether any error-severity diagnostic was recorded.
     */
    public function hasErrors(): bool;

    /**
     * Returns all table references whose span falls within `$span`.
     *
     * @return list<TableReference>
     */
    public function tableReferencesIn(Span $span): array;

    /**
     * Returns all column references whose span falls within `$span`.
     *
     * @return list<ColumnReference>
     */
    public function columnReferencesIn(Span $span): array;

    /**
     * Returns table references that do not resolve to a CTE or derived table.
     *
     * @return list<TableReference>
     */
    public function externalTableReferences(): array;

    /**
     * Returns lexical query scopes in traversal order.
     *
     * @return list<QueryScope>
     */
    public function scopes(): array;

    /**
     * Returns WITH clauses anchored to their source spans.
     *
     * @return list<WithClause>
     */
    public function withClauses(): array;

    /**
     * Returns structured DML write clauses in source order.
     *
     * @return list<WriteClause>
     */
    public function writeClauses(): array;
}
