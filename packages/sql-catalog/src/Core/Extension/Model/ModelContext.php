<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Extension\Model;

use Deriver\Deriver\Evaluator\Declaration\DeclarationLookup;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use SqlCatalog\Core\Php\ProgramIndex;

/**
 * What an extension can read when it builds its models for one analysis.
 *
 * @visibility public
 */
final class ModelContext
{
    /**
     * @param ProgramIndex $index The declarations of the analyzed source
     * @param DeclarationLookup $declarations The same declarations as the deriver captured them
     * @param list<Observation> $calls Every call written in the analyzed source
     * @param string|null $dialect The SQL grammar selected for framework builders
     */
    public function __construct(
        public readonly ProgramIndex $index,
        public readonly DeclarationLookup $declarations,
        public readonly array $calls = [],
        public readonly ?string $dialect = null,
    ) {
    }
}
