<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Driver;

use mysqli_result;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Platform\ResultColumnTypeResolver;

/**
 * mysqli result adapter implementing StatementInterface for ZTD layer.
 *
 * This class wraps a mysqli_result from query() and provides the minimal interface
 * required by the ZTD session for fetching results.
 */
final class MysqliResultStatement implements StatementInterface
{
    private ?mysqli_result $result;

    private int $affectedRows;

    private bool $binaryValues;

    /**
     * Wrap an executed result and normalize its affected row count.
     *
     * With $binaryValues the rows are typed as the prepared-statement protocol types them,
     * whichever protocol carried them.
     */
    public function __construct(?mysqli_result $result, int|string $affectedRows, bool $binaryValues = false)
    {
        $this->binaryValues = $binaryValues;
        $this->result = $result;
        $normalizedAffectedRows = filter_var($affectedRows, FILTER_VALIDATE_INT);
        $this->affectedRows = $normalizedAffectedRows === false ? PHP_INT_MAX : $normalizedAffectedRows;
    }

    /**
     * {@inheritDoc}
     *
     * This is a no-op for result statements from query() as they're already executed.
     */
    public function execute(?array $params = null): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchAll(): array
    {
        if ($this->result === null) {
            return [];
        }

        $rows = mysqli_fetch_all($this->result, MYSQLI_ASSOC);
        if (!$this->binaryValues) {
            return $rows;
        }
        $fields = [];
        foreach ($this->result->fetch_fields() as $field) {
            $fields[$field->name] = ['type' => $field->type, 'flags' => $field->flags];
        }
        $coercion = new MysqliBinaryProtocolCoercion();
        $typed = [];
        foreach ($rows as $row) {
            $typed[] = $coercion->row($row, $fields);
        }

        return $typed;
    }

    /**
     * {@inheritDoc}
     */
    public function resultColumns(ResultColumnTypeResolver $typeResolver): array
    {
        if ($this->result === null) {
            return [];
        }

        return MysqliResultColumnExtractor::extract($this->result, $typeResolver);
    }

    /**
     * {@inheritDoc}
     */
    public function rowCount(): int
    {
        return $this->affectedRows;
    }
}
