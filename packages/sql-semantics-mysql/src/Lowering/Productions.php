<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use InvalidArgumentException;
use RuntimeException;
use SqlParser\Parser\Node;

/**
 * Shipped grammar production signatures for a single MySQL release.
 *
 * @visibility SqlSemantics\Platform\MySql
 */
final class Productions
{
    /**
     * @param list<string>                $signatures
     * @param array<string, list<string>> $table
     */
    public function __construct(
        public readonly array $signatures,
        private readonly array $table = [],
    ) {
    }

    /**
     * Loads a shipped production list from a PHP file under resources/productions/.
     *
     * @throws InvalidArgumentException When the production file cannot be loaded
     */
    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException('Unknown production table: ' . $path);
        }
        $data = require $path;
        if (!is_array($data)) {
            throw new InvalidArgumentException('Invalid production table: ' . $path);
        }
        $signatures = [];
        $table = [];
        foreach ($data as $nonterminal => $rules) {
            if (!is_string($nonterminal) || !is_array($rules)) {
                continue;
            }
            $list = [];
            foreach ($rules as $rule) {
                if (is_string($rule)) {
                    $signatures[] = $rule;
                    $list[] = $rule;
                }
            }
            $table[$nonterminal] = $list;
        }

        return new self($signatures, $table);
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
            throw new RuntimeException('Unknown MySQL production ' . $node->name . '#' . $node->ordinal);
        }

        return $rules[$node->ordinal];
    }
}
