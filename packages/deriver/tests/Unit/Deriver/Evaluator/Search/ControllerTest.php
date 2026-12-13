<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\BodyIndex;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Search\Controller;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\CallableGraph;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Controller::class)]
#[Small]
final class ControllerTest extends TestCase
{
    public function testRecordStoresLocalCutsSeparatelyFromAGlobalHalt(): void
    {
        $context = new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget());
        $controller = new Controller(new Exploration());
        $source = new SourceRef('s', 'file', 0, 1);
        self::assertSame('POLICY_CUT', $controller->record($context, Decision::Cut, 'condition', 'f', $source, 1));
        self::assertNull($context->stopReason);
        self::assertSame('POLICY_STOP', $controller->record($context, Decision::Stop, 'return', 'f', $source, 0));
        self::assertSame('POLICY_STOP', $context->work());
        self::assertCount(2, $controller->boundaries);
    }

    public function testBeforeLeavesAnUnopenedInstructionDeferred(): void
    {
        $context = new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget());
        $source = new SourceRef('s', 'f', 0, 3);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $definition = new Instruction('id', 'constant', $source, 'r');
        $controller = new Controller(new Exploration(id: 'x', version: '1', before: static fn (): Decision => Decision::Cut));
        $cut = $controller->before($context, $frame, $definition, 1);
        self::assertSame(TermKind::Deferred, $cut?->kind);
        self::assertSame('POLICY_CUT', $cut->attributes['reason'] ?? '');
        self::assertNull($context->controller->before($context, $frame, $definition, 1));
    }

    public function testChooseDoesNotScheduleWorkAfterACut(): void
    {
        $context = new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget());
        $source = new SourceRef('s', 'f', 0, 3);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $controller = new Controller(new Exploration(id: 'x', version: '1', after: static fn (): Decision => Decision::Cut));
        $value = $controller->choose($context, $frame, 'condition', [static fn (): Term => Term::constant('first'), static fn (): Term => self::fail('Unneeded branch ran.')]);
        self::assertSame('first', $value->literal);
        self::assertSame(1, $controller->boundaries[0]->remaining);
        self::assertNull($context->stopReason);
    }
}
