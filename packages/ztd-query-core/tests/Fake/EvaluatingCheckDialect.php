<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Dialect that answers its own question: it evaluates conditions such as `qty > 0` against the rows the store holds
 * when the question is phrased, and has the connection answer the phrased question with the result.
 */
final class EvaluatingCheckDialect implements CheckConstraintDialect
{
    /**
     * Binds the rows the conditions are evaluated against and the connection that answers.
     */
    public function __construct(private readonly ShadowStore $store, private readonly FakeConnection $connection)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function checkQuery(string $tableName, array $checks): string
    {
        $rows = array_values($this->store->get($tableName));
        $first = null;
        foreach ($rows as $row) {
            foreach (array_keys($checks) as $rank => $key) {
                if ($this->breaks($checks[$key], $row) && ($first === null || $rank < $first[0])) {
                    $first = [$rank, $key];
                }
            }
        }
        $sql = 'ASK ' . $tableName . ' ' . json_encode($rows);
        $this->connection->addResult($sql, [['broken' => $first[1] ?? null]]);

        return $sql;
    }

    /**
     * {@inheritDoc}
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered): SimulationException
    {
        return new CheckViolationException($sql, $tableName, $check->name ?? '', ($altered ? 'altered ' : 'broken ') . ($check->name ?? ''), 'HY000', 3819);
    }

    /**
     * Answers whether a row makes a condition `<column> <operator> <integer>` false; NULL keeps it.
     *
     * @param array<string, mixed> $row
     */
    public function breaks(CheckConstraint $check, array $row): bool
    {
        if (preg_match('/^(\w+)\s*(>=|<=|<>|>|<)\s*(-?\d+)$/', $check->expression, $match) !== 1) {
            return false;
        }
        $value = $row[$match[1]] ?? null;
        if (!is_int($value)) {
            return false;
        }
        $bound = (int) $match[3];

        return !match ($match[2]) {
            '>=' => $value >= $bound,
            '<=' => $value <= $bound,
            '<>' => $value !== $bound,
            '>' => $value > $bound,
            '<' => $value < $bound,
        };
    }
}
