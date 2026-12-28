<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Docker\Docker;
use Testcontainers\Container\StartedGenericContainer;

class StartedRdbmsContainer extends StartedGenericContainer
{
    public function __construct(
        string $id,
        private readonly string $pdoDriver,
        private readonly string $doctrineScheme,
        private readonly int $databasePort,
        private readonly string $databaseName,
        private readonly string $username,
        private readonly string $password,
        ?Docker $dockerClient = null,
    ) {
        parent::__construct($id, $dockerClient);
    }

    public function getDatabaseName(): string
    {
        return $this->databaseName;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function getPdoDsn(): string
    {
        return sprintf(
            '%s:host=%s;port=%d;dbname=%s',
            $this->pdoDriver,
            $this->getHost(),
            $this->getMappedPort($this->databasePort),
            $this->databaseName,
        );
    }

    public function getDoctrineDatabaseUrl(): string
    {
        return sprintf(
            '%s://%s:%s@%s:%d/%s',
            $this->doctrineScheme,
            rawurlencode($this->username),
            rawurlencode($this->password),
            $this->getHost(),
            $this->getMappedPort($this->databasePort),
            rawurlencode($this->databaseName),
        );
    }
}
