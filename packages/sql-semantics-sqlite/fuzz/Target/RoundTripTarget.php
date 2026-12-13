<?php

declare(strict_types=1);

namespace Fuzz\Target;

use function bin2hex;

use Error;

use function ltrim;
use function preg_match;
use function serialize;

use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\MergeClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Span;
use SqlSemantics\Statement;

use function strlen;
use function substr;

use Throwable;

/**
 * Every generated statement must be analyzed cleanly, preserve exact SQL via the CST, produce valid spans and scopes, and be deterministic.
 */
final class RoundTripTarget
{
    /**
     * The refusal SQLite Semantics documents for a statement naming a table, view, index, common table expression or
     * column with a zero-length name: SQLite accepts it, the model cannot represent it, so it is not a finding.
     */
    public const ZERO_LENGTH_NAME = 'The semantic model cannot represent a table, view, index or column with a zero-length name.';

    /**
     * Creates a round-trip fuzz verification target for a SQLite grammar release.
     */
    public function __construct(private readonly Semantics $semantics, private readonly string $grammarVersion)
    {
    }

    /**
     * Verifies CST losslessness, span and scope invariants, and analysis determinism as fuzz properties.
     */
    public function verify(string $sql, string $input): void
    {
        $context = "Grammar: {$this->grammarVersion}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}";
        if ($sql === '') {
            throw new Error("Statement generation returned an empty string\n{$context}");
        }
        try {
            try {
                $statement = $this->semantics->inspect($sql);
            } catch (AnalysisException $refusal) {
                if ($refusal->getMessage() === self::ZERO_LENGTH_NAME) {
                    return;
                }

                throw $refusal;
            }
            if ($statement->toString() !== $sql) {
                throw new Error('Lossless CST round-trip mismatch: ' . $statement->toString());
            }
            $this->assertSpansValid($statement, $sql);
            $this->assertScopesValid($statement, $sql);
            $this->assertWriteClausesValid($statement, $sql);
            $again = $this->semantics->inspect($statement->toString());
            if ($again->toString() !== $sql) {
                throw new Error('Second parse CST round-trip mismatch: ' . $again->toString());
            }
            if (serialize($statement) !== serialize($again)) {
                throw new Error('Statement analysis is not deterministic across repeated analysis.');
            }
        } catch (Throwable $failure) {
            throw new Error("Semantic round trip failed\n{$context}\nError: {$failure->getMessage()}", 0, $failure);
        }
    }

    /**
     * Checks that every source span on a statement lies within `[0, strlen($sql)]`.
     */
    public function assertSpansValid(Statement $statement, string $sql): void
    {
        $length = strlen($sql);
        foreach ($statement->tableReferences() as $ref) {
            $this->assertSpan($ref->span, $length);
        }
        foreach ($statement->columnReferences() as $ref) {
            $this->assertSpan($ref->span, $length);
        }
        foreach ($statement->parameters() as $param) {
            $this->assertSpan($param->span, $length);
        }
        foreach ($statement->schemaEffects() as $effect) {
            $this->assertSpan($effect->span, $length);
        }
        foreach ($statement->withClauses() as $with) {
            $this->assertSpan($with->span, $length);
        }
        foreach ($statement->ctes() as $cte) {
            $this->assertSpan($cte->span, $length);
            $this->assertSpan($cte->bodySpan, $length);
        }
        foreach ($statement->writeTargets() as $write) {
            $this->assertSpan($write->span, $length);
        }
        foreach ($statement->declarations() as $decl) {
            $this->assertSpan($decl->span, $length);
            foreach ($decl->columns as $col) {
                $this->assertSpan($col->span, $length);
            }
        }
        foreach ($statement->diagnostics() as $diag) {
            if ($diag->span !== null) {
                $this->assertSpan($diag->span, $length);
            }
        }
    }

    /**
     * Checks 1-based scope IDs, valid parent links, and derived-table span boundaries.
     */
    public function assertScopesValid(Statement $statement, string $sql): void
    {
        $length = strlen($sql);
        $ids = [];
        foreach ($statement->scopes() as $scope) {
            $this->assertSpan($scope->span, $length);
            if ($scope->id < 1 || isset($ids[$scope->id])) {
                throw new Error('Invalid or duplicate scope id: ' . $scope->id);
            }
            if ($scope->parentId !== null && !isset($ids[$scope->parentId])) {
                throw new Error('Scope parent id missing: ' . $scope->parentId);
            }
            if ($scope->kind === QueryScopeKind::DerivedTable) {
                $slice = ltrim(substr($sql, $scope->span->start, $scope->span->end - $scope->span->start));
                if ($slice !== '' && $slice[0] === '(') {
                    throw new Error('DerivedTable scope span must exclude enclosing parentheses: ' . $slice);
                }
            }
            $ids[$scope->id] = true;
        }
    }

    /**
     * Checks write-clause sub-spans and unified clause-body (keyword-free) boundary rules.
     */
    public function assertWriteClausesValid(Statement $statement, string $sql): void
    {
        $length = strlen($sql);
        foreach ($statement->writeClauses() as $clause) {
            $this->assertSpan($clause->span(), $length);
            if ($clause instanceof UpdateClause || $clause instanceof DeleteClause) {
                $this->assertBodySpan($clause->fromSpan, $sql, '/^(?:FROM|USING)\b/i');
                $this->assertBodySpan($clause->whereSpan, $sql, '/^WHERE\b/i');
                $this->assertBodySpan($clause->orderBySpan, $sql, '/^ORDER\s+BY\b/i');
                $this->assertBodySpan($clause->limitSpan, $sql, '/^LIMIT\b/i');
                $this->assertBodySpan($clause->returningSpan, $sql, '/^RETURNING\b/i');
            } elseif ($clause instanceof InsertClause) {
                if ($clause->querySpan !== null) {
                    $this->assertSpan($clause->querySpan, $length);
                }
                $this->assertBodySpan($clause->returningSpan, $sql, '/^RETURNING\b/i');
            } elseif ($clause instanceof MergeClause) {
                $this->assertSpan($clause->sourceSpan, $length);
                $this->assertSpan($clause->onSpan, $length);
                $this->assertBodySpan($clause->returningSpan, $sql, '/^RETURNING\b/i');
            }
        }
    }

    /**
     * Checks that a clause-body span is within bounds and excludes its leading SQL keyword.
     */
    public function assertBodySpan(?Span $span, string $sql, string $forbiddenLeadingKeywordPattern): void
    {
        if ($span === null) {
            return;
        }
        $this->assertSpan($span, strlen($sql));
        $slice = ltrim(substr($sql, $span->start, $span->end - $span->start));
        if (preg_match($forbiddenLeadingKeywordPattern, $slice) === 1) {
            throw new Error("Clause-body span included leading keyword: {$slice}");
        }
    }

    /**
     * Checks a single span's byte offsets.
     */
    public function assertSpan(Span $span, int $length): void
    {
        if ($span->start < 0 || $span->end < $span->start || $span->end > $length) {
            throw new Error("Invalid span [{$span->start}, {$span->end}) for input length {$length}.");
        }
    }
}
