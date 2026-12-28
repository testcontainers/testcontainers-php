<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Modules;

use Closure;
use Docker\API\Model\ContainerCreateResponse;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\Docker as DockerClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Container\StartedTestContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Modules\MariaDBContainer;
use Testcontainers\Modules\MySQLContainer;
use Testcontainers\Modules\PostgresContainer;
use Testcontainers\Modules\RdbmsContainer;
use Testcontainers\Wait\WaitStrategy;

/**
 * @covers \Testcontainers\Modules\MySQLContainer
 * @covers \Testcontainers\Modules\MariaDBContainer
 * @covers \Testcontainers\Modules\PostgresContainer
 */
class RdbmsContainerTest extends TestCase
{
    /** @var list<ContainersCreatePostBody> */
    private array $createdBodies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturnCallback(
            function (ContainersCreatePostBody $body): never {
                $this->createdBodies[] = $body;
                throw new RuntimeException('created');
            }
        );
        DockerContainerClient::setDockerClient($docker);
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass(DockerContainerClient::class))->getProperty('dockerClient')->setValue(null, null);
        parent::tearDown();
    }

    /**
     * @return array<string, array{Closure(): GenericContainer, string, string, string}>
     */
    public static function rdbmsContainers(): array
    {
        return [
            'mysql' => [
                static fn (): GenericContainer => new MySQLContainer(),
                'MYSQL_DATABASE',
                'MYSQL_USER',
                'MYSQL_PASSWORD',
            ],
            'mariadb' => [
                static fn (): GenericContainer => new MariaDBContainer(),
                'MARIADB_DATABASE',
                'MARIADB_USER',
                'MARIADB_PASSWORD',
            ],
            'postgres' => [
                static fn (): GenericContainer => new PostgresContainer(),
                'POSTGRES_DB',
                'POSTGRES_USER',
                'POSTGRES_PASSWORD',
            ],
        ];
    }

    /**
     * @dataProvider rdbmsContainers
     */
    public function testUnifiedConfiguration(
        Closure $factory,
        string $databaseEnv,
        string $usernameEnv,
        string $passwordEnv
    ): void {
        $container = $factory();
        self::assertInstanceOf(RdbmsContainer::class, $container);

        self::assertSame('test', $container->getDatabaseName());
        self::assertSame('test', $container->getUsername());
        self::assertSame('test', $container->getPassword());
        self::assertSame('SELECT 1', $container->getTestQueryString());

        $container
            ->withDatabaseName('foo')
            ->withUsername('bar')
            ->withPassword('baz');

        self::assertSame('foo', $container->getDatabaseName());
        self::assertSame('bar', $container->getUsername());
        self::assertSame('baz', $container->getPassword());

        $env = $this->createdEnv($container);
        self::assertContains($databaseEnv . '=foo', $env);
        self::assertContains($usernameEnv . '=bar', $env);
        self::assertContains($passwordEnv . '=baz', $env);
    }

    /**
     * @dataProvider rdbmsContainers
     */
    public function testDefaultEnvironment(
        Closure $factory,
        string $databaseEnv,
        string $usernameEnv,
        string $passwordEnv
    ): void {
        $env = $this->createdEnv($factory());

        self::assertContains($databaseEnv . '=test', $env);
        self::assertContains($usernameEnv . '=test', $env);
        self::assertContains($passwordEnv . '=test', $env);
    }

    public function testDeprecatedPrefixedMethodsDelegate(): void
    {
        $mysql = (new MySQLContainer())
            ->withMySQLDatabase('foo')
            ->withMySQLUser('bar', 'baz');
        self::assertSame('foo', $mysql->getDatabaseName());
        self::assertSame('bar', $mysql->getUsername());
        self::assertSame('baz', $mysql->getPassword());
        $env = $this->createdEnv($mysql);
        self::assertContains('MYSQL_DATABASE=foo', $env);
        self::assertContains('MYSQL_USER=bar', $env);
        self::assertContains('MYSQL_PASSWORD=baz', $env);

        $mariaDb = (new MariaDBContainer())
            ->withMariaDBDatabase('foo')
            ->withMariaDBUser('bar', 'baz');
        self::assertSame('foo', $mariaDb->getDatabaseName());
        self::assertSame('bar', $mariaDb->getUsername());
        self::assertSame('baz', $mariaDb->getPassword());
        $env = $this->createdEnv($mariaDb);
        self::assertContains('MARIADB_DATABASE=foo', $env);
        self::assertContains('MARIADB_USER=bar', $env);
        self::assertContains('MARIADB_PASSWORD=baz', $env);

        $postgres = (new PostgresContainer())
            ->withPostgresDatabase('foo')
            ->withPostgresUser('bar')
            ->withPostgresPassword('baz');
        self::assertSame('foo', $postgres->getDatabaseName());
        self::assertSame('bar', $postgres->getUsername());
        self::assertSame('baz', $postgres->getPassword());
        $env = $this->createdEnv($postgres);
        self::assertContains('POSTGRES_DB=foo', $env);
        self::assertContains('POSTGRES_USER=bar', $env);
        self::assertContains('POSTGRES_PASSWORD=baz', $env);
    }

    public function testStartReturnsStartedRdbmsContainer(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturn((new ContainerCreateResponse())->setId('container-id'));
        $docker->method('containerStart');
        DockerContainerClient::setDockerClient($docker);

        $container = (new MySQLContainer())
            ->withDatabaseName('foo')
            ->withUsername('bar')
            ->withPassword('baz')
            ->withWait(new class () implements WaitStrategy {
                public function wait(StartedTestContainer $container): void
                {
                }
            });
        $started = $container->start();

        self::assertSame('container-id', $started->getId());
        self::assertSame('foo', $started->getDatabaseName());
        self::assertSame('bar', $started->getUsername());
        self::assertSame('baz', $started->getPassword());
    }

    /**
     * @return list<string>
     */
    private function createdEnv(RdbmsContainer $container): array
    {
        try {
            $container->start();
            self::fail('Expected the create request to be intercepted');
        } catch (RuntimeException $e) {
            self::assertSame('created', $e->getMessage());
        }

        $body = $this->createdBodies[count($this->createdBodies) - 1] ?? null;
        self::assertNotNull($body);

        return $body->getEnv() ?? [];
    }
}
