<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\Term;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use SqlCatalog\Core\Text\Origin;

/**
 * Where an unresolved part of a derived value comes from, and how to write it.
 *
 * The origin is read from the reason the deriver gives for the dependency it
 * stopped at. When a value depends on several, the one that matters most to a
 * reader wins: external input before a parameter, a parameter before a call.
 *
 * @visibility public
 *
 * @example Reading the origin of a request parameter
 *     $get = new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::Reference, 'global:_GET', attributes: ['reason' => 'EXTERNAL_INPUT']);
 *     $read = new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::ArrayRead, operands: [$get, \Deriver\Deriver\Evaluator\Term::constant('id')]);
 *     (new \SqlCatalog\Core\Analysis\Term\Origins())->origin($read) // => \SqlCatalog\Core\Text\Origin::External
 *     (new \SqlCatalog\Core\Analysis\Term\Origins())->expression($read) // => "\$_GET['id']"
 */
final class Origins
{
    /**
     * The PHP superglobals a request controls.
     */
    private const SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_COOKIE', '_SERVER', '_FILES', '_ENV', 'GLOBALS'];

    /**
     * The functions whose result is runtime input.
     */
    private const INPUT_FUNCTIONS = ['getenv', 'filter_input', 'filter_input_array', 'file_get_contents', 'fgets', 'fread', 'readline', 'getallheaders', 'apache_request_headers', 'stream_get_contents'];

    /**
     * The order in which origins are preferred when a value depends on several.
     */
    private const RANK = ['external', 'parameter', 'property', 'call', 'loop', 'budget', 'branch', 'unresolved', 'unreached'];

    /**
     * The origin that matters most among the dependencies of a value.
     */
    public function origin(Term $term): Origin
    {
        if ($this->castsAway($term)) {
            return Origin::Call;
        }
        $best = $this->own($term);
        if ($best === Origin::External) {
            return $best;
        }
        foreach ($term->operands as $operand) {
            if ($operand->kind === TermKind::Constant) {
                continue;
            }
            $found = $this->origin($operand);
            if ($best === null || array_search($found->value, self::RANK, true) < array_search($best->value, self::RANK, true)) {
                $best = $found;
            }
        }

        return $best ?? Origin::Unresolved;
    }

    /**
     * The origin a term states itself, or null when it only passes on its operands'.
     */
    public function own(Term $term): ?Origin
    {
        $name = is_string($term->literal) ? $term->literal : '';
        if ($term->kind === TermKind::Reference && str_starts_with($name, 'global:')) {
            return in_array(substr($name, 7), self::SUPERGLOBALS, true) ? Origin::External : Origin::Unresolved;
        }
        if (in_array($term->kind, [TermKind::Call, TermKind::Operation, TermKind::Intrinsic], true) && in_array($this->functionName($term), self::INPUT_FUNCTIONS, true)) {
            return Origin::External;
        }
        $reason = $term->attributes['reason'] ?? null;

        return match (true) {
            $term->kind === TermKind::Reference && $reason === 'EXTERNAL_INPUT' && str_starts_with($name, '$') => Origin::Parameter,
            $term->kind === TermKind::Recurrence || $reason === 'LOOP_DEPENDENCY' => Origin::Loop,
            in_array($reason, ['UNINITIALIZED_PROPERTY', 'EXTERNAL_STATE'], true) => Origin::Property,
            in_array($reason, ['MISSING_SOURCE', 'UNKNOWN_EFFECT', 'UNRESOLVED_DISPATCH', 'UNSUPPORTED_OPERATION', 'MISSING_CONSTANT'], true) => Origin::Call,
            in_array($reason, ['DEPTH_LIMIT', 'WORK_LIMIT', 'NODE_LIMIT', 'CANDIDATE_LIMIT', 'ENUMERATION_LIMIT', 'CYCLE', 'POLICY_CUT', 'POLICY_STOP', 'DEFERRED_STATE'], true) => Origin::Budget,
            $term->kind === TermKind::Call => Origin::Call,
            default => null,
        };
    }

    /**
     * Whether the value is converted to a number or a boolean, which ends the trail of what controls it.
     */
    public function castsAway(Term $term): bool
    {
        return $term->kind === TermKind::Cast && in_array($term->literal, ['int', 'float', 'bool'], true);
    }

    /**
     * A short PHP spelling of where the value comes from.
     */
    public function expression(Term $term): ?string
    {
        $name = is_string($term->literal) ? $term->literal : '';

        return match ($term->kind) {
            TermKind::Reference => str_starts_with($name, 'global:') ? '$' . substr($name, 7) : ($name === '' ? null : $name),
            TermKind::ArrayRead => $this->element($term),
            TermKind::Call, TermKind::Operation, TermKind::Intrinsic => $this->functionName($term) === '' ? null : $this->functionName($term) . '()',
            TermKind::Cast => $this->castExpression($term),
            default => $this->firstExpression($term),
        };
    }

    /**
     * The variable a value was read from, without its sigil, when it is one.
     */
    public function variable(Term $term): ?string
    {
        $expression = $this->expression($term);

        return $expression !== null && preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $expression) === 1 ? substr($expression, 1) : null;
    }

    /**
     * The function a call or operation term stands for, in lower case and without a namespace separator prefix.
     */
    public function functionName(Term $term): string
    {
        $name = is_string($term->literal) ? $term->literal : '';
        if (str_starts_with($name, 'intrinsic:')) {
            $name = substr($name, 10);
        }

        return strtolower(ltrim($name, '\\'));
    }

    /**
     * An array element written as PHP.
     */
    public function element(Term $term): ?string
    {
        $base = isset($term->operands[0]) ? $this->expression($term->operands[0]) : null;
        $key = $term->operands[1] ?? null;
        if ($base === null) {
            return null;
        }

        return $base . '[' . ($key !== null && $key->kind === TermKind::Constant ? var_export($key->literal, true) : '…') . ']';
    }

    /**
     * A cast written as PHP.
     */
    public function castExpression(Term $term): ?string
    {
        $inner = isset($term->operands[0]) ? $this->expression($term->operands[0]) : null;

        return $inner === null ? null : '(' . (is_string($term->literal) ? $term->literal : 'mixed') . ') ' . $inner;
    }

    /**
     * The spelling of the first operand that has one.
     */
    public function firstExpression(Term $term): ?string
    {
        foreach ($term->operands as $operand) {
            $expression = $this->expression($operand);
            if ($expression !== null) {
                return $expression;
            }
        }

        return null;
    }
}
