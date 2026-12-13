<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Index;

use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\FunctionNames;
use Deriver\Deriver\Evaluator\Micro\ConfiguredEvaluator;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(FunctionNames::class)]
#[Small]
final class FunctionNamesTest extends TestCase
{
    public function testResolveUsesAnAvailableGlobalFallbackOnly(): void
    {
        $call = new Instruction('f', 'invoke', new SourceRef('s', 'a', 0, 1), attributes: ['fallback' => 'strlen']);
        $program = new Index('s', []);
        self::assertSame('strlen', (new FunctionNames($program))->resolve('App\strlen', $call));
        self::assertSame('App\strlen', (new FunctionNames($program, new Evaluators(standardEvaluators: false)))->resolve('App\strlen', $call));
    }

    public function testDeclaredHonorsLocationConstraintsOnMicroEvaluators(): void
    {
        $model = new ConfiguredEvaluator('app', '1', 'function', 'app\send', static fn (): Term => Term::constant(1), path: 'a');
        $names = new FunctionNames(new Index('s', []), configuration: new EvaluatorConfig(evaluators: [$model]));
        $call = static fn (string $file): Instruction => new Instruction('f', 'invoke', new SourceRef('s', $file, 0, 1));
        self::assertTrue($names->declared('App\SEND', $call('a')));
        self::assertFalse($names->declared('App\SEND', $call('b')));
    }
}
