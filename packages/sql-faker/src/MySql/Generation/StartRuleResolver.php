<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation;

use SqlFaker\Generation\Plan\GenerationPlan;
use SqlFaker\Generation\Plan\ProductionPattern;
use SqlFaker\Grammar\Model\Grammar;

/**
 * Resolves MySQL rule names across grammar releases.
 *
 * @visibility root
 */
final class StartRuleResolver
{
    /**
 * @param Grammar $grammar Grammar whose rule names are resolved
 */
    public function __construct(private readonly Grammar $grammar)
    {
    }

    /**
     * Answers which of this grammar's rules a requested start rule is grown from.
     *
     * MySQL renamed its top-level rules across releases, so the name a caller
     * asks for may not be the name this release declares. A request the
     * grammar knows is taken as it stands; otherwise the rule that release
     * calls the same thing is used, and a request nothing matches is handed
     * back for the derivation to report.
     *
     * @param string|null $requested Rule the caller asked for, or null for the grammar's own entry point
     *
     * @return string Rule this grammar declares
     */
    public function startSymbolFor(?string $requested): string
    {
        if ($requested === null) {
            return $this->grammar->startSymbol;
        }
        if (isset($this->grammar->ruleMap[$requested])) {
            return $requested;
        }

        return $this->fallbackFor($requested)[0];
    }

    /**
     * Answers a plan begun at the rule this grammar writes the requested statements with.
     *
     * MySQL 5.6 and 5.7 write CREATE, ALTER and DROP of every object under one
     * rule each, where later releases give tables their own rules. A request for
     * the table rule then begins at the shared rule, takes its table alternative,
     * and carries the patterns the caller put on the requested rule, so the
     * statement is the kind asked for and the caller's choices still apply.
     *
     * @template T of bool
     * @param GenerationPlan<T> $plan Plan whose start rule may be named for another release
     * @return GenerationPlan<T> Plan beginning at a rule this grammar declares
     */
    public function planFor(GenerationPlan $plan): GenerationPlan
    {
        $requested = $plan->startRule();
        if ($requested === null || isset($this->grammar->ruleMap[$requested])) {
            return $plan;
        }
        [$rule, $alternative] = $this->fallbackFor($requested);

        return $rule !== '' && isset($this->grammar->ruleMap[$rule]) ? $plan->rootedAt($rule, $alternative) : $plan;
    }

    /**
     * Answers the rule this grammar writes a request it does not declare with.
     *
     * @param string $requested Rule another release declares
     * @return array{string, ProductionPattern|null} Rule this grammar declares, or the request when nothing matches, and the alternative of that rule writing the requested statements
     */
    public function fallbackFor(string $requested): array
    {
        $fallbacks = [
            'select_stmt' => ['select', null],
            'insert_stmt' => ['insert', null],
            'update_stmt' => ['update', null],
            'delete_stmt' => ['delete', null],
            'create_table_stmt' => ['create', ProductionPattern::containing('TABLE_SYM')],
            'alter_table_stmt' => ['alter', ProductionPattern::containing('TABLE_SYM')],
            'drop_table_stmt' => ['drop', ProductionPattern::containing('table_or_tables')],
            'simple_statement' => ['statement', null],
            'simple_statement_or_begin' => [$this->grammar->startSymbol, null],
        ];
        [$fallback, $alternative] = $fallbacks[$requested] ?? [$requested, null];

        return isset($this->grammar->ruleMap[$fallback]) ? [$fallback, $alternative] : [$requested, null];
    }
}
