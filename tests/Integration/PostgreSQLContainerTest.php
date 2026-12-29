<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Integration;

use Testcontainers\Modules\PostgresContainer;
use Testcontainers\Modules\StartedRdbmsContainer;

class PostgreSQLContainerTest extends ContainerTestCase
{
    public function setUp(): void
    {
        $this->container = (new PostgresContainer())
            ->withUsername('bar')
            ->withDatabaseName('foo')
            ->start();
    }

    public function testPostgreSQLContainer(): void
    {
        $container = $this->container;
        self::assertInstanceOf(StartedRdbmsContainer::class, $container);

        $pdo = new \PDO(
            $container->getPdoDsn(),
            $container->getUsername(),
            $container->getPassword(),
        );

        $query = $pdo->query('SELECT datname FROM pg_database');

        $this->assertInstanceOf(\PDOStatement::class, $query);

        $databases = $query->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertContains('foo', $databases);
    }
}
