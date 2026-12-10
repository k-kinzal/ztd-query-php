<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Schema;

use SqlSemantics\Overlay\QualifiedName;

/**
 * An immutable snapshot of declared relations, search path, and name comparison rules.
 *
 * @visibility public
 * @example Resolving a table through the catalog
 *     $table = new \SqlSemantics\Overlay\Schema\TableDeclaration(new \SqlSemantics\Overlay\QualifiedName(null, 'users'), \SqlSemantics\Overlay\RelationKind::BaseTable, []);
 *     $catalog = new \SqlSemantics\Overlay\Schema\Catalog([$table], ['main'], true, true);
 *     $catalog->resolve(new \SqlSemantics\Overlay\QualifiedName(null, 'USERS'))->declaration === $table // => true
 */
final class Catalog
{
    /**
     * @param list<TableDeclaration> $tables Declared tables and views
     * @param list<string> $searchPath Ordered schemas searched for unqualified names
     * @param bool $caseInsensitive Whether identifier comparison ignores ASCII case
     * @param bool $complete Whether the table list enumerates every existing relation
     * @param string|null $defaultSchema Implicit schema for unqualified declarations
     */
    public function __construct(
        public readonly array $tables,
        public readonly array $searchPath,
        public readonly bool $caseInsensitive,
        public readonly bool $complete,
        public readonly ?string $defaultSchema = null,
    ) {
    }

    /**
     * Resolves a relation name against the declared tables and search path.
     *
     * @param QualifiedName $name Relation name to resolve.
     * @return CatalogLookup Structured resolution outcome.
     */
    public function resolve(QualifiedName $name): CatalogLookup
    {
        if ($name->schema !== null) {
            return CatalogReducer::outcome(
                CatalogReducer::matchInSchema($this->tables, $name->schema, $name->name, $this->defaultSchema, $this->caseInsensitive),
                $this->complete,
            );
        }
        foreach ($this->searchPath as $schema) {
            $matches = CatalogReducer::matchInSchema($this->tables, $schema, $name->name, $this->defaultSchema, $this->caseInsensitive);
            if ($matches !== []) {
                return CatalogReducer::outcome($matches, $this->complete);
            }
        }
        $unqualified = [];
        foreach ($this->tables as $table) {
            if ($table->name->schema === null && QualifiedName::equalPart($table->name->name, $name->name, $this->caseInsensitive)) {
                $unqualified[] = $table;
            }
        }

        return CatalogReducer::outcome($unqualified, $this->complete);
    }

    /**
     * Returns a new catalog with additional table declarations appended.
     *
     * @param TableDeclaration ...$tables Additional table declarations.
     * @return self Updated catalog snapshot.
     */
    public function with(TableDeclaration ...$tables): self
    {
        return new self(array_values([...$this->tables, ...$tables]), $this->searchPath, $this->caseInsensitive, $this->complete, $this->defaultSchema);
    }

    /**
     * Returns a new catalog reflecting the supplied DDL schema effects in order.
     *
     * @param SchemaEffect ...$effects Ordered DDL schema effects.
     * @return self Updated catalog snapshot.
     */
    public function apply(SchemaEffect ...$effects): self
    {
        $tables = $this->tables;
        foreach ($effects as $effect) {
            $tables = CatalogReducer::applyOne($tables, $effect, $this->defaultSchema, $this->caseInsensitive);
        }

        return new self($tables, $this->searchPath, $this->caseInsensitive, $this->complete, $this->defaultSchema);
    }
}
