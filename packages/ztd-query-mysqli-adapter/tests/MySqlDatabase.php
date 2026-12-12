<?php

declare(strict_types=1);

namespace Tests;

use Container\Endpoint;
use mysqli;

/**
 * Each test owns a fresh database on the shared MySQL server.
 */
final class MySqlDatabase
{
    /**
     * Connection settings for this test's database.
     */
    public readonly Endpoint $endpoint;

    private readonly mysqli $admin;

    /**
     * Keep a separate connection so the test can close or change its own connections.
     */
    public function __construct()
    {
        $server = MySqlServer::endpoint();
        $this->admin = new mysqli($server->host, $server->username, $server->password, $server->database, $server->port);
        $name = 'ztd_' . bin2hex(random_bytes(8));
        $this->admin->query("CREATE DATABASE `{$name}`");
        $this->endpoint = new Endpoint($server->driver, $server->host, $server->port, $name, $server->username, $server->password);
    }

    /**
     * Remove only the database created for this test.
     */
    public function drop(): void
    {
        $this->admin->query("DROP DATABASE `{$this->endpoint->database}`");
        $this->admin->close();
    }
}
