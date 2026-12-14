<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\EvaluationBudget;

#[CoversClass(EvaluationBudget::class)]
final class EvaluationBudgetTest extends TestCase
{
    public function testBudgetCarriesTheDefaults(): void
    {
        $budget = (new EvaluationBudget())->budget();

        self::assertSame(100000, $budget->transfers);
        self::assertSame(64, $budget->maxDepth);
        self::assertSame(32, $budget->maxCandidates);
    }

    public function testBudgetCarriesTheConfiguredLimits(): void
    {
        $budget = (new EvaluationBudget(500, 8, 3, 4, 2))->budget();

        self::assertSame(500, $budget->transfers);
        self::assertSame(8, $budget->maxDepth);
        self::assertSame(4, $budget->maxCandidates);
    }

    public function testBudgetNeverGoesBelowTheSmallestUsableLimits(): void
    {
        $budget = (new EvaluationBudget(0, -1, 0, 0, 0))->budget();

        self::assertSame(1, $budget->transfers);
        self::assertSame(0, $budget->maxDepth);
        self::assertSame(1, $budget->maxCandidates);
    }

    public function testTheLoopAndAlternativeLimitsAreLeftToTheReaders(): void
    {
        $defaults = new EvaluationBudget();
        $configured = new EvaluationBudget(maxLoopPasses: 5, maxAlternatives: 7);

        self::assertSame([2, 64], [$defaults->maxLoopPasses, $defaults->maxAlternatives]);
        self::assertSame([5, 7], [$configured->maxLoopPasses, $configured->maxAlternatives]);
    }
}
