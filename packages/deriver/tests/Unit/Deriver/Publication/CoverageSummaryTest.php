<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Publication;

use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Publication\CoverageSummary;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(CoverageSummary::class)]
#[Small]
final class CoverageSummaryTest extends TestCase
{
    public function testRetainVisitsSharedTermsOnceAndKeepsTupleReasons(): void
    {
        $context = new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget());
        $leaf = new Term(TermKind::Reference, 'input', attributes: ['reason' => 'EXTERNAL_INPUT']);
        $summary = new CoverageSummary();
        $summary->retain(new Term(TermKind::Tuple, operands: [$leaf, $leaf], attributes: ['reason' => 'ENUMERATION_LIMIT']));
        self::assertSame(['ENUMERATION_LIMIT', 'EXTERNAL_INPUT'], $summary->report(new ReturnQuery('f'), $context)->reasons);
        $summary->retain(Term::opaque('UNKNOWN_HELPER'));
        self::assertSame(['ENUMERATION_LIMIT', 'EXTERNAL_INPUT', 'UNKNOWN_HELPER'], $summary->report(new ReturnQuery('f'), $context)->reasons);
    }

    public function testReportIncludesThePolicyWhenThereIsNoTerm(): void
    {
        $context = new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget());
        $context->controller->record($context, Decision::Stop, 'return', 'f', new SourceRef('s', 'f', 3, 4), 1);
        $report = (new CoverageSummary())->report(new ReturnQuery('f'), $context);
        self::assertSame(['POLICY_STOP'], $report->reasons);
        self::assertSame('POLICY_STOP', $report->interruption);
        self::assertCount(1, $report->boundaries);
    }
}
