<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

/**
 * Exhaustive production ledger claiming all shipped MySQL 5.6–9.1 grammar productions.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class ProductionLedger
{
    /**
     * Returns every MySQL grammar production signature claimed by this platform across 5.6–9.1.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            ...Ledger\GroupA\Part01::RULES,
            ...Ledger\GroupA\Part02::RULES,
            ...Ledger\GroupA\Part03::RULES,
            ...Ledger\GroupA\Part04::RULES,
            ...Ledger\GroupA\Part05::RULES,
            ...Ledger\GroupA\Part06::RULES,
            ...Ledger\GroupA\Part07::RULES,
            ...Ledger\GroupA\Part08::RULES,
            ...Ledger\GroupA\Part09::RULES,
            ...Ledger\GroupA\Part10::RULES,
            ...Ledger\GroupB\Part11::RULES,
            ...Ledger\GroupB\Part12::RULES,
            ...Ledger\GroupB\Part13::RULES,
            ...Ledger\GroupB\Part14::RULES,
            ...Ledger\GroupB\Part15::RULES,
            ...Ledger\GroupB\Part16::RULES,
            ...Ledger\GroupB\Part17::RULES,
            ...Ledger\GroupB\Part18::RULES,
            ...Ledger\GroupB\Part19::RULES,
        ];
    }
}
