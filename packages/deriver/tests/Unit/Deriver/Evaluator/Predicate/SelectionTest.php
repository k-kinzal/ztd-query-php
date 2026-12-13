<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Predicate;

use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\BodyIndex;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Predicate\Selection;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\CallableGraph;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Selection::class)]
#[Small]
final class SelectionTest extends TestCase
{
    public function testKeySeparatesInvocationContextAndSiteByDefault(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new SourceRef('s', 'f.php', 0, 1);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $selection = new Selection($engine);
        self::assertNotSame($selection->key($frame, 'a'), $selection->key($frame, 'b'));
        self::assertNotSame($selection->key($frame, 'a'), $selection->key(new Frame($frame->graph, 'other'), 'a'));
    }

    public function testRefineKeepsTheOriginalPredicateWithoutImplications(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $condition = Term::parameter('flag');
        self::assertSame($condition, (new Selection($engine))->refine($condition));
    }
}
