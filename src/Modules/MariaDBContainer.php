<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Docker\API\Model\ContainersCreatePostBody;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

/**
 * @extends GenericContainer<StartedRdbmsContainer>
 */
class MariaDBContainer extends GenericContainer implements RdbmsContainer
{
    public function __construct(string $version = 'latest', string $mysqlRootPassword = 'root')
    {
        parent::__construct('mariadb:' . $version);
        $this->withExposedPorts(3306);
        $this->withEnvironment([
            'MARIADB_ROOT_PASSWORD' => $mysqlRootPassword,
            'MARIADB_USER' => 'test',
            'MARIADB_PASSWORD' => 'test',
            'MARIADB_DATABASE' => 'test',
        ]);
        $this->withWait(new WaitForExec([
            "mariadb-admin",
            "ping",
            "-h", "127.0.0.1",
        ], null, 15000));
    }

    public function withDatabaseName(string $databaseName): static
    {
        $this->withEnvironment(['MARIADB_DATABASE' => $databaseName]);

        return $this;
    }

    public function withUsername(string $username): static
    {
        $this->withEnvironment(['MARIADB_USER' => $username]);

        return $this;
    }

    public function withPassword(string $password): static
    {
        $this->withEnvironment(['MARIADB_PASSWORD' => $password]);

        return $this;
    }

    public function getDatabaseName(): string
    {
        return $this->env['MARIADB_DATABASE'] ?? 'test';
    }

    public function getUsername(): string
    {
        return $this->env['MARIADB_USER'] ?? 'test';
    }

    public function getPassword(): string
    {
        return $this->env['MARIADB_PASSWORD'] ?? 'test';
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
            pdoDriver: 'mysql',
            doctrineScheme: 'mysql',
            databasePort: 3306,
            databaseName: $env['MARIADB_DATABASE'] ?? 'test',
            username: $env['MARIADB_USER'] ?? 'test',
            password: $env['MARIADB_PASSWORD'] ?? 'test',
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
     * @deprecated Use withUsername() and withPassword() instead.
     */
    public function withMariaDBUser(string $username, string $password): self
    {
        return $this->withUsername($username)->withPassword($password);
    }

    /**
     * @deprecated Use withDatabaseName() instead.
     */
    public function withMariaDBDatabase(string $database): self
    {
        return $this->withDatabaseName($database);
    }
}
