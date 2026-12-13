<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Observes everything a caller of PDO can see of how a statement fails, to compare ZtdPdo with the driver.
 */
final class ErrorShape
{
    /**
     * Runs a statement in an error mode and returns what it answered, what it threw, the warnings it raised and
     * what errorCode() and errorInfo() answer afterwards on the connection and the statement.
     *
     * The class of an exception is not compared: ZtdPdo throws ZtdPdoException, which is a PDOException.
     * The level of a warning is not compared either: PHP code cannot raise E_WARNING, so ZtdPdo raises
     * E_USER_WARNING with the same message.
     *
     * @param string $method How the statement is run: exec, query, or prepare, which runs it with execute()
     *
     * @return array<string, mixed>
     */
    public static function of(PDO $pdo, int $mode, string $method, string $sql): array
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        $statement = null;
        $result = null;
        $exception = null;
        try {
            if ($method === 'exec') {
                $result = $pdo->exec($sql);
            } elseif ($method === 'query') {
                $result = $pdo->query($sql);
            } else {
                $statement = $pdo->prepare($sql);
                $result = $statement === false ? 'not prepared' : $statement->execute();
            }
        } catch (PDOException $caught) {
            $exception = $caught;
        } finally {
            restore_error_handler();
        }

        return [
            'returned' => $result instanceof PDOStatement ? 'statement' : $result,
            'thrown' => $exception === null ? null : [
                'code' => $exception->getCode(),
                'errorInfo' => $exception->errorInfo,
                'message' => $exception->getMessage(),
            ],
            'warnings' => $warnings,
            'connection' => [$pdo->errorCode(), $pdo->errorInfo()],
            'statement' => $statement instanceof PDOStatement ? [$statement->errorCode(), $statement->errorInfo()] : null,
        ];
    }

    /**
     * Crosses statements with the error modes and the ways of running a statement that every comparison covers.
     *
     * @param array<string, string> $statements The statements by the case they stand for
     *
     * @return array<string, array{string, int, string}>
     */
    public static function cases(array $statements): array
    {
        $modes = ['exception' => PDO::ERRMODE_EXCEPTION, 'silent' => PDO::ERRMODE_SILENT, 'warning' => PDO::ERRMODE_WARNING];
        $cases = [];
        foreach ($statements as $case => $sql) {
            foreach ($modes as $modeName => $mode) {
                foreach (['exec', 'query', 'prepare'] as $method) {
                    $cases[sprintf('%s, %s, %s', $case, $modeName, $method)] = [$sql, $mode, $method];
                }
            }
        }

        return $cases;
    }

    /**
     * Runs statements one after another, to set a connection up.
     *
     * @param list<string> $statements
     */
    public static function run(PDO $pdo, array $statements): void
    {
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
    }
}
