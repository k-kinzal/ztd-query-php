<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Extension\Model;

use Deriver\Deriver\Evaluator\Declaration\DeclarationLookup;
use SqlCatalog\Core\Php\ProgramIndex;

/**
 * What an extension can read when it builds its models for one analysis.
 *
 * @visibility public
 *
 * @example A context for one source file
 *     $sources = new \Deriver\Deriver\Sources\Sources([new \Deriver\Deriver\Sources\Source('a.php', '<?php class A {}')]);
 *     $model = new \SqlCatalog\Core\Extension\Model\ModelContext(new \SqlCatalog\Core\Php\ProgramIndex(), \Deriver\Deriver::prepare($sources)->declarations());
 *     $model->declarations->class('A')?->name // => 'A'
 */
final class ModelContext
{
    /**
     * @param ProgramIndex $index The declarations of the analyzed source
     * @param DeclarationLookup $declarations The same declarations as the deriver captured them
     * @param string|null $dialect The SQL grammar selected for framework builders
     */
    public function __construct(
        public readonly ProgramIndex $index,
        public readonly DeclarationLookup $declarations,
        public readonly ?string $dialect = null,
    ) {
    }
}
