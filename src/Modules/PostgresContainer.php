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
    use RdbmsEnvironment;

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
            pdoDriver: 'pgsql',
            doctrineScheme: 'pdo-pgsql',
            databasePort: 5432,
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
        [$usernameConfigured, $username] = self::readSetting($env, 'POSTGRES_USER');
        if (!$usernameConfigured) {
            $username = 'postgres';
        }

        [$databaseConfigured, $databaseName] = self::readSetting($env, 'POSTGRES_DB');
        if (!$databaseConfigured) {
            $databaseName = $username;
        }

        [, $password] = self::readSetting($env, 'POSTGRES_PASSWORD');

        return [$databaseName, $username, $password];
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
