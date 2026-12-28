<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

/**
 * @extends GenericContainer<StartedRdbmsContainer>
 */
class MySQLContainer extends GenericContainer implements RdbmsContainer
{
    private string $username = 'test';

    private string $password = 'test';

    private string $databaseName = 'test';

    public function __construct(string $version = 'latest', string $mysqlRootPassword = 'root')
    {
        parent::__construct('mysql:' . $version);
        $this->withExposedPorts(3306);
        $this->withEnvironment([
            'MYSQL_ROOT_PASSWORD' => $mysqlRootPassword,
            'MYSQL_USER' => $this->username,
            'MYSQL_PASSWORD' => $this->password,
            'MYSQL_DATABASE' => $this->databaseName,
        ]);
        $this->withWait(new WaitForExec([
            "mysqladmin",
            "ping",
            "-h", "127.0.0.1",
        ], null, 15000));
    }

    public function start(): StartedRdbmsContainer
    {
        return parent::start();
    }

    public function withDatabaseName(string $databaseName): static
    {
        $this->databaseName = $databaseName;
        $this->withEnvironment(['MYSQL_DATABASE' => $databaseName]);

        return $this;
    }

    public function withUsername(string $username): static
    {
        $this->username = $username;
        $this->withEnvironment(['MYSQL_USER' => $username]);

        return $this;
    }

    public function withPassword(string $password): static
    {
        $this->password = $password;
        $this->withEnvironment(['MYSQL_PASSWORD' => $password]);

        return $this;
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

    public function getTestQueryString(): string
    {
        return 'SELECT 1';
    }

    protected function createStartedContainer(string $id): StartedRdbmsContainer
    {
        return new StartedRdbmsContainer(
            $id,
            pdoDriver: 'mysql',
            doctrineScheme: 'mysql',
            databasePort: 3306,
            databaseName: $this->databaseName,
            username: $this->username,
            password: $this->password,
            dockerClient: $this->dockerClient,
        );
    }

    /**
     * @deprecated Use withUsername() and withPassword() instead.
     */
    public function withMySQLUser(string $username, string $password): static
    {
        return $this->withUsername($username)->withPassword($password);
    }

    /**
     * @deprecated Use withDatabaseName() instead.
     */
    public function withMySQLDatabase(string $database): static
    {
        return $this->withDatabaseName($database);
    }
}
