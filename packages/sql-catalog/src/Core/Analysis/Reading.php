<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use SqlCatalog\Core\Evaluation\Domain;

/**
 * One statement read from a record: its text, and the values sent with it.
 *
 * @visibility public
 *
 * @example A statement sent without values
 *     $reading = new \SqlCatalog\Core\Analysis\Reading('pdo.query', \SqlCatalog\Core\Evaluation\Domain::literal('SELECT 1'), null);
 *     $reading->sql->soleLiteral()?->value // => 'SELECT 1'
 */
final class Reading
{
    /**
     * @param string $sink The sink the record names
     * @param Domain $sql The statement text, one alternative per pattern
     * @param BindingSet|null $bindings The values sent with it, or null when none are
     * @param string $style How the text writes its placeholders
     * @param array{string, int, int}|null $at Where the statement was prepared, when it was: the file, byte offset and line
     * @param bool $truncated Whether a model had to cut its alternatives short
     * @param bool $combined Whether a model combined alternatives without knowing which go together
     */
    public function __construct(
        public readonly string $sink,
        public readonly Domain $sql,
        public readonly ?BindingSet $bindings,
        public readonly string $style = StatementRecord::STYLE_SQL,
        public readonly ?array $at = null,
        public readonly bool $truncated = false,
        public readonly bool $combined = false,
    ) {
    }
}
