<?php

declare(strict_types=1);

namespace Tests\Fake;

use Closure;
use mysqli;
use mysqli_driver;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;

/**
 * Runs a call under a mysqli report mode and tells how it was reported, to compare it with another call's.
 */
final class MysqliReporting
{
    /**
     * What the call came to under the report mode: the exception it threw, or what it returned with the
     * warnings it raised and the error the connection or statement reports after it. A warning is told by its
     * level and text, and the functions that raised the warnings by origins.
     *
     * @param Closure(): mixed $call
     *
     * @return array<string, mixed>
     */
    public static function of(int $mode, Closure $call, mysqli|mysqli_stmt|null $reporter = null): array
    {
        $previous = (new mysqli_driver())->report_mode;
        $warnings = [];
        $origins = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings, &$origins): bool {
            $parts = explode('(): ', $message, 2);
            $origins[] = count($parts) === 2 ? $parts[0] : '';
            $warnings[] = [$level, $parts[count($parts) - 1]];

            return true;
        });
        mysqli_report($mode);
        try {
            $returned = $call();
        } catch (mysqli_sql_exception $exception) {
            return ['exception' => $exception::class, 'code' => $exception->getCode(), 'sqlstate' => $exception->getSqlState(), 'message' => $exception->getMessage(), 'warnings' => $warnings, 'origins' => $origins];
        } catch (ZtdMysqliException $exception) {
            return ['exception' => $exception::class, 'code' => $exception->getCode(), 'message' => $exception->getMessage(), 'warnings' => $warnings, 'origins' => $origins];
        } finally {
            mysqli_report($previous);
            restore_error_handler();
        }

        return [
            'returned' => $returned instanceof mysqli_result ? 'result' : (is_object($returned) ? 'object' : $returned),
            'warnings' => $warnings,
            'origins' => $origins,
            'errno' => $reporter?->errno,
            'error' => $reporter?->error,
            'sqlstate' => $reporter?->sqlstate,
        ];
    }

    /**
     * The report with the error, and the text of each warning, cut to the 128 characters SIGNAL raises a message with.
     *
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    public static function signalled(array $report): array
    {
        if (is_string($report['error'] ?? null)) {
            $report['error'] = mb_substr($report['error'], 0, 128, 'UTF-8');
        }
        $warnings = [];
        foreach (is_array($report['warnings'] ?? null) ? $report['warnings'] : [] as $warning) {
            $parts = is_array($warning) && is_string($warning[1] ?? null) ? explode('): ', $warning[1], 2) : [];
            $warnings[] = count($parts) === 2 ? [$warning[0], $parts[0] . '): ' . mb_substr($parts[1], 0, 128, 'UTF-8')] : $warning;
        }
        $report['warnings'] = $warnings;

        return $report;
    }
}
