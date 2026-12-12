<?php

declare(strict_types=1);

namespace Tests;

use Container\Endpoint;
use Container\MySqlRelease;
use Testcontainers\Testcontainers;

/**
 * Locates the server shared by a test or benchmark run.
 */
final class MySqlServer
{
    /**
     * Direct PHPUnit and PHPBench invocations start a server in the current process.
     */
    public static function endpoint(): Endpoint
    {
        $host = getenv('ZTD_MYSQLI_TEST_HOST');
        if ($host === false) {
            return Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        }

        return new Endpoint(
            'mysql',
            $host,
            (int) getenv('ZTD_MYSQLI_TEST_PORT'),
            (string) getenv('ZTD_MYSQLI_TEST_DATABASE'),
            (string) getenv('ZTD_MYSQLI_TEST_USER'),
            (string) getenv('ZTD_MYSQLI_TEST_PASSWORD'),
        );
    }
}
