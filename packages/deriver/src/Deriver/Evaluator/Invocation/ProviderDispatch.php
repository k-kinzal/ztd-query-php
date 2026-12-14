<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Invocation;

use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchTarget;
use Deriver\Deriver\Evaluator\Call\Provider\Resolution;
use Deriver\Deriver\Evaluator\Declaration\Declarations;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Evidence\EvidenceKind;
use Deriver\Deriver\Evaluator\Micro\Request;
use Deriver\Deriver\Evaluator\Scalar\Operations;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Search\Interruption;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Exception\EvaluationContractException;

/**
 * Resolves one receiver alternative before opening the dependency it selects.
 * Forward calls, caller discovery, state reads and target queries use this same relation.
 * @visibility parent
 */
final class ProviderDispatch
{
    /**
     * Binds the lazy argument handle to the query that requested the call.
     */
    public function __construct(private readonly Evaluator $engine)
    {
    }

    /**
     * @param callable(string, ?Term, ?Term): Term $dependency Work to perform for each target
     */
    public function apply(Frame $frame, Instruction $call, int $depth, string $method, string $fallback, ?Term $receiver, callable $dependency, ?string $requested = null): Term
    {
        $context = $this->engine->context;
        $static = $call->operation === 'invoke-static';
        $object = $static ? Term::constant(explode('::', $fallback)[0]) : $receiver;
        if ($object === null || $context->evaluators->dispatch === []) {
            return $dependency($fallback, $receiver, null);
        }
        $request = new Request($this->engine, $frame, $call, $depth, $fallback);
        $description = $this->describe($request, $object, $method, $static);
        $resolutions = $this->resolve($description);
        if ($context->stopReason !== null) {
            return $context->reference($frame, $method, $call->source, reason: $context->stopReason, kind: TermKind::Deferred);
        }
        if ($requested !== null && !$this->matches($requested, $method, $fallback, $resolutions)) {
            return new Term(TermKind::Choice);
        }
        if ($resolutions === []) {
            return $dependency($fallback, $receiver, null);
        }
        $branches = [];
        $guards = [];
        $selector = $frame->identity . ':dispatch:' . $call->id;
        $closed = false;
        foreach ($resolutions as [$resolution, $targets, $inputs]) {
            $closed = $closed || $resolution->exhaustive;
            foreach ($targets as $target) {
                $guards[] = [$selector => $target->symbol];
                $branches[] = fn (): Term => $this->selected($inputs, $resolution, $target, $receiver, $dependency);
            }
        }
        if (!$closed) {
            if ($fallback !== '' && !str_starts_with($fallback, '::') && !in_array([$selector => $fallback], $guards, true)) {
                $guards[] = [$selector => $fallback];
                $branches[] = static fn (): Term => $dependency($fallback, $receiver, null);
            }
            $guards[] = [$selector => ''];
            $branches[] = static fn (): Term => $context->reference($frame, $method, $call->source, reason: 'UNRESOLVED_DISPATCH');
        }
        return $context->controller->choose($context, $frame, 'dispatch', $branches, $guards);
    }

    /**
     * Rejects unrelated sites admitted by conservative reverse discovery.
     * @param list<array{Resolution, list<DispatchTarget>, list<Term>}> $resolutions Scoped dispatch facts
     */
    public function matches(string $requested, string $method, string $fallback, array $resolutions): bool
    {
        foreach ($resolutions as [$resolution]) {
            foreach ($resolution->targets as $symbol) {
                if (strcasecmp($requested, $symbol) === 0) {
                    return true;
                }
            }
        }
        $name = explode('::', $requested)[1] ?? null;
        return strcasecmp($requested, $fallback) === 0 || $name !== null && ($method === '' || strcasecmp($name, $method) === 0) && $this->engine->context->index->compatible($fallback, $requested);
    }

    /**
     * Supplies lexical and invocation context without executing argument expressions.
     */
    public function describe(Request $request, Term $receiver, string $method, bool $static): DispatchRequest
    {
        $frame = $request->frame;
        $entry = $frame;
        while ($entry->origin !== null) {
            $entry = $entry->origin->frame;
        }
        $arguments = [];
        foreach ($request->instruction()->arguments as $position => $argument) {
            $arguments[] = $argument->name ?? $position;
        }
        $context = $this->engine->context;
        return new DispatchRequest($receiver, $method, $static, $request->source(), $context->configuration->target, $frame->graph->body->symbol, $entry->graph->body->symbol, $frame->identity, new Declarations($context->index->program), $arguments, $request->input(...));
    }

    /**
     * A complete binding requires a stated assumption and an unambiguous owner.
     * An unknown predicate cannot close an implementation set by itself.
     * @return list<array{Resolution, list<DispatchTarget>, list<Term>}> Applicable alternatives, contracts and input dependencies
     * @throws EvaluationContractException If providers assert conflicting worlds or invalid targets
     */
    public function resolve(DispatchRequest $request): array
    {
        $context = $this->engine->context;
        $results = [];
        $closed = false;
        foreach ($context->evaluators->providersFor($request->method) as $provider) {
            if ($context->work() !== null) {
                break;
            }
            $attempt = clone $request;
            $decision = $provider->resolve($attempt);
            if (!$decision->exhaustive && $decision->targets === [] && $decision->assumptions === []) {
                continue;
            }
            if ($closed || $decision->exhaustive && ($results !== [] || $decision->assumptions === [] || in_array('', array_map(static fn (string $value): string => trim($value, " \n\r\t\v\x00"), $decision->assumptions), true))) {
                throw new EvaluationContractException('An exhaustive dispatch binding must supply assumptions and be the only matching provider.');
            }
            $closed = $decision->exhaustive;
            $targets = [];
            $uncertain = false;
            foreach ($attempt->inputs() as $input) {
                $uncertain = $uncertain || (new Interruption())->reason($input) !== null;
            }
            foreach ($decision->targets as $target) {
                if (trim($target->symbol, " \n\r\t\v\x00") === '') {
                    throw new EvaluationContractException('Dispatch targets require a nonempty symbol.');
                }
                $truth = $target->condition === null ? true : (new Operations())->truth($target->condition);
                if ($truth !== false) {
                    $targets[] = $target;
                    $uncertain = $uncertain || $truth === null;
                }
            }
            $resolution = new Resolution($provider->id(), $provider->version(), $request->owner, $request->context, $request->source, array_column($targets, 'symbol'), $closed && !$uncertain, $decision->assumptions, array_keys($attempt->inputs()));
            $context->resolutions[] = $resolution;
            $results[] = [$resolution, $targets, array_values($attempt->inputs())];
        }
        return $results;
    }

    /**
     * @param list<Term> $inputs Demanded arguments of this provider
     * @param callable(string, ?Term, ?Term): Term $dependency Only the demanded return, argument or effect
     */
    public function selected(array $inputs, Resolution $resolution, DispatchTarget $target, ?Term $receiver, callable $dependency): Term
    {
        $value = $dependency($target->symbol, $target->receiver ?? $receiver, null);
        if ($target->condition !== null) {
            $inputs[] = $target->condition;
        }
        $provenance = $this->engine->context->provenance;
        $value = $provenance->operation($value, $inputs, 'dispatch');
        return $provenance->wrap($value, EvidenceKind::Dispatch, $resolution->source, [
            'id' => $resolution->provider, 'version' => $resolution->version, 'callee' => $target->symbol,
            'caller' => $resolution->owner, 'exhaustive' => $resolution->exhaustive, 'context' => $resolution->context,
        ]);
    }
}
