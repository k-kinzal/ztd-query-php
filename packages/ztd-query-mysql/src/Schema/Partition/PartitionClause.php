<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema\Partition;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\Partition\TablePartitioning;

/**
 * Reads which rows each partition of a CREATE TABLE holds.
 *
 * RANGE and LIST partitions over one expression, or over one column with COLUMNS, are read as a predicate per
 * partition: a RANGE partition holds the rows from the bound of the partition before it up to its own, the first
 * one also NULL, and a LIST partition the rows whose value it lists. Any other partitioning is read as partitions
 * whose rows are not known, so that selecting one is refused.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class PartitionClause
{
    private TokenDecoder $decoder;

    /**
     * Reads partition names with the given decoder.
     */
    public function __construct(?TokenDecoder $decoder = null)
    {
        $this->decoder = $decoder ?? new TokenDecoder();
    }

    /**
     * Returns the partitioning a CREATE TABLE declares, or null when it declares none.
     */
    public function of(Statement $statement): ?TablePartitioning
    {
        $clause = $statement->tree()->find('partition_clause')[0] ?? null;
        if ($clause === null) {
            return null;
        }
        $type = $clause->find('part_type_def')[0] ?? null;
        $expression = $type === null ? null : $this->expression($type, $statement->toString());
        if ($type === null || $expression === null) {
            return new TablePartitioning([]);
        }
        $definitions = $clause->find('part_definition');
        return new TablePartitioning(match ($type->tokens()[0]->name ?? '') {
            'RANGE_SYM' => $this->range($expression, $definitions, $statement->toString()),
            'LIST_SYM' => $this->list($expression, $definitions, $statement->toString()),
            default => [],
        });
    }

    /**
     * Returns the expression a RANGE or LIST partitioning is over, parenthesized, or null when it is over several.
     */
    public function expression(Node $type, string $sql): ?string
    {
        $children = StatementTokens::children($type);
        $open = null;
        $close = null;
        foreach ($children as $index => $child) {
            if ($child instanceof Token && $child->name === '(') {
                $open ??= $index;
            }
            if ($child instanceof Token && $child->name === ')') {
                $close = $index;
            }
        }
        $inner = $open !== null && $close === $open + 2 ? $children[$open + 1] : null;
        if (!$inner instanceof Node || ($inner->name === 'name_list' && count($inner->find('ident')) !== 1)) {
            return null;
        }
        return '(' . StatementTokens::span($inner)->slice($sql) . ')';
    }

    /**
     * Returns the predicates of RANGE partitions.
     *
     * @param list<Node> $definitions
     * @return array<string, string>
     */
    public function range(string $expression, array $definitions, string $sql): array
    {
        $predicates = [];
        $lower = null;
        foreach ($definitions as $definition) {
            $bound = $definition->find('part_func_max')[0] ?? null;
            if ($bound === null) {
                return [];
            }
            $maximum = ($bound->tokens()[0]->name ?? '') === 'MAX_VALUE_SYM';
            $values = $bound->find('part_value_item');
            if (!$maximum && count($values) !== 1) {
                return [];
            }
            $upper = $maximum ? null : StatementTokens::span($values[0])->slice($sql);
            $predicates[$this->name($definition)] = match (true) {
                $lower === null && $upper === null => 'TRUE',
                $lower === null => "$expression IS NULL OR $expression < $upper",
                $upper === null => "$expression >= $lower",
                default => "$expression >= $lower AND $expression < $upper",
            };
            $lower = $upper;
        }
        return $predicates;
    }

    /**
     * Returns the predicates of LIST partitions.
     *
     * @param list<Node> $definitions
     * @return array<string, string>
     */
    public function list(string $expression, array $definitions, string $sql): array
    {
        $predicates = [];
        foreach ($definitions as $definition) {
            $values = [];
            $null = false;
            foreach ($definition->find('part_value_item') as $value) {
                $tokens = $value->tokens();
                if (count($tokens) === 1 && $tokens[0]->name === 'NULL_SYM') {
                    $null = true;
                    continue;
                }
                $values[] = StatementTokens::span($value)->slice($sql);
            }
            $predicate = $values === [] ? '' : $expression . ' IN (' . implode(', ', $values) . ')';
            if ($null) {
                $predicate = $predicate === '' ? "$expression IS NULL" : "($predicate OR $expression IS NULL)";
            }
            if ($predicate === '') {
                return [];
            }
            $predicates[$this->name($definition)] = $predicate;
        }
        return $predicates;
    }

    /**
     * Returns the name of a partition.
     */
    public function name(Node $definition): string
    {
        $token = ($definition->find('ident')[0] ?? null)?->lastToken();
        return $token === null ? '' : $this->decoder->name($token);
    }
}
