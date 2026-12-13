<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Shadow\ShadowSavepoint;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTransactions;
use ZtdQuery\Shadow\TransactionEnd;

#[CoversClass(TransactionEnd::class)]
#[UsesClass(ShadowTransactions::class)]
#[UsesClass(ShadowSavepoint::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
final class TransactionEndTest extends TestCase
{
    public function testCommitsIsFalseUntilItIsHandedAStatementThatCommits(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $transactions->begin();

        self::assertFalse((new TransactionEnd($transactions))->commits());
    }

    public function testBeginCommitsNothing(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $transactions->begin();
        $end = new TransactionEnd($transactions);

        $end->commit();
        $end->begin();

        self::assertFalse($end->commits());
    }

    public function testCommitCommitsOnlyATransactionThatIsOpen(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $closed = new TransactionEnd($transactions);
        $closed->commit();
        $transactions->begin();
        $open = new TransactionEnd($transactions);
        $open->commit();

        self::assertSame([false, true], [$closed->commits(), $open->commits()]);
        self::assertTrue($transactions->isOpen());
    }

    public function testRollBackCommitsNothing(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $transactions->begin();
        $end = new TransactionEnd($transactions);

        $end->rollBack();

        self::assertFalse($end->commits());
        self::assertTrue($transactions->isOpen());
    }

    public function testSavepointCommitsNothing(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $transactions->begin();
        $end = new TransactionEnd($transactions);

        $end->savepoint('a');

        self::assertFalse($end->commits());
        self::assertNull($transactions->positionOf('a'));
    }

    public function testRollBackToCommitsNothing(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $transactions->savepoint('a');
        $end = new TransactionEnd($transactions);

        $end->rollBackTo('a');

        self::assertFalse($end->commits());
    }

    public function testReleaseCommitsOnlyWhenTheSavepointBeganTheTransaction(): void
    {
        $transactions = new ShadowTransactions(new ShadowStore());
        $transactions->savepoint('outer');
        $transactions->savepoint('inner');
        $outer = new TransactionEnd($transactions);
        $outer->release('outer');
        $inner = new TransactionEnd($transactions);
        $inner->release('inner');

        self::assertSame([true, false], [$outer->commits(), $inner->commits()]);
        self::assertSame(0, $transactions->positionOf('outer'));
    }
}
