<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Search\Decision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Decision::class)]
#[Small]
final class DecisionTest extends TestCase
{
    public function testLocalAndGlobalDecisionsHaveDistinctReportSpellings(): void
    {
        self::assertSame(['continue', 'cut', 'stop'], array_column(Decision::cases(), 'value'));
    }
}
