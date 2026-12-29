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
    use RdbmsEnvironment;

    public function __construct(string $version = 'latest', string $mysqlRootPassword = 'root')
    {
        parent::__construct('mariadb:' . $version);
        $this->withExposedPorts(3306);
        $this->withEnvironment(['MARIADB_ROOT_PASSWORD' => $mysqlRootPassword]);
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

    public function getDatabaseName(): ?string
    {
        return self::resolveSettings($this->env)[0];
    }

    public function getUsername(): ?string
    {
        return self::resolveSettings($this->env)[1];
    }

    public function getPassword(): ?string
    {
        return self::resolveSettings($this->env)[2];
    }

    public function getTestQueryString(): string
    {
        return 'SELECT 1';
    }

    protected function createStartedContainer(string $id, ContainersCreatePostBody $containerConfig): StartedRdbmsContainer
    {
        [$databaseName, $username, $password] = self::resolveSettings(self::parseEnvironment($containerConfig));

        return new StartedRdbmsContainer(
            $id,
            pdoDriver: 'mysql',
            doctrineScheme: 'pdo-mysql',
            databasePort: 3306,
            databaseName: $databaseName,
            username: $username,
            password: $password,
            dockerClient: $this->dockerClient,
        );
    }

    /**
     * @param array<string, string> $env
     * @return array{?string, ?string, ?string}
     */
    private static function resolveSettings(array $env): array
    {
        [$usernameConfigured, $username] = self::readSetting($env, 'MARIADB_USER', 'MYSQL_USER');
        if (!$usernameConfigured) {
            $username = 'root';
        }

        [$passwordConfigured, $password] = self::readSetting($env, 'MARIADB_PASSWORD', 'MYSQL_PASSWORD');
        if (!$passwordConfigured) {
            [, $password] = self::readSetting($env, 'MARIADB_ROOT_PASSWORD', 'MYSQL_ROOT_PASSWORD');
        }

        [, $databaseName] = self::readSetting($env, 'MARIADB_DATABASE', 'MYSQL_DATABASE');

        return [$databaseName, $username, $password];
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
