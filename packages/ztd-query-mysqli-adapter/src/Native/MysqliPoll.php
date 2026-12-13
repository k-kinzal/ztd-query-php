<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Native;

use Closure;
use mysqli;

/**
 * Polls the native connections behind proxies, and answers with the proxies.
 *
 * A proxy that is not itself connected cannot be polled: the native connection it
 * wraps is polled in its place, and the proxy is put back where that connection
 * is reported ready, in error, or rejected.
 */
final class MysqliPoll
{
    /**
     * @var array<int, mysqli>
     */
    private array $links = [];

    /**
     * @param Closure(mysqli): mysqli $native Resolves a link to the connection to poll.
     */
    public function __construct(private readonly Closure $native)
    {
    }

    /**
     * Poll the native connections behind the links, as mysqli::poll() does.
     *
     * @param array<mixed, mixed>|null $read
     * @param array<mixed, mixed>|null $error
     * @param array<mixed, mixed> $reject
     * @param-out mixed $read
     * @param-out mixed $error
     * @param-out mixed $reject
     */
    public function poll(?array &$read, ?array &$error, array &$reject, int $seconds, int $microseconds): int|false
    {
        $nativeRead = $this->resolve($read);
        $nativeError = $this->resolve($error);
        $nativeReject = [];
        $ready = mysqli::poll($nativeRead, $nativeError, $nativeReject, $seconds, $microseconds);
        $read = is_array($nativeRead) ? $this->restore($nativeRead) : $nativeRead;
        $error = is_array($nativeError) ? $this->restore($nativeError) : $nativeError;
        $reject = is_array($nativeReject) ? $this->restore($nativeReject) : $nativeReject;

        return $ready;
    }

    /**
     * Replace every link with the native connection to poll, remembering which link it stands for.
     *
     * @param array<mixed, mixed>|null $links
     * @return array<mixed, mixed>|null
     */
    public function resolve(?array $links): ?array
    {
        if ($links === null) {
            return null;
        }
        $resolved = [];
        foreach ($links as $key => $link) {
            if ($link instanceof mysqli) {
                $connection = ($this->native)($link);
                $this->links[spl_object_id($connection)] = $link;
                $link = $connection;
            }
            $resolved[$key] = $link;
        }

        return $resolved;
    }

    /**
     * Put back the link each polled native connection stands for.
     *
     * @param array<mixed, mixed> $connections
     * @return array<mixed, mixed>
     */
    public function restore(array $connections): array
    {
        $restored = [];
        foreach ($connections as $key => $connection) {
            $restored[$key] = is_object($connection) ? ($this->links[spl_object_id($connection)] ?? $connection) : $connection;
        }

        return $restored;
    }
}
