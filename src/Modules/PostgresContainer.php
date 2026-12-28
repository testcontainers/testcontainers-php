<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

/**
 * @extends GenericContainer<StartedRdbmsContainer>
 */
class PostgresContainer extends GenericContainer implements RdbmsContainer
{
    public function __construct(
        string $version = 'latest',
        public string $username = 'test',
        public string $password = 'test',
        public string $database = 'test'
    ) {
        parent::__construct('postgres:' . $version);
        $this->withExposedPorts(5432);
        $this->withEnvironment([
            'POSTGRES_USER' => $this->username,
            'POSTGRES_PASSWORD' => $this->password,
            'POSTGRES_DB' => $this->database,
        ]);
        $this->withWait(new WaitForExec(["pg_isready", "-h", "127.0.0.1", "-U", $this->username]));
    }

    public function start(): StartedRdbmsContainer
    {
        return parent::start();
    }

    public function withDatabaseName(string $databaseName): static
    {
        $this->database = $databaseName;
        $this->withEnvironment(['POSTGRES_DB' => $databaseName]);

        return $this;
    }

    public function withUsername(string $username): static
    {
        $this->username = $username;
        $this->withEnvironment(['POSTGRES_USER' => $username]);

        return $this;
    }

    public function withPassword(string $password): static
    {
        $this->password = $password;
        $this->withEnvironment(['POSTGRES_PASSWORD' => $password]);

        return $this;
    }

    public function getDatabaseName(): string
    {
        return $this->database;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function getTestQueryString(): string
    {
        return 'SELECT 1';
    }

    protected function createStartedContainer(string $id): StartedRdbmsContainer
    {
        return new StartedRdbmsContainer(
            $id,
            pdoDriver: 'pgsql',
            doctrineScheme: 'postgresql',
            databasePort: 5432,
            databaseName: $this->database,
            username: $this->username,
            password: $this->password,
            dockerClient: $this->dockerClient,
        );
    }

    /**
     * @deprecated Use withUsername() instead.
     */
    public function withPostgresUser(string $username): static
    {
        return $this->withUsername($username);
    }

    /**
     * @deprecated Use withPassword() instead.
     */
    public function withPostgresPassword(string $password): static
    {
        return $this->withPassword($password);
    }

    /**
     * @deprecated Use withDatabaseName() instead.
     */
    public function withPostgresDatabase(string $database): static
    {
        return $this->withDatabaseName($database);
    }
}
