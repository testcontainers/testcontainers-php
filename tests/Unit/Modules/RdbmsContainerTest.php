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
use Testcontainers\Container\StartedGenericContainer;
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

    /**
     * @dataProvider rdbmsContainers
     */
    public function testGettersUseEnvironmentOverrides(
        Closure $factory,
        string $databaseEnv,
        string $usernameEnv,
        string $passwordEnv
    ): void {
        $container = $factory();
        $container->withEnvironment([
            $databaseEnv => 'env_db',
            $usernameEnv => 'env_user',
            $passwordEnv => 'env_pass',
        ]);

        self::assertInstanceOf(RdbmsContainer::class, $container);
        self::assertSame('env_db', $container->getDatabaseName());
        self::assertSame('env_user', $container->getUsername());
        self::assertSame('env_pass', $container->getPassword());
    }

    public function testStartedContainerUsesFinalCreateRequestEnvironment(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturn((new ContainerCreateResponse())->setId('container-id'));
        $docker->method('containerStart');
        DockerContainerClient::setDockerClient($docker);

        $container = (new MySQLContainer())
            ->withWait(new class () implements WaitStrategy {
                public function wait(StartedTestContainer $container): void
                {
                }
            })
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->setEnv([
                    'MYSQL_ROOT_PASSWORD=root',
                    'MYSQL_USER=modified_user',
                    'MYSQL_PASSWORD=modified_pass',
                    'MYSQL_DATABASE=modified_db',
                ]);
            });
        $started = $container->start();

        self::assertSame('modified_db', $started->getDatabaseName());
        self::assertSame('modified_user', $started->getUsername());
        self::assertSame('modified_pass', $started->getPassword());
    }

    public function testPostgresPropertiesRemainReadOnly(): void
    {
        foreach (['username', 'password', 'database'] as $property) {
            self::assertTrue((new \ReflectionProperty(PostgresContainer::class, $property))->isReadOnly());
        }
    }

    public function testSubclassesCanOverrideDeprecatedMethodsAndStartSignature(): void
    {
        $mysql = new class () extends MySQLContainer {
            public function withMySQLUser(string $username, string $password): self
            {
                parent::withMySQLUser($username, $password);

                return $this;
            }

            public function withMySQLDatabase(string $database): self
            {
                parent::withMySQLDatabase($database);

                return $this;
            }

            public function start(): StartedGenericContainer
            {
                return parent::start();
            }
        };
        $mysql->withMySQLDatabase('foo')->withMySQLUser('bar', 'baz');
        self::assertSame('foo', $mysql->getDatabaseName());
        self::assertSame('bar', $mysql->getUsername());
        self::assertSame('baz', $mysql->getPassword());

        $mariaDb = new class () extends MariaDBContainer {
            public function withMariaDBUser(string $username, string $password): self
            {
                parent::withMariaDBUser($username, $password);

                return $this;
            }

            public function withMariaDBDatabase(string $database): self
            {
                parent::withMariaDBDatabase($database);

                return $this;
            }

            public function start(): StartedGenericContainer
            {
                return parent::start();
            }
        };
        $mariaDb->withMariaDBDatabase('foo')->withMariaDBUser('bar', 'baz');
        self::assertSame('foo', $mariaDb->getDatabaseName());

        $postgres = new class () extends PostgresContainer {
            public function withPostgresUser(string $username): self
            {
                parent::withPostgresUser($username);

                return $this;
            }

            public function withPostgresPassword(string $password): self
            {
                parent::withPostgresPassword($password);

                return $this;
            }

            public function withPostgresDatabase(string $database): self
            {
                parent::withPostgresDatabase($database);

                return $this;
            }

            public function start(): StartedGenericContainer
            {
                return parent::start();
            }
        };
        $postgres->withPostgresDatabase('foo')->withPostgresUser('bar')->withPostgresPassword('baz');
        self::assertSame('foo', $postgres->getDatabaseName());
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
