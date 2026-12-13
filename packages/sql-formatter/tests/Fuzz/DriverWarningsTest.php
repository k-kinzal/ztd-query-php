<?php

declare(strict_types=1);

namespace Tests\Fuzz;

use Fuzz\Target\DriverWarnings;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Catching the warnings a database driver raises.
 */
#[CoversNothing]
final class DriverWarningsTest extends TestCase
{
    /**
     * The first warning is kept, without the process id mysqlnd adds to some messages.
     */
    public function testKeepsTheFirstWarningWithoutTheProcessId(): void
    {
        $warnings = new DriverWarnings();

        $warnings->listen();
        try {
            fopen(__DIR__ . '/missing. PID=4242', 'r');
            fopen(__DIR__ . '/also-missing', 'r');
        } finally {
            $warnings->stop();
        }

        self::assertSame('fopen(' . __DIR__ . '/missing): Failed to open stream: No such file or directory', $warnings->first());
    }

    /**
     * Forgetting drops the warnings caught so far, and listening again starts afresh.
     */
    public function testForgetsTheWarningsCaughtSoFar(): void
    {
        $warnings = new DriverWarnings();

        $warnings->listen();
        try {
            fopen(__DIR__ . '/missing', 'r');
            $warnings->forget();
            $forgotten = $warnings->first();
        } finally {
            $warnings->stop();
        }

        self::assertNull($forgotten);
    }
}
