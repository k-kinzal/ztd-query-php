<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Overlay;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Query;

/**
 * A read-only analyzed PostgreSQL statement pairing the lossless CST with its semantic `Overlay`.
 *
 * @visibility public
 * @example Preserving source SQL on an analyzed operation
 *     (new \SqlSemantics\Platform\PostgreSql\Semantics())->analyze('SELECT 1 AS one')->toString() // => 'SELECT 1 AS one'
 */
final class Operation implements Query
{
    /**
     * Builds an immutable analyzed operation.
     */
    public function __construct(
        public readonly AnalysisContext $context,
        public readonly Node $tree,
        public readonly Overlay $overlay,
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
     * Returns the semantic overlay anchored to this statement's CST.
     */
    public function overlay(): Overlay
    {
        return $this->overlay;
    }

    /**
     * Returns the underlying lossless CST root node from `sql-parser`.
     */
    public function tree(): Node
    {
        return $this->tree;
    }

    /**
     * Returns the fixed PostgreSQL language profile used to analyze this statement.
     */
    public function profile(): LanguageProfile
    {
        return $this->context->profile;
    }

    /**
     * Returns table or view declarations introduced by this statement (e.g. `CREATE TABLE`, `CREATE VIEW`).
     *
     * @return list<TableDeclaration>
     */
    public function declarations(): array
    {
        $decls = [];
        foreach ($this->overlay->schemaEffects as $effect) {
            if ($effect->declaration !== null) {
                $decls[] = $effect->declaration;
            }
        }

        return $decls;
    }

    /**
     * Returns the ordered result columns produced by this statement, if any.
     *
     * @return list<Field>
     */
    public function fields(): array
    {
        return $this->overlay->shape !== null ? $this->overlay->shape->fields : [];
    }

    /**
     * Looks up the first result column matching `$name` under PostgreSQL's case-sensitive identifier rules.
     */
    public function field(string $name): ?Field
    {
        return $this->overlay->shape?->field($name, false);
    }
}
