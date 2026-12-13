<?php

declare(strict_types=1);

namespace Deriver\Deriver\Candidate;

use ArrayAccess;
use ArrayIterator;
use Countable;
use Deriver\Deriver\Candidate;
use IteratorAggregate;
use OutOfBoundsException;
use RuntimeException;

/**
 * The read-only candidate set for one observation.
 * @implements ArrayAccess<int, Candidate>
 * @implements IteratorAggregate<int, Candidate>
 * @example Counting an empty candidate set
 *     (new \Deriver\Deriver\Candidate\CandidateCollection([], new \Deriver\Deriver\Candidate\ResultRef('r')))->count() // => 0
 * @visibility public
 */
final class CandidateCollection implements ArrayAccess, Countable, IteratorAggregate
{
    /**
     * @param list<Candidate> $candidates
     */
    public function __construct(
        private readonly array $candidates,
        public readonly ResultRef $reference,
        public readonly Statistics $statistics = new Statistics(),
        public readonly bool $interrupted = false,
        public readonly ExplorationReport $exploration = new ExplorationReport(),
    ) {
    }

    /**
     * Tests whether an integer offset identifies a candidate.
     * @param mixed $offset Offset supplied through ArrayAccess
     */
    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && isset($this->candidates[$offset]);
    }

    /**
     * Returns a candidate by its zero-based integer offset.
     * @param mixed $offset Offset supplied through ArrayAccess
     * @throws OutOfBoundsException If the offset is not an integer or has no candidate
     */
    public function offsetGet(mixed $offset): Candidate
    {
        if (!is_int($offset) || !isset($this->candidates[$offset])) {
            throw new OutOfBoundsException('No candidate at the supplied offset; use an existing integer offset.');
        }
        return $this->candidates[$offset];
    }

    /**
     * @throws RuntimeException Candidate collections cannot be changed
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new RuntimeException('CandidateCollection is read-only.');
    }

    /**
     * @throws RuntimeException Candidate collections cannot be changed
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new RuntimeException('CandidateCollection is read-only.');
    }

    /**
     * Returns the number of concrete and partial candidate records.
     */
    public function count(): int
    {
        return count($this->candidates);
    }

    /**

     * @return ArrayIterator<int, Candidate>

     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->candidates);
    }

    /**
     * Selects published candidates while keeping the original query's work and coverage.
     * @param callable(Candidate): bool $accept Predicate over complete candidate records
     */
    public function filter(callable $accept): self
    {
        return new self(array_values(array_filter($this->candidates, $accept)), $this->reference, $this->statistics, $this->interrupted, $this->exploration);
    }

    /**
     * Filters derivations by a caller without choosing between remaining values.
     */
    public function forCaller(string $caller): self
    {
        return $this->filterEvidence(static fn (Alternative $proof): bool => $proof->matchesCaller($caller));
    }

    /**
     * Keeps selected derivations of equal answers and removes answers with no remaining proof.
     * @param callable(Alternative): bool $accept Predicate over individual proofs
     */
    public function filterEvidence(callable $accept): self
    {
        $candidates = [];
        foreach ($this->candidates as $candidate) {
            $evidence = array_values(array_filter($candidate->evidence, $accept));
            if ($evidence !== []) {
                $candidates[] = $candidate->withEvidence($evidence);
            }
        }
        return new self($candidates, $this->reference, $this->statistics, $this->interrupted, $this->exploration);
    }
}
