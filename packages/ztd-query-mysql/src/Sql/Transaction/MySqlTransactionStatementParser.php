<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Transaction;

use SqlSemantics\StatementKind;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Sql\TransactionStatement;
use ZtdQuery\Sql\TransactionStatementParser;

/**
 * Reads the MySQL statements that begin, end or mark a point in a transaction.
 *
 * `START TRANSACTION` and `BEGIN` begin one, `COMMIT` and `ROLLBACK` end it, and `SAVEPOINT`, `ROLLBACK TO` and
 * `RELEASE SAVEPOINT` work with savepoints; `WORK` may follow `BEGIN`, `COMMIT` and `ROLLBACK`. A statement with
 * options, such as `START TRANSACTION READ ONLY` or `COMMIT AND CHAIN`, is not read as one of these.
 *
 * @visibility public
 * @example Read a savepoint statement
 *     (new \ZtdQuery\Platform\MySql\Sql\Transaction\MySqlTransactionStatementParser())->parse('SAVEPOINT `before import`') == \ZtdQuery\Sql\TransactionStatement::savepoint('before import') // => true
 */
final class MySqlTransactionStatementParser implements TransactionStatementParser
{
    private MySqlStatementAnalyzer $analyzer;

    /**
     * Reads statements with the given analyzer, or with a new one.
     */
    public function __construct(?MySqlStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new MySqlStatementAnalyzer();
    }

    /**
     * Returns the transaction statement the SQL is, or null when it is any other statement.
     */
    public function parse(string $sql): ?TransactionStatement
    {
        $statement = $this->analyzer->analyze($sql);
        if ($statement === null || $statement->kind() !== StatementKind::Transaction) {
            return null;
        }
        $tokens = array_values(array_filter(
            $statement->tree()->tokens(),
            static fn ($token): bool => $token->text !== '' && $token->name !== ';' && $token->name !== 'WORK_SYM',
        ));
        $last = array_pop($tokens);
        if ($last === null) {
            return null;
        }
        $name = $this->analyzer->decoder()->name($last);
        return match (implode(' ', array_map(static fn ($token): string => $token->name, $tokens))) {
            '' => match ($last->name) {
                'BEGIN_SYM' => TransactionStatement::begin(),
                'COMMIT_SYM' => TransactionStatement::commit(),
                'ROLLBACK_SYM' => TransactionStatement::rollback(),
                default => null,
            },
            'START_SYM' => $last->name === 'TRANSACTION_SYM' ? TransactionStatement::begin() : null,
            'SAVEPOINT_SYM' => TransactionStatement::savepoint($name),
            'ROLLBACK_SYM TO_SYM', 'ROLLBACK_SYM TO_SYM SAVEPOINT_SYM' => TransactionStatement::rollbackTo($name),
            'RELEASE_SYM SAVEPOINT_SYM' => TransactionStatement::release($name),
            default => null,
        };
    }
}
