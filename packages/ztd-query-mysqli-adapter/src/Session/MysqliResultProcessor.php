<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli_result;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\ExecuteResult;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;

/**
 * Translates a native result into the session's simulated result.
 */
final class MysqliResultProcessor
{
    /**
     * Preserve the session result and translate its database exception for MySQLi callers.
     *
     * The rows are typed as the prepared-statement protocol types them, so the session keeps the
     * same values whether the write was sent with query() or with a prepared statement.
     *
     * @throws ZtdMysqliException When the session cannot process the result.
     */
    public function process(QueryExecutor $executor, RewritePlan $plan, mysqli_result|false $result, int|string $affectedRows): ExecuteResult
    {
        if ($result === false) {
            return $executor->createEmptyWriteResult();
        }
        try {
            /**
             * @throws DatabaseException
             */
            return $executor->processExecutedStatement($plan, new MysqliResultStatement($result, $affectedRows, true));
        } catch (DatabaseException $e) {
            throw new ZtdMysqliException($e->getMessage(), 0, $e);
        }
    }
}
