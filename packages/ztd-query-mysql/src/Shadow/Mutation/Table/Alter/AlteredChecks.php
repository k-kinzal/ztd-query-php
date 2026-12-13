<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter;

use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Schema\CheckConstraint;

/**
 * Follows the CHECK constraints of a table through an ALTER TABLE that drops or renames columns, as MySQL does.
 */
final class AlteredChecks
{
    /**
     * Binds the reader of the columns a condition names.
     */
    public function __construct(private readonly CheckConstraints $checks = new CheckConstraints())
    {
    }

    /**
     * Returns the constraints an ALTER TABLE leaves, as MySQL leaves them when it drops or renames columns.
     *
     * A constraint whose only column is dropped is dropped with it. A column any other constraint names can be
     * neither dropped nor renamed, and the statement is refused with MySQL's error 3959.
     *
     * @param list<CheckConstraint> $checks The constraints the altered table declares
     * @param list<string> $columns The columns of the table before the statement
     * @param list<string> $dropped The columns the statement drops
     * @param array<string, string> $renamed The columns the statement renames, old name to new
     * @return list<CheckConstraint>
     *
     * @throws InvalidStatementException When a constraint names a column the statement drops or renames
     */
    public function afterColumnChanges(array $checks, array $columns, array $dropped, array $renamed, string $sql): array
    {
        $known = array_change_key_case(array_fill_keys($columns, true));
        $droppedKeys = array_change_key_case(array_fill_keys($dropped, true));
        $renamedKeys = [];
        foreach ($renamed as $old => $new) {
            if (strcasecmp($old, $new) !== 0) {
                $renamedKeys[strtolower($old)] = true;
            }
        }
        $kept = [];
        foreach ($checks as $check) {
            $named = array_values(array_filter($this->checks->columns($check->expression), static fn (string $column): bool => isset($known[strtolower($column)])));
            $blocking = array_values(array_filter($named, static fn (string $column): bool => isset($renamedKeys[strtolower($column)]) || (isset($droppedKeys[strtolower($column)]) && count($named) > 1)));
            if ($blocking !== []) {
                $refusal = sprintf("Check constraint '%s' uses column '%s', hence column cannot be dropped or renamed.", $check->name ?? '', $blocking[0]);

                throw new InvalidStatementException($sql, 'check_constraint_column', $refusal, new DatabaseError('HY000', 3959, $refusal));
            }
            if (count($named) !== 1 || !isset($droppedKeys[strtolower($named[0])])) {
                $kept[] = $check;
            }
        }

        return $kept;
    }

    /**
     * Returns the constraints of a declared or altered table, refusing the statement as MySQL does (error 3822)
     * when two of them share a name.
     *
     * @param list<CheckConstraint> $checks
     * @return list<CheckConstraint>
     *
     * @throws InvalidStatementException When two constraints share a name
     */
    public function distinct(array $checks, string $sql): array
    {
        $duplicate = CheckConstraints::duplicateName($checks);
        if ($duplicate !== null) {
            $refusal = sprintf("Duplicate check constraint name '%s'.", $duplicate);

            throw new InvalidStatementException($sql, 'duplicate_check_constraint', $refusal, new DatabaseError('HY000', 3822, $refusal));
        }

        return $checks;
    }
}
