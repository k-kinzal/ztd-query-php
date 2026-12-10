<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\Span;

/**
 * A parameter placeholder (`?`, `?1`, `$1`, `:name`, `@name`) anchored to its source span.
 *
 * @visibility public
 * @example Reading a numbered parameter position
 *     (new \SqlSemantics\Overlay\Binding\ParameterReference(new \SqlSemantics\Overlay\Span(10, 12), \SqlSemantics\Overlay\Binding\ParameterKind::Numbered, '$1', 1, null))->position // => 1
 */
final class ParameterReference
{
    /**
     * Construct a bound parameter reference.
     *
     * @param Span          $span     Byte range of the parameter token in SQL.
     * @param ParameterKind $kind     Placeholder syntax family.
     * @param string        $raw      Exact raw placeholder text from SQL.
     * @param ?int          $position 1-based ordinal position when positional or numbered.
     * @param ?string       $name     Parameter name when named.
     */
    public function __construct(
        public readonly Span $span,
        public readonly ParameterKind $kind,
        public readonly string $raw,
        public readonly ?int $position = null,
        public readonly ?string $name = null,
    ) {
    }
}
