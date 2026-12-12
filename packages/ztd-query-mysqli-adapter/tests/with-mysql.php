<?php

declare(strict_types=1);

use Container\Endpoint;
use Container\MySqlRelease;
use Testcontainers\Testcontainers;

require dirname(__DIR__) . '/vendor/autoload.php';

if (!isset($argv[1])) {
    throw new InvalidArgumentException('Supply the PHP test or benchmark runner and its arguments.');
}

/**
 * Keep one server alive until ParaTest or PHPBench and its workers have exited.
 * Testcontainers shuts it down when this parent process exits.
 */
$server = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
$process = proc_open([PHP_BINARY, ...array_slice($argv, 1)], [STDIN, STDOUT, STDERR], $pipes, null, [
    ...getenv(),
    'ZTD_MYSQLI_TEST_HOST' => $server->host,
    'ZTD_MYSQLI_TEST_PORT' => (string) $server->port,
    'ZTD_MYSQLI_TEST_DATABASE' => $server->database,
    'ZTD_MYSQLI_TEST_USER' => $server->username,
    'ZTD_MYSQLI_TEST_PASSWORD' => $server->password,
]);
if ($process === false) {
    throw new RuntimeException('Could not start the MySQLi test or benchmark process.');
}

exit(proc_close($process));
