<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Docker\Docker;
use InvalidArgumentException;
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
            $this->getDatabaseHost(),
            $this->getMappedPort($this->databasePort),
            $this->escapePdoDatabaseName(),
        );
    }

    public function getDoctrineDatabaseUrl(): string
    {
        return sprintf(
            '%s://%s:%s@%s:%d/%s',
            $this->doctrineScheme,
            rawurlencode($this->username),
            rawurlencode($this->password),
            $this->getDatabaseHost(),
            $this->getMappedPort($this->databasePort),
            rawurlencode($this->databaseName),
        );
    }

    private function getDatabaseHost(): string
    {
        $host = $this->getHost();

        if ($this->pdoDriver === 'mysql' && $host === 'localhost') {
            return '127.0.0.1';
        }

        return $host;
    }

    private function escapePdoDatabaseName(): string
    {
        if ($this->pdoDriver === 'mysql') {
            return str_replace(';', ';;', $this->databaseName);
        }

        if ($this->pdoDriver === 'pgsql') {
            if (str_contains($this->databaseName, ';')) {
                throw new InvalidArgumentException(sprintf(
                    'Database name "%s" cannot be used in a PostgreSQL PDO DSN because it contains a semicolon.',
                    $this->databaseName,
                ));
            }

            if (preg_match("/[\\s'\\\\]/", $this->databaseName) === 1) {
                return "'" . addcslashes($this->databaseName, "\\'") . "'";
            }
        }

        return $this->databaseName;
    }
}
