<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli_result;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\ResultColumnOrigin;

/**
 * Runs the reads of a connection whose result columns ZTD describes, and holds the description of the result the
 * connection holds unread until it is taken.
 *
 * @visibility ZtdQuery\Adapter\Mysqli
 */
final class DescribedReads
{
    /**
     * The metadata to report for the columns of the result the connection holds unread, when ZTD describes them.
     *
     * @var list<array<string, int|string>|null>|null
     */
    private ?array $resultColumns = null;

    /**
     * @param ConnectionExecution $execution The connection the reads run on, and its session
     */
    public function __construct(private readonly ConnectionExecution $execution)
    {
    }

    /**
     * Run a read as mysqli::query() does, reporting the metadata ZTD describes for the columns of its result.
     *
     * A read whose columns ZTD does not describe, or one run asynchronously, answers the native result.
     */
    public function read(RewritePlan $plan, int $resultMode): mysqli_result|bool
    {
        $columns = $this->describedColumns($plan);
        if ($columns === null || !in_array($resultMode, [MYSQLI_STORE_RESULT, MYSQLI_USE_RESULT], true)) {
            return mysqli_query($this->execution->native(), $plan->sql(), $resultMode);
        }

        if (!$this->send($plan, $columns)) {
            return false;
        }

        return $this->resultColumns === null ? true : $this->result($resultMode);
    }

    /**
     * Send a read as mysqli::real_query() does, remembering the metadata to report for the columns of its result.
     *
     * @param list<array<string, int|string>|null>|null $columns The metadata, or null when ZTD describes no column.
     */
    public function send(RewritePlan $plan, ?array $columns): bool
    {
        $sent = mysqli_real_query($this->execution->native(), $plan->sql());
        $fields = $sent ? mysqli_field_count($this->execution->native()) : 0;
        $this->resultColumns = $columns === null || $fields === 0 ? null : (count($columns) === $fields ? $columns : []);

        return $sent;
    }

    /**
     * The metadata to report for each result column of a read, or null when ZTD describes none of them.
     *
     * A column read as it is from a session table is described as the server describes the table's
     * column; the server's own metadata is reported for the others.
     *
     * @return list<array<string, int|string>|null>|null
     */
    public function describedColumns(RewritePlan $plan): ?array
    {
        if (array_filter($plan->resultColumns(), static fn (?ResultColumnOrigin $origin): bool => $origin !== null) === []) {
            return null;
        }
        $charset = mysqli_get_charset($this->execution->native());
        $bytes = $charset === null ? 1 : (get_object_vars($charset)['max_length'] ?? 1);
        $columns = (new ResultColumns())->of($plan, $this->execution->executor()->session()->registry(), is_int($bytes) ? max(1, $bytes) : 1);

        return array_filter($columns, static fn (?array $column): bool => $column !== null) === [] ? null : $columns;
    }

    /**
     * Answer the metadata to report for the columns of the result the connection holds unread, and forget it.
     *
     * Null means that ZTD describes none of them, or that the last statement left no result.
     *
     * @return list<array<string, int|string>|null>|null
     */
    public function takeResultColumns(): ?array
    {
        $columns = $this->resultColumns;
        $this->resultColumns = null;

        return $columns;
    }

    /**
     * Take the result of the last statement, as mysqli_store_result() or mysqli_use_result() does in the mode.
     *
     * A result whose columns ZTD describes reports the described metadata.
     */
    public function result(int $mode): mysqli_result|false
    {
        $columns = $this->takeResultColumns();
        if ($columns === null) {
            return $mode === MYSQLI_USE_RESULT ? mysqli_use_result($this->execution->native()) : mysqli_store_result($this->execution->native());
        }

        return new MysqliDescribedResult($this->execution->native(), $mode, $columns);
    }
}
