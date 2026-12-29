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
     * @return array<string, array{Closure(): GenericContainer, string, string, string, ?string, ?string, ?string}>
     */
    public static function rdbmsContainers(): array
    {
        return [
            'mysql' => [
                static fn (): GenericContainer => new MySQLContainer(),
                'MYSQL_DATABASE',
                'MYSQL_USER',
                'MYSQL_PASSWORD',
                null,
                'root',
                'root',
            ],
            'mariadb' => [
                static fn (): GenericContainer => new MariaDBContainer(),
                'MARIADB_DATABASE',
                'MARIADB_USER',
                'MARIADB_PASSWORD',
                null,
                'root',
                'root',
            ],
            'postgres' => [
                static fn (): GenericContainer => new PostgresContainer(),
                'POSTGRES_DB',
                'POSTGRES_USER',
                'POSTGRES_PASSWORD',
                'test',
                'test',
                'test',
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
        string $passwordEnv,
        ?string $defaultDatabase,
        ?string $defaultUsername,
        ?string $defaultPassword
    ): void {
        $container = $factory();
        self::assertInstanceOf(RdbmsContainer::class, $container);

        self::assertSame($defaultDatabase, $container->getDatabaseName());
        self::assertSame($defaultUsername, $container->getUsername());
        self::assertSame($defaultPassword, $container->getPassword());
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

    public function testMysqlAndMariaDbDoNotCreateDefaultAccount(): void
    {
        $mysqlEnv = $this->createdEnv(new MySQLContainer());
        self::assertContains('MYSQL_ROOT_PASSWORD=root', $mysqlEnv);
        self::assertSame([], $this->envEntriesForKeys($mysqlEnv, ['MYSQL_USER', 'MYSQL_PASSWORD', 'MYSQL_DATABASE']));

        $mariaDbEnv = $this->createdEnv(new MariaDBContainer());
        self::assertContains('MARIADB_ROOT_PASSWORD=root', $mariaDbEnv);
        self::assertSame(
            [],
            $this->envEntriesForKeys($mariaDbEnv, ['MARIADB_USER', 'MARIADB_PASSWORD', 'MARIADB_DATABASE'])
        );
    }

    public function testPostgresDefaultEnvironment(): void
    {
        $env = $this->createdEnv(new PostgresContainer());

        self::assertContains('POSTGRES_DB=test', $env);
        self::assertContains('POSTGRES_USER=test', $env);
        self::assertContains('POSTGRES_PASSWORD=test', $env);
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
        self::assertInstanceOf(RdbmsContainer::class, $container);

        $container->withEnvironment([
            $databaseEnv => 'env_db',
            $usernameEnv => 'env_user',
            $passwordEnv => 'env_pass',
        ]);

        self::assertSame('env_db', $container->getDatabaseName());
        self::assertSame('env_user', $container->getUsername());
        self::assertSame('env_pass', $container->getPassword());
    }

    public function testUnavailableAndAliasedEnvironmentSettings(): void
    {
        $mysql = (new MySQLContainer())->withEnvironment([
            'MYSQL_USER_FILE' => '/run/secrets/user',
            'MYSQL_PASSWORD_FILE' => '/run/secrets/password',
            'MYSQL_DATABASE_FILE' => '/run/secrets/database',
        ]);
        self::assertNull($mysql->getDatabaseName());
        self::assertNull($mysql->getUsername());
        self::assertNull($mysql->getPassword());

        $mariaDbAlias = (new MariaDBContainer())->withEnvironment([
            'MYSQL_USER' => 'alias_user',
            'MYSQL_PASSWORD' => 'alias_pass',
            'MYSQL_DATABASE' => 'alias_db',
        ]);
        self::assertSame('alias_db', $mariaDbAlias->getDatabaseName());
        self::assertSame('alias_user', $mariaDbAlias->getUsername());
        self::assertSame('alias_pass', $mariaDbAlias->getPassword());

        $mariaDb = (new MariaDBContainer())->withEnvironment([
            'MARIADB_USER' => 'maria_user',
            'MYSQL_USER' => 'mysql_user',
            'MARIADB_PASSWORD' => 'maria_pass',
            'MYSQL_PASSWORD' => 'mysql_pass',
            'MARIADB_DATABASE' => 'maria_db',
            'MYSQL_DATABASE' => 'mysql_db',
        ]);
        self::assertSame('maria_db', $mariaDb->getDatabaseName());
        self::assertSame('maria_user', $mariaDb->getUsername());
        self::assertSame('maria_pass', $mariaDb->getPassword());
    }

    public function testStartedContainerUsesFinalCreateRequestEnvironment(): void
    {
        $this->useDockerCreatingContainer();

        $container = (new MySQLContainer())
            ->withWait($this->waitThatDoesNothing())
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

    public function testStartedContainerDoesNotReportRemovedOrFileBackedSettings(): void
    {
        $this->useDockerCreatingContainer();

        $removed = (new MySQLContainer())
            ->withWait($this->waitThatDoesNothing())
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->setEnv(['MYSQL_ROOT_PASSWORD=root']);
            });
        $started = $removed->start();

        self::assertNull($started->getDatabaseName());
        self::assertSame('root', $started->getUsername());
        self::assertSame('root', $started->getPassword());

        $this->useDockerCreatingContainer();
        $fileBacked = (new MySQLContainer())
            ->withWait($this->waitThatDoesNothing())
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->setEnv([
                    'MYSQL_ROOT_PASSWORD=root',
                    'MYSQL_USER_FILE=/run/secrets/user',
                    'MYSQL_PASSWORD_FILE=/run/secrets/password',
                    'MYSQL_DATABASE_FILE=/run/secrets/database',
                ]);
            });
        $started = $fileBacked->start();

        self::assertNull($started->getDatabaseName());
        self::assertNull($started->getUsername());
        self::assertNull($started->getPassword());
    }

    public function testPostgresDerivesDatabaseFromEffectiveUsername(): void
    {
        $this->useDockerCreatingContainer();

        $container = (new PostgresContainer())
            ->withWait($this->waitThatDoesNothing())
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->setEnv([
                    'POSTGRES_PASSWORD=pass',
                    'POSTGRES_USER=app',
                ]);
            });
        $started = $container->start();

        self::assertSame('app', $started->getDatabaseName());
        self::assertSame('app', $started->getUsername());
        self::assertSame('pass', $started->getPassword());

        $this->useDockerCreatingContainer();
        $defaultUser = (new PostgresContainer())
            ->withWait($this->waitThatDoesNothing())
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->setEnv([
                    'POSTGRES_PASSWORD=pass',
                    'POSTGRES_USER=',
                    'POSTGRES_DB=',
                ]);
            });
        $started = $defaultUser->start();

        self::assertSame('postgres', $started->getDatabaseName());
        self::assertSame('postgres', $started->getUsername());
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
        $this->useDockerCreatingContainer();

        $container = (new MySQLContainer())
            ->withDatabaseName('foo')
            ->withUsername('bar')
            ->withPassword('baz')
            ->withWait($this->waitThatDoesNothing());
        $started = $container->start();

        self::assertSame('container-id', $started->getId());
        self::assertSame('foo', $started->getDatabaseName());
        self::assertSame('bar', $started->getUsername());
        self::assertSame('baz', $started->getPassword());
    }

    private function useDockerCreatingContainer(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturn((new ContainerCreateResponse())->setId('container-id'));
        $docker->method('containerStart');
        DockerContainerClient::setDockerClient($docker);
    }

    private function waitThatDoesNothing(): WaitStrategy
    {
        return new class () implements WaitStrategy {
            public function wait(StartedTestContainer $container): void
            {
            }
        };
    }

    /**
     * @param list<string> $env
     * @param list<string> $keys
     * @return list<string>
     */
    private function envEntriesForKeys(array $env, array $keys): array
    {
        return array_values(array_filter(
            $env,
            static function (string $entry) use ($keys): bool {
                foreach ($keys as $key) {
                    if (str_starts_with($entry, $key . '=')) {
                        return true;
                    }
                }

                return false;
            }
        ));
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
