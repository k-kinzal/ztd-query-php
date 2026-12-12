<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Span;

/**
 * A single column assignment (`col = expr` or `col = DEFAULT`) in an UPDATE, INSERT ... SET, UPSERT, or MERGE clause.
 *
 * @visibility public
 * @example Inspecting an assignment target column
 *     (new \SqlSemantics\Clause\Assignment('name', null, new \SqlSemantics\Span(17, 21), new \SqlSemantics\Span(24, 31), false, new \SqlSemantics\Span(17, 31)))->column // => 'name'
 */
final class Assignment
{
    /**
     * @param string  $column     Assigned column name.
     * @param ?string $qualifier  Optional table or alias qualifier on the left-hand side.
     * @param Span    $targetSpan Source span of the assigned column target.
     * @param Span    $valueSpan  Source span of the right-hand value expression.
     * @param bool    $isDefault  Whether the assigned value is the SQL DEFAULT keyword.
     * @param Span    $span       Source span of the complete assignment item.
     */
    public function __construct(
        public readonly string $column,
        public readonly ?string $qualifier,
        public readonly Span $targetSpan,
        public readonly Span $valueSpan,
        public readonly bool $isDefault = false,
        public readonly Span $span = new Span(0, 0),
    ) {
    }
}
