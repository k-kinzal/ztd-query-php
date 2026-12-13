<?php

declare(strict_types=1);

namespace Tests\Unit\Sql;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Sql\TransactionEnd;

#[CoversClass(TransactionEnd::class)]
final class TransactionEndTest extends TestCase
{
    public function testCommitsIsFalseUntilItIsHandedAStatementThatCommits(): void
    {
        self::assertFalse((new TransactionEnd(true, static fn (string $name): ?int => null))->commits());
    }

    public function testBeginCommitsNothing(): void
    {
        $end = new TransactionEnd(true, static fn (string $name): ?int => null);

        $end->commit();
        $end->begin();

        self::assertFalse($end->commits());
    }

    public function testCommitCommitsOnlyATransactionThatIsOpen(): void
    {
        $closed = new TransactionEnd(false, static fn (string $name): ?int => null);
        $closed->commit();
        $open = new TransactionEnd(true, static fn (string $name): ?int => null);
        $open->commit();

        self::assertSame([false, true], [$closed->commits(), $open->commits()]);
    }

    public function testRollBackCommitsNothing(): void
    {
        $end = new TransactionEnd(true, static fn (string $name): ?int => null);

        $end->rollBack();

        self::assertFalse($end->commits());
    }

    public function testSavepointCommitsNothing(): void
    {
        $end = new TransactionEnd(true, static fn (string $name): ?int => null);

        $end->savepoint('a');

        self::assertFalse($end->commits());
    }

    public function testRollBackToCommitsNothing(): void
    {
        $end = new TransactionEnd(true, static fn (string $name): int => 0);

        $end->rollBackTo('a');

        self::assertFalse($end->commits());
    }

    public function testReleaseCommitsOnlyWhenTheSavepointBeganTheTransaction(): void
    {
        $positions = ['outer' => 0, 'inner' => 1];
        $outer = new TransactionEnd(true, static fn (string $name): ?int => $positions[$name] ?? null);
        $outer->release('outer');
        $inner = new TransactionEnd(true, static fn (string $name): ?int => $positions[$name] ?? null);
        $inner->release('inner');
        $unknown = new TransactionEnd(true, static fn (string $name): ?int => $positions[$name] ?? null);
        $unknown->release('other');

        self::assertSame([true, false, false], [$outer->commits(), $inner->commits(), $unknown->commits()]);
    }

    public function testPermittedAfterFailureOnlyForWhatEndsTheTransactionOrGoesBackToASavepoint(): void
    {
        $commit = new TransactionEnd(true, static fn (string $name): ?int => null);
        $commit->commit();
        $rollBack = new TransactionEnd(true, static fn (string $name): ?int => null);
        $rollBack->rollBack();
        $rollBackTo = new TransactionEnd(true, static fn (string $name): ?int => null);
        $rollBackTo->rollBackTo('missing');
        $savepoint = new TransactionEnd(true, static fn (string $name): ?int => null);
        $savepoint->savepoint('s');
        $release = new TransactionEnd(true, static fn (string $name): int => 0);
        $release->release('s');
        $begin = new TransactionEnd(true, static fn (string $name): ?int => null);
        $begin->begin();

        self::assertSame(
            [true, true, true, false, false, false],
            [$commit->permittedAfterFailure(), $rollBack->permittedAfterFailure(), $rollBackTo->permittedAfterFailure(), $savepoint->permittedAfterFailure(), $release->permittedAfterFailure(), $begin->permittedAfterFailure()],
        );
    }

    public function testRecoversOnARollbackOrARollbackToADeclaredSavepoint(): void
    {
        $rollBack = new TransactionEnd(true, static fn (string $name): ?int => null);
        $rollBack->rollBack();
        $declared = new TransactionEnd(true, static fn (string $name): int => 1);
        $declared->rollBackTo('s');
        $missing = new TransactionEnd(true, static fn (string $name): ?int => null);
        $missing->rollBackTo('s');
        $commit = new TransactionEnd(true, static fn (string $name): ?int => null);
        $commit->commit();

        self::assertSame([true, true, false, false], [$rollBack->recovers(), $declared->recovers(), $missing->recovers(), $commit->recovers()]);
    }
}
