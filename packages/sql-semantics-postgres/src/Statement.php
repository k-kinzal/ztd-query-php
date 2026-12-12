<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql;

use SqlParser\Parser\Node;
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
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\Statement as StatementContract;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

/**
 * A read-only analyzed PostgreSQL statement pairing the lossless CST with its semantic bindings.
 *
 * @visibility public
 * @example Preserving source SQL on an analyzed statement
 *     (new \SqlSemantics\Platform\PostgreSql\Semantics())->analyze('SELECT 1 AS one')->toString() // => 'SELECT 1 AS one'
 */
final class Statement implements StatementContract
{
    /**
     * Builds an immutable analyzed PostgreSQL statement.
     */
    public function __construct(
        private readonly LanguageProfile $profile,
        private readonly Node $tree,
        private readonly StatementAnalysis $analysis,
    ) {
    }

    /**
     * Returns the exact source SQL from the lossless CST.
     */
    public function toString(): string
    {
        return $this->tree->toString();
    }

    /**
     * Returns the underlying lossless CST root node from `sql-parser`.
     */
    public function tree(): Node
    {
        return $this->tree;
    }

    /**
     * Returns the fixed PostgreSQL language profile describing this statement's dialect context.
     */
    public function profile(): LanguageProfile
    {
        return $this->profile;
    }

    /**
     * Returns the classified kind of the SQL statement.
     */
    public function kind(): StatementKind
    {
        return $this->analysis->kind;
    }

    /**
     * Returns the root source span of the statement.
     */
    public function span(): Span
    {
        return $this->analysis->span;
    }

    /**
     * Returns the output row shape when the statement produces rows.
     */
    public function shape(): ?RowShape
    {
        return $this->analysis->shape;
    }

    /**
     * Returns the ordered output columns produced by this statement, if any.
     *
     * @return list<Field>
     */
    public function fields(): array
    {
        return $this->analysis->shape !== null ? $this->analysis->shape->fields : [];
    }

    /**
     * Looks up the first output column matching `$name` under PostgreSQL's case-sensitive identifier rules.
     */
    public function field(string $name): ?Field
    {
        return $this->analysis->shape?->field($name, false);
    }

    /**
     * Returns table or view declarations introduced by this statement.
     *
     * @return list<TableDeclaration>
     */
    public function declarations(): array
    {
        $decls = [];
        foreach ($this->analysis->schemaEffects as $effect) {
            if ($effect->declaration !== null) {
                $decls[] = $effect->declaration;
            }
        }

        return $decls;
    }

    /**
     * Returns declarative catalog effects of DDL statements.
     *
     * @return list<SchemaEffect>
     */
    public function schemaEffects(): array
    {
        return $this->analysis->schemaEffects;
    }

    /**
     * Returns Common Table Expressions defined in the statement.
     *
     * @return list<CteDefinition>
     */
    public function ctes(): array
    {
        return $this->analysis->ctes;
    }

    /**
     * Returns all table references in source order.
     *
     * @return list<TableReference>
     */
    public function tableReferences(): array
    {
        return $this->analysis->tableReferences;
    }

    /**
     * Returns all column references in source order.
     *
     * @return list<ColumnReference>
     */
    public function columnReferences(): array
    {
        return $this->analysis->columnReferences;
    }

    /**
     * Returns DML mutation targets.
     *
     * @return list<WriteTarget>
     */
    public function writeTargets(): array
    {
        return $this->analysis->writeTargets;
    }

    /**
     * Returns parameter placeholders in source order.
     *
     * @return list<ParameterReference>
     */
    public function parameters(): array
    {
        return $this->analysis->parameters;
    }

    /**
     * Returns static semantic diagnostics in derivation order.
     *
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        return $this->analysis->diagnostics;
    }

    /**
     * Reports whether any error-severity diagnostic was recorded.
     */
    public function hasErrors(): bool
    {
        return $this->analysis->hasErrors();
    }

    /**
     * Returns all table references whose span falls within `$span`.
     *
     * @return list<TableReference>
     */
    public function tableReferencesIn(Span $span): array
    {
        return $this->analysis->tableReferencesIn($span);
    }

    /**
     * Returns all column references whose span falls within `$span`.
     *
     * @return list<ColumnReference>
     */
    public function columnReferencesIn(Span $span): array
    {
        return $this->analysis->columnReferencesIn($span);
    }

    /**
     * Returns lexical query scopes in traversal order (outer scopes before inner scopes).
     *
     * @return list<QueryScope>
     */
    public function scopes(): array
    {
        return $this->analysis->scopes;
    }

    /**
     * Returns WITH clauses anchored to source spans in traversal order.
     *
     * @return list<WithClause>
     */
    public function withClauses(): array
    {
        return $this->analysis->withClauses;
    }

    /**
     * Returns structured DML write clauses (INSERT, UPDATE, DELETE, MERGE) in source order.
     *
     * @return list<WriteClause>
     */
    public function writeClauses(): array
    {
        return $this->analysis->writeClauses;
    }

    /**
     * Returns table references that do not resolve to a CTE or derived table.
     *
     * @return list<TableReference>
     */
    public function externalTableReferences(): array
    {
        return $this->analysis->externalTableReferences();
    }
}
