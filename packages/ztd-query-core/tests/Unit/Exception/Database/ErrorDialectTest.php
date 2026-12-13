<?php

declare(strict_types=1);

namespace Tests\Unit\Exception\Database;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeErrorDialect;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\SimulationException;

#[CoversNothing]
final class ErrorDialectTest extends TestCase
{
    public function testRefusalAnswersWhatTheDatabaseReportsForAStatementItWouldRefuse(): void
    {
        $error = (new FakeErrorDialect())->refusal(new DuplicateKeyException('INSERT INTO t VALUES (1)', 't', 'PRIMARY', ['id' => 1]));

        self::assertEquals(new DatabaseError('23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'"), $error);
    }

    public function testRefusalIsNullForAStatementTheDatabaseWouldNotRefuse(): void
    {
        self::assertNull((new FakeErrorDialect())->refusal(new class ('unsupported') extends SimulationException {
        }));
    }

    public function testRaisedRefusalAnswersTheRefusalAMessageOfZtdsStandsFor(): void
    {
        self::assertEquals(new DatabaseError('23000', 19, 'refused'), (new FakeErrorDialect())->raisedRefusal('ZTD:refused'));
    }

    public function testRaisedRefusalIsNullForAMessageOfTheDatabasesOwn(): void
    {
        self::assertNull((new FakeErrorDialect())->raisedRefusal('no such table: t'));
    }
}
