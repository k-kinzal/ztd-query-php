<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\TextPattern;

/**
 * One statement text a call site can send, with every set of values found for it.
 *
 * @visibility public
 *
 * @example Merging the values two executions send with the same text
 *     $site = new \SqlCatalog\Core\Catalog\CallSite('a.php', 3, 'run', 'pdo.prepare');
 *     $pattern = \SqlCatalog\Core\Text\TextPattern::fromText('SELECT ?');
 *     $one = new \SqlCatalog\Core\Analysis\StatementRecord($site, 'a.php:3', $pattern, bindings: [new \SqlCatalog\Core\Analysis\BindingSet([\SqlCatalog\Core\Evaluation\Domain::literal(1)], [])]);
 *     $two = new \SqlCatalog\Core\Analysis\StatementRecord($site, 'a.php:3', $pattern, bindings: [new \SqlCatalog\Core\Analysis\BindingSet([\SqlCatalog\Core\Evaluation\Domain::literal(2)], [])]);
 *     count($one->absorb($two)->bindings) // => 2
 */
final class StatementRecord
{
    /**
     * Placeholders written as `?`, `:name` or `$1`.
     */
    public const STYLE_SQL = 'sql';

    /**
     * Placeholders a library formats values into, written as `%s`, `%d` or `%1$s`.
     */
    public const STYLE_FORMAT = 'format';

    /**
     * @param string $siteKey Identifies the call site among those that share a file and line
     * @param StatementKind|null $kind The kind the call implies, or null to read it from the text
     * @param bool $combined Whether alternatives were combined without knowing which go together
     * @param list<string> $through The functions followed to reach the call
     * @param bool $truncated Whether a limit cut the search short
     * @param list<BindingSet> $bindings Every set of values found for this text; empty when nothing is bound
     * @param string $style How the text writes its placeholders
     */
    public function __construct(
        public readonly CallSite $site,
        public readonly string $siteKey,
        public readonly TextPattern $pattern,
        public readonly ?StatementKind $kind = null,
        public readonly bool $combined = false,
        public readonly array $through = [],
        public readonly bool $truncated = false,
        public readonly array $bindings = [],
        public readonly string $style = self::STYLE_SQL,
    ) {
    }

    /**
     * The key under which records of the same text at the same call site merge.
     */
    public function key(): string
    {
        return $this->siteKey . "\x1f" . $this->pattern->signature();
    }

    /**
     * This record with the value sets and flags of another record of the same text.
     */
    public function absorb(self $other): self
    {
        $bindings = [];
        foreach (array_merge($this->bindings, $other->bindings) as $set) {
            $bindings[$set->signature()] ??= $set;
        }

        return new self(
            $this->site,
            $this->siteKey,
            $this->pattern,
            $this->kind ?? $other->kind,
            $this->combined || $other->combined,
            $this->through === [] ? $other->through : $this->through,
            $this->truncated || $other->truncated,
            array_values($bindings),
            $this->style === self::STYLE_FORMAT || $other->style === self::STYLE_FORMAT ? self::STYLE_FORMAT : self::STYLE_SQL,
        );
    }
}
