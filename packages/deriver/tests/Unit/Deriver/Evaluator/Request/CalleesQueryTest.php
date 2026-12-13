<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Request;

use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Request\CalleesQuery;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Request\QueryScope;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(CalleesQuery::class)]
#[Small]
final class CalleesQueryTest extends TestCase
{
    public function testScopeKeepsTheSelectedInvocation(): void
    {
        $site = new Observation(new SourceRef('s', 'a', 0, 1), 'f', 'i', 'g', []);
        $scope = QueryScope::symbolic();
        $query = new CalleesQuery($site, $scope);
        self::assertSame($scope, $query->scope());
        self::assertEquals($site->beforeInvocation(), $query->point);
    }

    public function testBudgetIsLocalToTheTargetQuery(): void
    {
        $site = new Observation(new SourceRef('s', 'a', 0, 1), 'f', 'i', 'g', []);
        $budget = new Budget(maxDepth: 0);
        self::assertSame($budget, (new CalleesQuery($site, budget: $budget))->budget());
    }
}
