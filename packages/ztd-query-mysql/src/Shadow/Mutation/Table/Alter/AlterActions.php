<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\TableDefinition;

/**
 * Decides which actions of an ALTER TABLE ZTD simulates.
 *
 * ZTD keeps a table's columns, keys and rows, so it simulates the actions that change them: adding, changing,
 * modifying, renaming and dropping columns; adding and dropping primary, unique and foreign keys and checks;
 * setting and dropping defaults; and renaming the table. `ALGORITHM`, `LOCK` and `WITH VALIDATION` change how the
 * server performs the change, not its result, and are accepted. Every other action, such as adding a plain,
 * FULLTEXT or SPATIAL index, changing a table option or partitioning, is refused: ZTD does not keep what it
 * changes, and accepting it would claim a change nothing simulates.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class AlterActions
{
    /**
     * Reads index names with the given decoder.
     */
    public function __construct(private TokenDecoder $decoder)
    {
    }

    /**
     * Refuses an ALTER TABLE with an action ZTD does not simulate.
     *
     * @throws UnsupportedSqlException
     */
    public function assertSupported(Statement $statement, ?TableDefinition $definition, string $sql): void
    {
        $tree = $statement->tree();
        foreach (['standalone_alter_table_action', 'create_table_option', 'partition_clause', 'alter_table_partition_options'] as $refused) {
            if ($tree->find($refused) !== []) {
                throw $this->unsupported($sql);
            }
        }
        foreach ($tree->find('alter_list_item') as $item) {
            if (!$this->supports(StatementTokens::children($item), $definition)) {
                throw $this->unsupported($sql);
            }
        }
    }

    /**
     * Answers whether ZTD simulates one action, given as the parts of its syntax.
     *
     * @param list<Node|Token> $parts
     */
    public function supports(array $parts, ?TableDefinition $definition): bool
    {
        $second = $parts[1] ?? null;
        return match ($parts[0]->name ?? '') {
            'ADD' => $this->addsKeysOnly($parts),
            'CHANGE', 'MODIFY_SYM' => true,
            'DROP' => $second instanceof Node && $second->name === 'key_or_index'
                ? $this->namesUniqueKey($parts[2] ?? null, $definition)
                : in_array($second->name ?? '', ['opt_column', 'ident', 'PRIMARY_SYM', 'FOREIGN', 'CHECK_SYM', 'CONSTRAINT'], true),
            'ALTER' => in_array($second->name ?? '', ['opt_column', 'ident'], true) && in_array('DEFAULT_SYM', self::names($parts), true),
            'RENAME' => in_array($second->name ?? '', ['COLUMN_SYM', 'opt_to', 'table_ident'], true),
            default => false,
        };
    }

    /**
     * Answers whether every key an ADD declares is a primary, unique or foreign key or a check.
     *
     * @param list<Node|Token> $parts
     */
    public function addsKeysOnly(array $parts): bool
    {
        foreach ($parts as $part) {
            if (!$part instanceof Node) {
                continue;
            }
            $constraints = $part->name === 'table_constraint_def' ? [$part] : $part->find('table_constraint_def');
            foreach ($constraints as $constraint) {
                $names = self::names(StatementTokens::children($constraint));
                if (array_intersect($names, ['constraint_key_type', 'FOREIGN', 'check_constraint']) === []) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Answers whether an index name is the name of a unique key of the table.
     */
    public function namesUniqueKey(Node|Token|null $name, ?TableDefinition $definition): bool
    {
        $token = $name instanceof Node ? $name->lastToken() : $name;
        if ($token === null || $definition === null) {
            return false;
        }
        $index = $this->decoder->name($token);
        foreach (array_keys($definition->uniqueConstraints) as $constraint) {
            if (strcasecmp($constraint, $index) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the grammar names of syntax parts.
     *
     * @param list<Node|Token> $parts
     * @return list<string>
     */
    public static function names(array $parts): array
    {
        return array_map(static fn (Node|Token $part): string => $part->name, $parts);
    }

    /**
     * Returns the refusal of an action ZTD does not simulate.
     */
    public function unsupported(string $sql): UnsupportedSqlException
    {
        return new UnsupportedSqlException($sql, 'Unsupported ALTER TABLE operation');
    }
}
