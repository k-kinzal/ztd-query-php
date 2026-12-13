<?php

declare(strict_types=1);

namespace Fuzz\Target;

/**
 * Catches the warnings a database driver raises, so that they become part of an answer rather than end the fuzz run.
 *
 * PHP-Fuzzer turns every warning into a finding. A driver warns when the server's reply
 * breaks the protocol it expects, which says nothing about the formatter; the target
 * compares what the server answered instead.
 */
final class DriverWarnings
{
    private ?string $first = null;

    /**
     * Starts catching warnings, forgetting any caught before.
     */
    public function listen(): void
    {
        $this->first = null;
        set_error_handler(function (int $level, string $message): bool {
            $this->first ??= preg_replace('/\.? PID=\d+/', '', $message) ?? $message;
            return true;
        }, E_WARNING);
    }

    /**
     * Forgets the warnings caught so far.
     */
    public function forget(): void
    {
        $this->first = null;
    }

    /**
     * Answers the first warning caught since listening or forgetting, without the process id some messages carry.
     */
    public function first(): ?string
    {
        return $this->first;
    }

    /**
     * Stops catching warnings.
     */
    public function stop(): void
    {
        restore_error_handler();
    }
}
