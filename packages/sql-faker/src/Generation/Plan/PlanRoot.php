<?php

declare(strict_types=1);

namespace SqlFaker\Generation\Plan;

/**
 * Moves what directed the rule a caller asked to begin at onto the rule a release begins at.
 *
 * A release may write the statements of one requested rule under another rule
 * that also writes other statements. Conditions on the requested rule then
 * direct that rule, combined with any it already had.
 */
final class PlanRoot
{
    /**
     * @param string $requested Rule the caller asked to begin at
     * @param string $rule Rule the release begins at
     */
    public function __construct(
        private readonly string $requested,
        private readonly string $rule,
    ) {
    }

    /**
     * Answers occurrence patterns with the requested rule's moved to the rule begun at.
     * @param array<string, non-empty-list<ProductionPattern>> $patterns Patterns directing each occurrence of a rule
     * @param ProductionPattern|null $alternative Alternative the first occurrence of the rule begun at must also take
     * @return array<string, non-empty-list<ProductionPattern>>
     */
    public function patterns(array $patterns, ?ProductionPattern $alternative): array
    {
        $existing = $patterns[$this->rule] ?? [];
        $moved = $this->requested === $this->rule ? [] : ($patterns[$this->requested] ?? []);
        unset($patterns[$this->requested]);
        $combined = [];
        foreach ([$alternative === null ? [] : [$alternative], $moved, $existing] as $source) {
            foreach ($source as $occurrence => $pattern) {
                $combined[$occurrence] = isset($combined[$occurrence]) ? ProductionPattern::allOf($combined[$occurrence], $pattern) : $pattern;
            }
        }
        ksort($combined);
        if ($combined !== []) {
            $patterns[$this->rule] = array_values($combined);
        }

        return $patterns;
    }

    /**
     * Answers recurring patterns with the requested rule's moved to the rule begun at.
     * @param array<string, ProductionPattern> $patterns Pattern directing every further occurrence of a rule
     * @return array<string, ProductionPattern>
     */
    public function recurring(array $patterns): array
    {
        if ($this->requested === $this->rule || !isset($patterns[$this->requested])) {
            return $patterns;
        }
        $moved = $patterns[$this->requested];
        unset($patterns[$this->requested]);
        $patterns[$this->rule] = isset($patterns[$this->rule]) ? ProductionPattern::allOf($patterns[$this->rule], $moved) : $moved;

        return $patterns;
    }

    /**
     * Answers scoped conditions with the requested rule's moved to the rule begun at.
     * @param array<string, RulePlan> $rules Scoped conditions by rule
     * @return array<string, RulePlan>
     */
    public function rules(array $rules): array
    {
        if ($this->requested === $this->rule || !isset($rules[$this->requested])) {
            return $rules;
        }
        $moved = $rules[$this->requested];
        unset($rules[$this->requested]);

        return (new RulePlan(rules: $rules))->withRule($this->rule, $moved)->rules;
    }
}
