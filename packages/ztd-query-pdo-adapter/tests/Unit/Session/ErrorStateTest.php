<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Session\ErrorState;

#[CoversClass(ErrorState::class)]
final class ErrorStateTest extends TestCase
{
    public function testRecordedIsNullBeforeAnyOperation(): void
    {
        self::assertNull((new ErrorState())->recorded());
    }

    public function testClearRecordsThatNothingFailed(): void
    {
        $state = new ErrorState();

        $state->clear();

        self::assertSame(['00000', null, null], $state->recorded());
    }

    public function testFailRecordsTheError(): void
    {
        $state = new ErrorState();

        $state->fail(['23000', 19, 'UNIQUE constraint failed: t.id']);

        self::assertSame(['23000', 19, 'UNIQUE constraint failed: t.id'], $state->recorded());
    }

    public function testFailKeepsWhatWasRecordedWhenNothingFailed(): void
    {
        $state = new ErrorState();
        $state->clear();

        $state->fail(null);

        self::assertSame(['00000', null, null], $state->recorded());
    }

    public function testDelegateHandsTheAnswerBackToTheDriver(): void
    {
        $state = new ErrorState();
        $state->fail(['HY000', 1, 'm']);

        $state->delegate();

        self::assertNull($state->recorded());
    }

    public function testDelegateUnlessHandsTheAnswerBackOnlyWhenTheDriverFailed(): void
    {
        $state = new ErrorState();
        $state->fail(['HY000', 1, 'm']);

        $state->delegateUnless(true);
        self::assertSame(['HY000', 1, 'm'], $state->recorded());

        $state->delegateUnless(false);
        self::assertNull($state->recorded());
    }

    public function testInfoAnswersTheRecordedFailureOrElseTheDrivers(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $native->exec('SELEC 1');
        $state = new ErrorState();

        self::assertSame(['HY000', 1, 'near "SELEC": syntax error'], $state->info($native));
        $state->fail(['23000', 19, 'UNIQUE constraint failed: t.a']);
        self::assertSame(['23000', 19, 'UNIQUE constraint failed: t.a'], $state->info($native));
    }
}
