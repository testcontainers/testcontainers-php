<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Testcontainers\Container\StartedGenericContainer;
use Testcontainers\Container\TestContainer;

interface RdbmsContainer extends TestContainer
{
    /**
     * @return StartedRdbmsContainer
     */
    public function start(): StartedGenericContainer;

    public function withDatabaseName(string $databaseName): static;

    public function withUsername(string $username): static;

    public function withPassword(string $password): static;

    public function getDatabaseName(): ?string;

    public function getUsername(): ?string;

    public function getPassword(): ?string;

    public function getTestQueryString(): string;
}
