<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Modules;

use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\NetworkSettings;
use Docker\API\Model\PortBinding;
use Docker\Docker as DockerClient;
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
     * @return array<string, array{string, string, int, string, string, string, string, string}>
     */
    public static function containers(): array
    {
        return [
            'mysql' => [
                'mysql',
                'mysql',
                3306,
                'foo',
                'bar',
                'baz',
                'mysql:host=docker.example;port=49153;dbname=foo',
                'mysql://bar:baz@docker.example:49153/foo',
            ],
            'postgres' => [
                'pgsql',
                'postgresql',
                5432,
                'foo',
                'user',
                'p@ss',
                'pgsql:host=docker.example;port=49153;dbname=foo',
                'postgresql://user:p%40ss@docker.example:49153/foo',
            ],
        ];
    }

    /**
     * @dataProvider containers
     */
    public function testBuildsPdoDsnAndDoctrineDatabaseUrl(
        string $pdoDriver,
        string $doctrineScheme,
        int $databasePort,
        string $databaseName,
        string $username,
        string $password,
        string $expectedPdoDsn,
        string $expectedDoctrineUrl
    ): void {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerInspect')->willReturn(
            $this->createInspectResponse($databasePort, '49153')
        );

        $container = new StartedRdbmsContainer(
            'container-id',
            $pdoDriver,
            $doctrineScheme,
            $databasePort,
            $databaseName,
            $username,
            $password,
            $docker,
        );

        self::assertSame($databaseName, $container->getDatabaseName());
        self::assertSame($username, $container->getUsername());
        self::assertSame($password, $container->getPassword());
        self::assertSame($expectedPdoDsn, $container->getPdoDsn());
        self::assertSame($expectedDoctrineUrl, $container->getDoctrineDatabaseUrl());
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
