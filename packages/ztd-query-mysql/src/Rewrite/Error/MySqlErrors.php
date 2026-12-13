<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Error;

use SqlParser\Lexer\SourceException;
use Stringable;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\ReferentialAction;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Words ZTD's refusals the way MySQL words its own errors.
 *
 * The codes and messages are those of MySQL's error message file (share/messages_to_clients.txt):
 * ER_DUP_ENTRY_WITH_KEY_NAME (1062), ER_BAD_NULL_ERROR (1048), ER_NO_DEFAULT_FOR_FIELD (1364), ER_INVALID_USE_OF_NULL (1138),
 * ER_NO_REFERENCED_ROW_2 (1452), ER_ROW_IS_REFERENCED_2 (1451), ER_TABLE_EXISTS_ERROR (1050) and
 * ER_PARSE_ERROR (1064), each under the SQLSTATE MySQL gives it.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class MySqlErrors implements ErrorDialect
{
    /**
     * Text MySQL puts before the part of the statement where it stopped parsing.
     */
    private const SYNTAX = 'You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use';

    /**
     * @param TableDefinitionRegistry $registry Tables of the session, whose foreign keys a refusal quotes
     * @param string|null $database The current database, which a refusal names tables in, or null when none is selected
     */
    public function __construct(
        private readonly TableDefinitionRegistry $registry,
        private readonly ?string $database = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function refusal(SimulationException $refusal): ?DatabaseError
    {
        return match (true) {
            $refusal instanceof DuplicateKeyException => self::duplicate($refusal),
            $refusal instanceof NotNullViolationException => match (true) {
                $refusal->isAltered() => new DatabaseError('22004', 1138, 'Invalid use of NULL value'),
                $refusal->isOmitted() => new DatabaseError('HY000', 1364, sprintf("Field '%s' doesn't have a default value", $refusal->getColumnName())),
                default => new DatabaseError('23000', 1048, sprintf("Column '%s' cannot be null", $refusal->getColumnName())),
            },
            $refusal instanceof ForeignKeyViolationException => $this->foreignKey($refusal),
            $refusal instanceof TableAlreadyExistsException => new DatabaseError('42S01', 1050, sprintf("Table '%s' already exists", $refusal->getTableName())),
            $refusal instanceof UnsupportedSqlException => self::syntax($refusal),
            default => null,
        };
    }

    /**
     * {@inheritDoc}
     *
     * ZTD makes MySQL fail no rewritten statement in its place.
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        return null;
    }

    /**
     * Answers ER_NO_REFERENCED_ROW_2 or ER_ROW_IS_REFERENCED_2, which quote the foreign key as SHOW CREATE TABLE
     * writes it.
     */
    public function foreignKey(ForeignKeyViolationException $refusal): DatabaseError
    {
        $child = $refusal->getTableName();
        $name = $refusal->getConstraintName();
        $foreignKey = $this->registry->get($child)?->foreignKeys[$name] ?? null;
        $definition = $foreignKey instanceof ForeignKeyDefinition
            ? sprintf(
                'FOREIGN KEY (%s) REFERENCES `%s` (%s)%s%s',
                self::columns($foreignKey->columns),
                $foreignKey->referencedTable,
                self::columns($foreignKey->referencedColumns),
                self::action('DELETE', $foreignKey->onDelete),
                self::action('UPDATE', $foreignKey->onUpdate),
            )
            : sprintf('FOREIGN KEY REFERENCES `%s` (`%s`)', $refusal->getReferencedTable(), $refusal->getReferencedColumn());
        $constraint = sprintf('(%s`%s`, CONSTRAINT `%s` %s)', $this->database === null ? '' : '`' . $this->database . '`.', $child, $name, $definition);

        return $refusal->isStillReferenced()
            ? new DatabaseError('23000', 1451, 'Cannot delete or update a parent row: a foreign key constraint fails ' . $constraint)
            : new DatabaseError('23000', 1452, 'Cannot add or update a child row: a foreign key constraint fails ' . $constraint);
    }

    /**
     * Answers the clause InnoDB writes for a referential action, which it leaves out for RESTRICT and for a
     * foreign key that names no action.
     *
     * InnoDB writes NO ACTION when the foreign key names it, but the tables ZTD reads do not tell that apart
     * from naming no action, so it is left out as well.
     */
    public static function action(string $event, ReferentialAction $action): string
    {
        return match ($action) {
            ReferentialAction::Restrict, ReferentialAction::NoAction => '',
            ReferentialAction::Cascade, ReferentialAction::SetNull, ReferentialAction::SetDefault => sprintf(' ON %s %s', $event, $action->value),
        };
    }

    /**
     * Answers ER_PARSE_ERROR for SQL ZTD's parser stopped in, quoting up to 80 characters of the statement from
     * the token it stopped at, and the line that token is on.
     */
    public static function syntax(UnsupportedSqlException $refusal): ?DatabaseError
    {
        $cause = $refusal->getPrevious();
        while ($cause !== null && !$cause instanceof SourceException) {
            $cause = $cause->getPrevious();
        }
        if (!$cause instanceof SourceException) {
            return null;
        }
        $near = mb_substr(substr($refusal->getSql(), $cause->offset), 0, 80, 'UTF-8');

        return new DatabaseError('42000', 1064, sprintf("%s near '%s' at line %d", self::SYNTAX, $near, $cause->position->line));
    }

    /**
     * Answers ER_DUP_ENTRY_WITH_KEY_NAME, which quotes the repeated values joined by `-`, up to 192 characters.
     */
    public static function duplicate(DuplicateKeyException $refusal): DatabaseError
    {
        $values = [];
        foreach ($refusal->getKeyValues() as $value) {
            $values[] = match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? '1' : '0',
                is_scalar($value), $value instanceof Stringable => (string) $value,
                default => get_debug_type($value),
            };
        }

        return new DatabaseError('23000', 1062, sprintf(
            "Duplicate entry '%s' for key '%s.%s'",
            mb_substr(implode('-', $values), 0, 192, 'UTF-8'),
            $refusal->getTableName(),
            $refusal->getKeyName(),
        ));
    }

    /**
     * Quotes columns as InnoDB does in a foreign key.
     *
     * @param list<string> $columns
     */
    public static function columns(array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => '`' . $column . '`', $columns));
    }
}
