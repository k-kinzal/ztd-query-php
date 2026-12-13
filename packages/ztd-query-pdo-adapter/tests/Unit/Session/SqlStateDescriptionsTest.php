<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Session\SqlStateDescriptions;

#[CoversClass(SqlStateDescriptions::class)]
final class SqlStateDescriptionsTest extends TestCase
{
    public function testOfAnswersTheDescriptionPdoGivesTheSqlState(): void
    {
        $descriptions = new SqlStateDescriptions();

        self::assertSame('Integrity constraint violation', $descriptions->of('23000'));
        self::assertSame('General error', $descriptions->of('HY000'));
        self::assertSame('Syntax error or access violation', $descriptions->of('42000'));
        self::assertSame('Not null violation', $descriptions->of('23502'));
        self::assertSame('Unique violation', $descriptions->of('23505'));
        self::assertSame('Foreign key violation', $descriptions->of('23503'));
        self::assertSame('Cardinality violation', $descriptions->of('21000'));
    }

    public function testOfAnswersWhatPdoAnswersForAnSqlStateItDoesNotKnow(): void
    {
        self::assertSame('<<Unknown error>>', (new SqlStateDescriptions())->of('ZZ999'));
    }
}
