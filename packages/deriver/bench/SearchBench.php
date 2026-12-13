<?php

declare(strict_types=1);

namespace Bench;

use Deriver\Deriver;
use Deriver\Deriver\Candidate\CandidateCollection;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PhpBench\Attributes as Bench;
use RuntimeException;

#[Bench\Iterations(5)]
#[Bench\Revs(5)]
#[Bench\OutputTimeUnit('microseconds')]
final class SearchBench
{
    private Sources $input;
    private DeriverConfig $config;
    private Deriver $program;
    private CandidateCollection $result;
    private string $query;
    private int $expected;

    /** @return iterable<string, array{rules: int}> */
    public function rules(): iterable
    {
        foreach ([0, 10, 100, 1000] as $count) {
            yield "unrelated-$count" => ['rules' => $count];
        }
    }

    /** @return iterable<string, array{owners: int}> */
    public function owners(): iterable
    {
        foreach ([20, 100, 500] as $count) {
            yield "owners-$count" => ['owners' => $count];
        }
    }

    /** @param array{rules: int} $params */
    public function configure(array $params): void
    {
        $rules = [];
        for ($i = 0; $i < $params['rules']; $i++) {
            $rules[] = new MicroEvaluator("unused.$i", '1', EvaluationOperation::Function, "unused$i", static fn () => throw new RuntimeException('An unrelated model was opened.'));
        }
        $rules[] = new MicroEvaluator('model', '1', EvaluationOperation::Function, 'custom', static fn (Evaluation $call): Term => $call->input(0));
        $code = '<?php function subject(){return custom(' . implode('+', range(1, 20)) . ',unusedBody());} function unusedBody(){return ignored();}';
        $this->input = new Sources([new Source('model.php', $code)]);
        $this->config = new DeriverConfig(evaluators: $rules);
        $this->query = 'subject#return';
        $this->expected = 210;
    }

    /** @param array{owners: int} $params */
    public function locate(array $params): void
    {
        $code = "<?php\n";
        for ($i = 0; $i < $params['owners']; $i++) {
            $code .= "function f$i(){\n    sink($i);\n}\n";
        }
        $this->program = Deriver::prepare(new Sources([new Source('sites.php', $code)]));
        $this->expected = $params['owners'] - 1;
        $this->query = 'sites.php:' . ($this->expected * 3 + 3) . ':5#argument(0)';
        $this->result = $this->program->derive($this->query);
        $this->verify();
    }

    public function warm(): void
    {
        $this->benchPreparation();
        $this->result = $this->program->derive($this->query);
        $this->verify();
    }

    public function verify(): void
    {
        if ($this->result->interrupted || count($this->result) !== 1 || $this->result[0]->result !== $this->expected || isset($this->result->statistics->expandedBodies['unusedBody'])) {
            throw new RuntimeException('A search benchmark returned unexpected results or opened an unused input.');
        }
    }

    #[Bench\ParamProviders('rules')]
    #[Bench\BeforeMethods('configure')]
    #[Bench\Groups(['preparation'])]
    public function benchPreparation(): void
    {
        $this->program = Deriver::prepare($this->input, $this->config);
    }

    #[Bench\ParamProviders('rules')]
    #[Bench\BeforeMethods(['configure', 'warm'])]
    #[Bench\AfterMethods('verify')]
    #[Bench\Groups(['model-lookup'])]
    public function benchModelLookup(): void
    {
        $this->result = $this->program->derive($this->query);
    }

    #[Bench\ParamProviders('owners')]
    #[Bench\BeforeMethods('locate')]
    #[Bench\AfterMethods('verify')]
    #[Bench\Groups(['position-lookup'])]
    public function benchPositionLookup(): void
    {
        $this->result = $this->program->derive($this->query);
    }
}
