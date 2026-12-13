<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Candidate;

use Deriver\Deriver\Candidate\ExplorationReport;
use Deriver\Deriver\Evaluator\Search\Coverage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExplorationReport::class)]
#[Small]
final class ExplorationReportTest extends TestCase
{
    public function testSeparatesRequestedCoverageFromActualBoundaries(): void
    {
        $report = new ExplorationReport(Coverage::Origins, reasons: ['DEPTH_LIMIT']);
        self::assertSame(Coverage::Origins, $report->coverage);
        self::assertNull($report->interruption);
        self::assertSame(['DEPTH_LIMIT'], $report->reasons);
        self::assertSame(0, $report->witnessCompletions);
    }
}
