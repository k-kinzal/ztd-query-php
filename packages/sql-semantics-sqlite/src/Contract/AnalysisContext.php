<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Contract;

use SqlSemantics\AnalysisContext as CoreContext;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\TableDeclaration;

/**
 * Immutable SQLite declaration context pairing a language profile with a schema catalog.
 *
 * @visibility public
 * @example Building an empty SQLite context
 *     (new \SqlSemantics\Platform\Sqlite\Semantics())->context()->catalog->defaultSchema // => 'main'
 */
final class AnalysisContext implements CoreContext
{
    /**
     * Creates an immutable SQLite analysis context.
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
