<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Contract;

use SqlSemantics\AnalysisContext as CoreContext;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\TableDeclaration;

/**
 * Immutable PostgreSQL declaration context pairing a language profile with a schema catalog.
 *
 * @visibility public
 * @example Building an empty PostgreSQL context
 *     (new \SqlSemantics\Platform\PostgreSql\Semantics())->context()->catalog->defaultSchema // => 'public'
 */
final class AnalysisContext implements CoreContext
{
    /**
     * Creates an immutable PostgreSQL analysis context.
     */
    public function __construct(
        public readonly LanguageProfile $profile,
        public readonly Catalog $catalog,
    ) {
    }

    /**
     * Returns a copy with additional table or view declarations registered.
     */
    public function withTables(TableDeclaration ...$tables): self
    {
        return new self($this->profile, $this->catalog->with(...$tables));
    }

    /**
     * Returns a copy with schema effects applied to the underlying catalog.
     */
    public function applyEffects(SchemaEffect ...$effects): self
    {
        return new self($this->profile, $this->catalog->apply(...$effects));
    }
}
