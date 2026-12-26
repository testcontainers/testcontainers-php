<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Container;

use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\NetworkSettings;
use Docker\API\Model\PortBinding;
use Docker\Docker as DockerClient;
use PHPUnit\Framework\TestCase;
use Testcontainers\Container\StartedGenericContainer;

/**
 * @covers \Testcontainers\Container\StartedGenericContainer
 */
class StartedGenericContainerTest extends TestCase
{
    public function testRestartClearsCachedInspectResponse(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::exactly(2))
            ->method('containerInspect')
            ->with('container-id')
            ->willReturnOnConsecutiveCalls(
                $this->createInspectResponse('32768'),
                $this->createInspectResponse('32769'),
            );
        $docker->expects(self::once())
            ->method('containerRestart')
            ->with('container-id');

        $container = new StartedGenericContainer('container-id', $docker);

        self::assertSame(32768, $container->getMappedPort(80));

        $container->restart();

        self::assertSame(32769, $container->getMappedPort(80));
    }

    public function testStopRemovesContainerWithItsAnonymousVolumes(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerInspect')->willReturn(new ContainersIdJsonGetResponse200());
        $docker->expects(self::once())->method('containerStop')->with('container-id');
        $docker->expects(self::once())->method('containerDelete')->with('container-id', ['v' => true]);

        (new StartedGenericContainer('container-id', $docker))->stop();
    }

    private function createInspectResponse(string $hostPort): ContainersIdJsonGetResponse200
    {
        $portBinding = (new PortBinding())
            ->setHostIp('0.0.0.0')
            ->setHostPort($hostPort);

        $networkSettings = (new NetworkSettings())
            ->setPorts(['80/tcp' => [$portBinding]]);

        return (new ContainersIdJsonGetResponse200())
            ->setNetworkSettings($networkSettings);
    }
}
