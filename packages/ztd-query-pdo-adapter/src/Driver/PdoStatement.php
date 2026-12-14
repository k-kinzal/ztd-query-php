<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Driver;

use PDO;
use PDOException;
use PDOStatement as NativePdoStatement;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\ResultColumn;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Platform\ResultColumnTypeResolver;

/**
 * PDO statement implementing StatementInterface for ZTD layer.
 *
 * This class wraps a PDOStatement and provides the minimal interface
 * required by the ZTD session for executing statements and fetching results.
 *
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class PdoStatement implements StatementInterface
{
    private NativePdoStatement $statement;

    /**
     * Binds the instance to what it will work from.
     *
     * @param NativePdoStatement $statement
     */
    public function __construct(NativePdoStatement $statement)
    {
        $this->statement = $statement;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseException On database error when PDO is in exception mode.
     */
    public function execute(?array $params = null): bool
    {
        try {
            return $this->statement->execute($params);
        } catch (PDOException $e) {
            throw new DatabaseException(
                $e->getMessage(),
                is_int($e->errorInfo[1] ?? null) ? $e->errorInfo[1] : null,
                (int) $e->getCode(),
                $e
            );
        }
    }

    /**
     * {@inheritDoc}
     *
     * A database that computes rows as they are read, as SQLite does, can fail on a row after the first, so a
     * read can fail after execute() succeeded: the driver raises the error in ERRMODE_EXCEPTION, and otherwise
     * records it and answers false as if the rows had run out. Either way the read fails, as the statement
     * fails natively, and the rows read before the failure are not answered.
     *
     * @throws DatabaseException When the database fails while the rows are read.
     */
    public function fetchAll(): array
    {
        $rows = [];
        $failure = null;
        try {
            while (($row = $this->statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $columns = [];
                foreach ($row as $name => $value) {
                    $columns["{$name}"] = $value;
                }
                $rows[] = $columns;
            }
        } catch (PDOException $e) {
            $failure = $e;
        }
        $failure ??= UnraisedError::recordedBy($this->statement);
        if ($failure !== null) {
            throw new DatabaseException(
                $failure->getMessage(),
                is_int($failure->errorInfo[1] ?? null) ? $failure->errorInfo[1] : null,
                (int) $failure->getCode(),
                $failure
            );
        }

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function resultColumns(ResultColumnTypeResolver $typeResolver): array
    {
        $columns = [];
        for ($index = 0; $index < $this->statement->columnCount(); $index++) {
            $metadata = $this->statement->getColumnMeta($index);
            if (!is_array($metadata)) {
                continue;
            }

            $columns[] = new ResultColumn(
                $metadata['name'],
                $typeResolver->resolve($metadata),
            );
        }

        return $columns;
    }

    /**
     * {@inheritDoc}
     */
    public function rowCount(): int
    {
        return $this->statement->rowCount();
    }
}
