<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\FunctionModel;

use Deriver\Deriver;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\SourceRef;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\FunctionModel\BuiltinCallModel;
use SqlCatalog\Core\Analysis\FunctionModel\ModelEvaluators;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Analysis\Term\Origins;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(ModelEvaluators::class)]
#[UsesClass(BuiltinCallModel::class)]
#[UsesClass(Registry::class)]
#[UsesClass(Domains::class)]
#[UsesClass(Origins::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class ModelEvaluatorsTest extends TestCase
{
    public function testEvaluatorsReplaceEachModelledFunction(): void
    {
        $functions = new Registry();
        $functions->register('\\App\\Table', static fn (array $arguments): Domain => Domain::literal('users'));
        $functions->register('prefix', static fn (array $arguments): Domain => Domain::literal('wp_'));

        $evaluators = (new ModelEvaluators($functions))->evaluators();

        self::assertSame(['app\\table', 'prefix'], array_map(static fn (MicroEvaluator $evaluator): string => $evaluator->name, $evaluators));
        self::assertSame(['sql-catalog.function.app\\table', 'sql-catalog.function.prefix'], array_map(static fn (MicroEvaluator $evaluator): string => $evaluator->id, $evaluators));
        self::assertSame([EvaluationOperation::Function, EvaluationOperation::Function], array_map(static fn (MicroEvaluator $evaluator): EvaluationOperation => $evaluator->operation, $evaluators));
    }

    public function testEvaluatorsTakePrecedenceOverTheSourceOfTheFunction(): void
    {
        $functions = new Registry();
        $functions->register('table_name', static fn (array $arguments): Domain => Domain::literal('users'));
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php function table_name() { return "wrong"; } function f() { return "SELECT * FROM " . table_name(); }')]));
        $deriver = $deriver->withConfig(new DeriverConfig(evaluators: (new ModelEvaluators($functions))->evaluators()));

        $result = $deriver->derive('f#return')[0]->result;

        self::assertInstanceOf(Term::class, $result);
        self::assertSame('SELECT * FROM users', (new Domains($functions))->domain($result)->soleLiteral()?->value);
    }

    public function testEvaluatorsLetTheSourceAnswerWhereTheModelDeclines(): void
    {
        $functions = new Registry();
        $functions->register('pick', static fn (array $arguments): ?Domain => ($arguments[0] ?? Domain::unknown())->soleLiteral()?->value === 'x' ? Domain::literal('X') : null);
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php function pick($value) { return "source"; } function g() { return pick("x"); } function h() { return pick("y"); }')]));
        $deriver = $deriver->withConfig(new DeriverConfig(evaluators: (new ModelEvaluators($functions))->evaluators()));

        $kept = $deriver->derive('g#return')[0]->result;

        self::assertInstanceOf(Term::class, $kept);
        self::assertSame(TermKind::Call, $kept->kind);
        self::assertSame('source', $deriver->derive('h#return')[0]->result);
    }

    public function testEvaluateKeepsTheCallWholeWithItsArguments(): void
    {
        $functions = new Registry();
        $functions->register('quote', static fn (array $arguments): ?Domain => $arguments[1] ?? null);
        $call = new Evaluation(EvaluationOperation::Function, 'quote', new SourceRef('s', 'a.php', 0, 10), static fn (int|string $key): Term => Term::constant('argument ' . $key), arguments: [0, 'name']);

        $result = (new ModelEvaluators($functions))->evaluate('quote', $call);

        self::assertNotNull($result);
        self::assertSame(TermKind::Call, $result->kind);
        self::assertSame('quote', $result->literal);
        self::assertSame([0 => 'argument 0', 'name' => 'argument name'], array_map(static fn (Term $input): mixed => $input->literal, $result->operands));
        self::assertSame(['reason' => ModelEvaluators::REASON], $result->attributes);
    }

    public function testEvaluateReadsTheArgumentsWithTheGivenConverter(): void
    {
        $functions = new Registry();
        $functions->register('upper', static fn (array $arguments): ?Domain => ($arguments[0] ?? Domain::unknown())->soleLiteral()?->value === 'ab' ? Domain::literal('AB') : null);
        $concat = new Term(TermKind::Concat, operands: [Term::constant('a'), Term::constant('b')]);
        $call = new Evaluation(EvaluationOperation::Function, 'upper', new SourceRef('s', 'a.php', 0, 10), static fn (int|string $key): Term => $concat, arguments: [0]);

        self::assertNotNull((new ModelEvaluators($functions, new Domains($functions)))->evaluate('upper', $call));
    }

    public function testEvaluateDeclinesWhenEveryModelDeclines(): void
    {
        $functions = new Registry();
        $functions->register('quote', static fn (array $arguments): ?Domain => null);
        $call = new Evaluation(EvaluationOperation::Function, 'quote', new SourceRef('s', 'a.php', 0, 10), static fn (int|string $key): Term => Term::constant(1), arguments: [0]);

        self::assertNull((new ModelEvaluators($functions))->evaluate('quote', $call));
    }

    public function testEvaluateDeclinesACallWithUnpackedArguments(): void
    {
        $functions = new Registry();
        $functions->register('quote', static fn (array $arguments): Domain => Domain::literal('x'));
        $call = new Evaluation(EvaluationOperation::Function, 'quote', new SourceRef('s', 'a.php', 0, 10), static fn (int|string $key): Term => Term::constant(1), arguments: [0], unpacked: [0]);

        self::assertNull((new ModelEvaluators($functions))->evaluate('quote', $call));
    }
}
