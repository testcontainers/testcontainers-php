<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Modules;

use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\NetworkSettings;
use Docker\API\Model\PortBinding;
use Docker\Docker as DockerClient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Testcontainers\Modules\StartedRdbmsContainer;

/**
 * @covers \Testcontainers\Modules\StartedRdbmsContainer
 */
class StartedRdbmsContainerTest extends TestCase
{
    private string|false $originalDockerHost = false;

    private string|false $originalHostOverride = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDockerHost = getenv('DOCKER_HOST');
        $this->originalHostOverride = getenv('TESTCONTAINERS_HOST_OVERRIDE');
        putenv('DOCKER_HOST=tcp://docker.example:2375');
        putenv('TESTCONTAINERS_HOST_OVERRIDE');
    }

    protected function tearDown(): void
    {
        putenv($this->originalDockerHost === false ? 'DOCKER_HOST' : 'DOCKER_HOST=' . $this->originalDockerHost);
        putenv(
            $this->originalHostOverride === false
                ? 'TESTCONTAINERS_HOST_OVERRIDE'
                : 'TESTCONTAINERS_HOST_OVERRIDE=' . $this->originalHostOverride
        );
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string, string, int, ?string, ?string, ?string, string, string}>
     */
    public static function containers(): array
    {
        return [
            'mysql' => [
                'tcp://docker.example:2375',
                'mysql',
                'pdo-mysql',
                3306,
                'foo',
                'bar',
                'baz',
                'mysql:host=docker.example;port=49153;dbname=foo',
                'pdo-mysql://bar:baz@docker.example:49153/foo',
            ],
            'postgres' => [
                'tcp://docker.example:2375',
                'pgsql',
                'pdo-pgsql',
                5432,
                'foo',
                'user',
                'p@ss',
                'pgsql:host=docker.example;port=49153;dbname=foo',
                'pdo-pgsql://user:p%40ss@docker.example:49153/foo',
            ],
            'mysql database with semicolon' => [
                'tcp://docker.example:2375',
                'mysql',
                'pdo-mysql',
                3306,
                'sales;archive',
                'bar',
                'baz',
                'mysql:host=docker.example;port=49153;dbname=sales;;archive',
                'pdo-mysql://bar:baz@docker.example:49153/sales%3Barchive',
            ],
            'mysql localhost uses tcp' => [
                'tcp://localhost:2375',
                'mysql',
                'pdo-mysql',
                3306,
                'foo',
                'bar',
                'baz',
                'mysql:host=127.0.0.1;port=49153;dbname=foo',
                'pdo-mysql://bar:baz@127.0.0.1:49153/foo',
            ],
            'postgres database with space' => [
                'tcp://docker.example:2375',
                'pgsql',
                'pdo-pgsql',
                5432,
                'sales archive',
                'user',
                'p@ss',
                "pgsql:host=docker.example;port=49153;dbname='sales archive'",
                'pdo-pgsql://user:p%40ss@docker.example:49153/sales%20archive',
            ],
            'mysql without database' => [
                'tcp://docker.example:2375',
                'mysql',
                'pdo-mysql',
                3306,
                null,
                'bar',
                'baz',
                'mysql:host=docker.example;port=49153',
                'pdo-mysql://bar:baz@docker.example:49153',
            ],
            'mysql without readable credentials' => [
                'tcp://docker.example:2375',
                'mysql',
                'pdo-mysql',
                3306,
                null,
                null,
                null,
                'mysql:host=docker.example;port=49153',
                'pdo-mysql://docker.example:49153',
            ],
            'mysql ipv6 host' => [
                'tcp://[::1]:2375',
                'mysql',
                'pdo-mysql',
                3306,
                'foo',
                'bar',
                'baz',
                'mysql:host=::1;port=49153;dbname=foo',
                'pdo-mysql://bar:baz@[::1]:49153/foo',
            ],
            'postgres ipv6 host' => [
                'tcp://[::1]:2375',
                'pgsql',
                'pdo-pgsql',
                5432,
                'foo',
                'user',
                'p@ss',
                'pgsql:host=::1;port=49153;dbname=foo',
                'pdo-pgsql://user:p%40ss@[::1]:49153/foo',
            ],
        ];
    }

    /**
     * @dataProvider containers
     */
    public function testBuildsPdoDsnAndDoctrineDatabaseUrl(
        string $dockerHost,
        string $pdoDriver,
        string $doctrineScheme,
        int $databasePort,
        ?string $databaseName,
        ?string $username,
        ?string $password,
        string $expectedPdoDsn,
        string $expectedDoctrineUrl
    ): void {
        putenv('DOCKER_HOST=' . $dockerHost);

        $container = $this->createContainer($pdoDriver, $doctrineScheme, $databasePort, $databaseName, $username, $password);

        self::assertSame($databaseName, $container->getDatabaseName());
        self::assertSame($username, $container->getUsername());
        self::assertSame($password, $container->getPassword());
        self::assertSame($expectedPdoDsn, $container->getPdoDsn());
        self::assertSame($expectedDoctrineUrl, $container->getDoctrineDatabaseUrl());
    }

    public function testBracketsBareIpv6HostOverrideInDoctrineUrlAndStripsItInPdoDsn(): void
    {
        putenv('TESTCONTAINERS_HOST_OVERRIDE=::1');

        $container = $this->createContainer('pgsql', 'pdo-pgsql', 5432, 'foo', 'user', 'pass');

        self::assertSame('pgsql:host=::1;port=49153;dbname=foo', $container->getPdoDsn());
        self::assertSame('pdo-pgsql://user:pass@[::1]:49153/foo', $container->getDoctrineDatabaseUrl());
    }

    public function testRejectsSemicolonInPostgresPdoDatabaseName(): void
    {
        $container = $this->createContainer('pgsql', 'pdo-pgsql', 5432, 'sales;archive', 'user', 'pass');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Database name "sales;archive" cannot be used in a PostgreSQL PDO DSN because it contains a semicolon.'
        );

        $container->getPdoDsn();
    }

    private function createContainer(
        string $pdoDriver,
        string $doctrineScheme,
        int $databasePort,
        ?string $databaseName,
        ?string $username,
        ?string $password
    ): StartedRdbmsContainer {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerInspect')->willReturn(
            $this->createInspectResponse($databasePort, '49153')
        );

        return new StartedRdbmsContainer(
            'container-id',
            $pdoDriver,
            $doctrineScheme,
            $databasePort,
            $databaseName,
            $username,
            $password,
            $docker,
        );
    }

    private function createInspectResponse(int $containerPort, string $hostPort): ContainersIdJsonGetResponse200
    {
        $portBinding = (new PortBinding())
            ->setHostIp('0.0.0.0')
            ->setHostPort($hostPort);

        $networkSettings = (new NetworkSettings())
            ->setPorts([$containerPort . '/tcp' => [$portBinding]]);

        return (new ContainersIdJsonGetResponse200())
            ->setNetworkSettings($networkSettings);
    }
}
