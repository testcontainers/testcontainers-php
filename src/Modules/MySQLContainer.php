<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Docker\API\Model\ContainersCreatePostBody;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

/**
 * @extends GenericContainer<StartedRdbmsContainer>
 */
class MySQLContainer extends GenericContainer implements RdbmsContainer
{
    public function __construct(string $version = 'latest', string $mysqlRootPassword = 'root')
    {
        parent::__construct('mysql:' . $version);
        $this->withExposedPorts(3306);
        $this->withEnvironment([
            'MYSQL_ROOT_PASSWORD' => $mysqlRootPassword,
            'MYSQL_USER' => 'test',
            'MYSQL_PASSWORD' => 'test',
            'MYSQL_DATABASE' => 'test',
        ]);
        $this->withWait(new WaitForExec([
            "mysqladmin",
            "ping",
            "-h", "127.0.0.1",
        ], null, 15000));
    }

    public function withDatabaseName(string $databaseName): static
    {
        $this->withEnvironment(['MYSQL_DATABASE' => $databaseName]);

        return $this;
    }

    public function withUsername(string $username): static
    {
        $this->withEnvironment(['MYSQL_USER' => $username]);

        return $this;
    }

    public function withPassword(string $password): static
    {
        $this->withEnvironment(['MYSQL_PASSWORD' => $password]);

        return $this;
    }

    public function getDatabaseName(): string
    {
        return $this->env['MYSQL_DATABASE'] ?? 'test';
    }

    public function getUsername(): string
    {
        return $this->env['MYSQL_USER'] ?? 'test';
    }

    public function getPassword(): string
    {
        return $this->env['MYSQL_PASSWORD'] ?? 'test';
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
            databaseName: $env['MYSQL_DATABASE'] ?? 'test',
            username: $env['MYSQL_USER'] ?? 'test',
            password: $env['MYSQL_PASSWORD'] ?? 'test',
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
    public function withMySQLUser(string $username, string $password): self
    {
        return $this->withUsername($username)->withPassword($password);
    }

    /**
     * @deprecated Use withDatabaseName() instead.
     */
    public function withMySQLDatabase(string $database): self
    {
        return $this->withDatabaseName($database);
    }
}
