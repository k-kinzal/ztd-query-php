<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use function is_array;

use RuntimeException;
use SqlParser\Parser\Node;

/**
 * Maps `(node->name, node->ordinal)` pairs to exact PostgreSQL grammar production signatures.
 *
 * @visibility SqlSemantics\Platform\PostgreSql
 */
final class Productions
{
    /**
     * @var array<string, list<string>>
     */
    private readonly array $table;

    /**
     * Creates a production lookup table keyed by nonterminal name.
     *
     * @param array<string, list<string>> $table
     */
    public function __construct(array $table)
    {
        $this->table = $table;
    }

    /**
     * Loads the production table of a shipped grammar release from disk.
     *
     * @throws RuntimeException When the production table file does not return an array
     */
    public static function load(string $path): self
    {
        /** @var array<string, list<string>>|false $raw */
        $raw = require $path;
        if (!is_array($raw)) {
            throw new RuntimeException('Invalid production table at ' . $path);
        }

        return new self($raw);
    }

    /**
     * Returns the exact grammar production signature for a CST node.
     *
     * @throws RuntimeException When the node's nonterminal or ordinal is unknown
     */
    public function signature(Node $node): string
    {
        $rules = $this->table[$node->name] ?? null;
        if ($rules === null || !isset($rules[$node->ordinal])) {
            throw new RuntimeException('Unknown production ' . $node->name . '#' . $node->ordinal);
        }

        return $rules[$node->ordinal];
    }
}
