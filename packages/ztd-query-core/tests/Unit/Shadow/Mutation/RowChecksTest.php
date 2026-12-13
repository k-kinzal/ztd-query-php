<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\EvaluatedChecks;
use ZtdQuery\Schema\CheckConstraint;

#[CoversNothing]
final class RowChecksTest extends TestCase
{
    public function testPreparedRowsAreAnsweredWithoutAskingTheDatabaseAgain(): void
    {
        $session = new EvaluatedChecks([new CheckConstraint('a', 'qty > 0')]);
        $checks = $session->statement();

        $checks->prepare('t', [['qty' => 1], ['qty' => 2]]);
        $asked = count($session->connection->queries);
        $refusals = [$checks->refusal('t', ['qty' => 1]), $checks->refusal('t', ['qty' => 2])];

        self::assertSame([null, null], $refusals);
        self::assertCount($asked, $session->connection->queries);
    }

    public function testRefusalOfARowThatBreaksAConstraintIsTheDatabasesRefusal(): void
    {
        $refusal = (new EvaluatedChecks([new CheckConstraint('a', 'qty > 0')]))->statement()->refusal('t', ['qty' => -1]);

        self::assertSame('broken a', $refusal?->getMessage());
    }
}
