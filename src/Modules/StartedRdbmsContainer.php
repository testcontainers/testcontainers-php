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
        private readonly ?string $databaseName,
        private readonly ?string $username,
        private readonly ?string $password,
        ?Docker $dockerClient = null,
    ) {
        parent::__construct($id, $dockerClient);
    }

    public function getDatabaseName(): ?string
    {
        return $this->databaseName;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function getPdoDsn(): string
    {
        $dsn = sprintf(
            '%s:host=%s;port=%d',
            $this->pdoDriver,
            $this->getPdoHost(),
            $this->getMappedPort($this->databasePort),
        );

        if ($this->databaseName !== null && $this->databaseName !== '') {
            $dsn .= ';dbname=' . $this->escapePdoDatabaseName($this->databaseName);
        }

        return $dsn;
    }

    public function getDoctrineDatabaseUrl(): string
    {
        $userInfo = '';
        if ($this->username !== null) {
            $userInfo = rawurlencode($this->username);
            if ($this->password !== null) {
                $userInfo .= ':' . rawurlencode($this->password);
            }
            $userInfo .= '@';
        }

        $path = '';
        if ($this->databaseName !== null && $this->databaseName !== '') {
            $path = '/' . rawurlencode($this->databaseName);
        }

        return sprintf(
            '%s://%s%s:%d%s',
            $this->doctrineScheme,
            $userInfo,
            $this->getUrlHost(),
            $this->getMappedPort($this->databasePort),
            $path,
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

    private function getPdoHost(): string
    {
        $host = $this->getDatabaseHost();

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return $host;
    }

    private function getUrlHost(): string
    {
        $host = $this->getDatabaseHost();

        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            return '[' . $host . ']';
        }

        return $host;
    }

    private function escapePdoDatabaseName(string $databaseName): string
    {
        if ($this->pdoDriver === 'mysql') {
            return str_replace(';', ';;', $databaseName);
        }

        if ($this->pdoDriver === 'pgsql') {
            if (str_contains($databaseName, ';')) {
                throw new InvalidArgumentException(sprintf(
                    'Database name "%s" cannot be used in a PostgreSQL PDO DSN because it contains a semicolon.',
                    $databaseName,
                ));
            }

            if (preg_match("/[\\s'\\\\]/", $databaseName) === 1) {
                return "'" . addcslashes($databaseName, "\\'") . "'";
            }
        }

        return $databaseName;
    }
}
