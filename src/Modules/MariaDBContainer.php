<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

/**
 * @extends GenericContainer<StartedRdbmsContainer>
 */
class MariaDBContainer extends GenericContainer implements RdbmsContainer
{
    private string $username = 'test';

    private string $password = 'test';

    private string $databaseName = 'test';

    public function __construct(string $version = 'latest', string $mysqlRootPassword = 'root')
    {
        parent::__construct('mariadb:' . $version);
        $this->withExposedPorts(3306);
        $this->withEnvironment([
            'MARIADB_ROOT_PASSWORD' => $mysqlRootPassword,
            'MARIADB_USER' => $this->username,
            'MARIADB_PASSWORD' => $this->password,
            'MARIADB_DATABASE' => $this->databaseName,
        ]);
        $this->withWait(new WaitForExec([
            "mariadb-admin",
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
        $this->withEnvironment(['MARIADB_DATABASE' => $databaseName]);

        return $this;
    }

    public function withUsername(string $username): static
    {
        $this->username = $username;
        $this->withEnvironment(['MARIADB_USER' => $username]);

        return $this;
    }

    public function withPassword(string $password): static
    {
        $this->password = $password;
        $this->withEnvironment(['MARIADB_PASSWORD' => $password]);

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
    public function withMariaDBUser(string $username, string $password): static
    {
        return $this->withUsername($username)->withPassword($password);
    }

    /**
     * @deprecated Use withDatabaseName() instead.
     */
    public function withMariaDBDatabase(string $database): static
    {
        return $this->withDatabaseName($database);
    }
}
