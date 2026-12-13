<?php

declare(strict_types=1);

namespace Tests\Fake;

/**
 * Hands out simulated MySQL connections and keeps them, so a test can count reconnections and read what each received.
 */
final class SimulatedMySqlServer
{
    /**
     * Connections opened so far, in order.
     *
     * @var list<SimulatedMySqlConnection>
     */
    public array $connections = [];

    /**
     * Opens a new connection, as the equivalence target's connector does.
     */
    public function connect(): SimulatedMySqlConnection
    {
        $connection = new SimulatedMySqlConnection();
        $this->connections[] = $connection;
        return $connection;
    }
}
