<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Docker\API\Model\ContainersCreatePostBody;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

/**
 * @extends GenericContainer<StartedRdbmsContainer>
 */
class PostgresContainer extends GenericContainer implements RdbmsContainer
{
    public function __construct(
        string $version = 'latest',
        public readonly string $username = 'test',
        public readonly string $password = 'test',
        public readonly string $database = 'test'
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

    public function withDatabaseName(string $databaseName): static
    {
        $this->withEnvironment(['POSTGRES_DB' => $databaseName]);

        return $this;
    }

    public function withUsername(string $username): static
    {
        $this->withEnvironment(['POSTGRES_USER' => $username]);

        return $this;
    }

    public function withPassword(string $password): static
    {
        $this->withEnvironment(['POSTGRES_PASSWORD' => $password]);

        return $this;
    }

    public function getDatabaseName(): string
    {
        return $this->env['POSTGRES_DB'] ?? $this->database;
    }

    public function getUsername(): string
    {
        return $this->env['POSTGRES_USER'] ?? $this->username;
    }

    public function getPassword(): string
    {
        return $this->env['POSTGRES_PASSWORD'] ?? $this->password;
    }

    public function getTestQueryString(): string
    {
        return 'SELECT 1';
    }

    protected function createStartedContainer(string $id, ContainersCreatePostBody $containerConfig): StartedRdbmsContainer
    {
        $env = self::parseEnvironment($containerConfig);

        return new StartedRdbmsContainer(
            $id,
            pdoDriver: 'pgsql',
            doctrineScheme: 'postgresql',
            databasePort: 5432,
            databaseName: $env['POSTGRES_DB'] ?? $this->database,
            username: $env['POSTGRES_USER'] ?? $this->username,
            password: $env['POSTGRES_PASSWORD'] ?? $this->password,
            dockerClient: $this->dockerClient,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function parseEnvironment(ContainersCreatePostBody $containerConfig): array
    {
        $env = [];
        foreach ($containerConfig->getEnv() ?? [] as $entry) {
            if (!str_contains($entry, '=')) {
                unset($env[$entry]);
                continue;
            }

            $parts = explode('=', $entry, 2);
            $env[$parts[0]] = $parts[1] ?? '';
        }

        return $env;
    }

    /**
     * @deprecated Use withUsername() instead.
     */
    public function withPostgresUser(string $username): self
    {
        return $this->withUsername($username);
    }

    /**
     * @deprecated Use withPassword() instead.
     */
    public function withPostgresPassword(string $password): self
    {
        return $this->withPassword($password);
    }

    /**
     * @deprecated Use withDatabaseName() instead.
     */
    public function withPostgresDatabase(string $database): self
    {
        return $this->withDatabaseName($database);
    }
}
