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
}
