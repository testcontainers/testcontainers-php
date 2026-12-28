<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Integration;

use Testcontainers\Modules\MariaDBContainer;
use Testcontainers\Modules\StartedRdbmsContainer;

class MariaDBContainerTest extends ContainerTestCase
{
    public function setUp(): void
    {
        $this->container = (new MariaDBContainer())
            ->withDatabaseName('foo')
            ->withUsername('bar')
            ->withPassword('baz')
            ->start();
    }

    public function testMariaDBContainer(): void
    {
        $container = $this->container;
        self::assertInstanceOf(StartedRdbmsContainer::class, $container);

        $pdo = new \PDO(
            $container->getPdoDsn(),
            $container->getUsername(),
            $container->getPassword(),
        );

        $query = $pdo->query('SHOW databases');

        $this->assertInstanceOf(\PDOStatement::class, $query);

        $databases = $query->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertContains('foo', $databases);
    }
}
