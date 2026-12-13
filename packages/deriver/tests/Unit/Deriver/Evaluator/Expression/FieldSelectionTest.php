<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Expression;

use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Expression\FieldSelection;
use Deriver\Deriver\Evaluator\Index\BodyIndex;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\CallableGraph;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Lowerer\Graph\Literal;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(FieldSelection::class)]
#[Small]
final class FieldSelectionTest extends TestCase
{
    public function testLiteralRequiresAProvableLastWrite(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new SourceRef('s', 'f.php', 0, 1);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $frame->graph->definitions['write'] = new Instruction('w', 'array-set', $source, 'write', ['a', 'k', 'v']);
        $frame->graph->definitions['v'] = new Instruction('v', 'constant', $source, 'v', constant: Literal::constant(30));
        self::assertNull((new FieldSelection($engine))->literal($frame, 'write', ['ttl'], 8));
        $frame->graph->definitions['k'] = new Instruction('k', 'constant', $source, 'k', constant: Literal::constant('ttl'));
        $select = new FieldSelection($engine);
        self::assertSame(30, $select->literal($frame, 'write', ['ttl'], 8)?->literal);
        self::assertNull($select->literal($frame, 'write', ['other'], 8));
    }

    public function testProjectSupportsNestedKeysAndZero(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $value = Term::fromNative(['options' => ['ttl' => 0, 'other' => 1]]);
        self::assertSame(0, (new FieldSelection($engine))->project($value, ['options', 'ttl'])->literal);
    }

    public function testInterceptLeavesASelectedPathOpenUnlessThePolicyCutsIt(): void
    {
        $policy = new \Deriver\Deriver\Evaluator\Search\Exploration(id: 'stop', version: '1', before: static fn (): \Deriver\Deriver\Evaluator\Search\Decision => \Deriver\Deriver\Evaluator\Search\Decision::Cut);
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget(), $policy));
        $source = new SourceRef('s', 'f.php', 0, 1);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $select = new FieldSelection($engine);
        self::assertNull($select->intercept($frame, [], 8));
        $stopped = $select->intercept($frame, [new Instruction('w', 'array-set', $source, 'write', ['a', 'k', 'v'])], 8);
        self::assertSame('POLICY_CUT', $stopped?->attributes['reason']);
    }
}
