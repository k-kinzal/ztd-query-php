<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Search\Coverage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Coverage::class)]
#[Small]
final class CoverageTest extends TestCase
{
    public function testCoverageNamesAreStableInQueryReports(): void
    {
        self::assertSame('origins', Coverage::Origins->value);
        self::assertSame('witnesses', Coverage::Witnesses->value);
    }
}
