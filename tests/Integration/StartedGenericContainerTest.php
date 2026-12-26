<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Integration;

use Docker\API\Exception\ContainerLogsNotFoundException;
use Docker\API\Exception\VolumeInspectNotFoundException;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\PortBinding;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Exception\ContainerNotRunningException;
use Testcontainers\Wait\WaitForLog;

class StartedGenericContainerTest extends ContainerTestCase
{
    public function testShouldReturnContainerId(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;

        self::assertNotEmpty($container->getId(), 'Container ID should not be empty');
    }

    public function testShouldReturnLastExecId(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;

        $container->exec(['echo', 'Test Exec ID']);

        $lastExecId = $container->getLastExecId();

        self::assertNotNull($lastExecId, 'Last exec ID should not be null');
        self::assertNotEmpty($lastExecId, 'Last exec ID should not be empty');
        self::assertMatchesRegularExpression('/^[0-9a-f]+$/', $lastExecId, 'Last exec ID should be a valid hexadecimal string');
    }

    public function testShouldExecuteCommandInContainer(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;

        $output = $container->exec(['echo', 'Hello, Testcontainers!']);
        self::assertSame('Hello, Testcontainers!', $output);
    }

    public function testExecFailsWithClearMessageWhenContainerIsStopped(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;
        $container->getClient()->containerStop($container->getId());

        $this->expectException(ContainerNotRunningException::class);
        $this->expectExceptionMessage("container {$container->getId()} is not running");

        $container->exec(['echo', 'hello']);
    }

    public function testExecFailsWithClearMessageWhenContainerIsPaused(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;
        $container->getClient()->containerPause($container->getId());

        try {
            $container->exec(['echo', 'hello']);
            self::fail('Expected ContainerNotRunningException');
        } catch (ContainerNotRunningException $e) {
            self::assertStringContainsString('is paused', $e->getMessage());
            self::assertSame($container->getId(), $e->getContainerId());
        } finally {
            $container->getClient()->containerUnpause($container->getId());
        }
    }

    public function testShouldStopContainer(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        self::assertNotEmpty($container->getId(), 'Container ID should not be empty');

        $stoppedContainer = $container->stop();

        self::assertSame(
            $container->getId(),
            $stoppedContainer->getId(),
            'Stopped container ID should match the original container ID'
        );

        $this->expectException(ContainerLogsNotFoundException::class);
        $container->logs();
    }

    public function testShouldRemoveAnonymousVolumesWhenStopped(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                // An anonymous volume, as a VOLUME instruction in the image creates one
                $body->setVolumes(['/data' => []]);
            })
            ->start();

        /** @var ContainersIdJsonGetResponse200|null $inspect */
        $inspect = $container->getClient()->containerInspect($container->getId());
        $mount = ($inspect?->getMounts() ?? [])[0] ?? null;
        $volumeName = $mount?->getName();
        self::assertNotEmpty($volumeName, 'The container should have an anonymous volume');

        $container->stop();

        $this->expectException(VolumeInspectNotFoundException::class);
        $container->getClient()->volumeInspect($volumeName);
    }

    public function testShouldStopContainerThatIsAlreadyRemoved(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $container->getClient()->containerDelete($container->getId(), ['force' => true]);

        $stoppedContainer = $container->stop();

        self::assertSame($container->getId(), $stoppedContainer->getId());
    }

    public function testShouldStopAutoRemovedContainer(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['sh', '-c', 'trap "exit 0" TERM; while true; do sleep 0.1; done'])
            ->withAutoRemove(true)
            ->start();

        $this->container = $container;

        // The container has no ports, mounts or tmpfs; the flag must reach Docker anyway
        /** @var ContainersIdJsonGetResponse200|null $inspect */
        $inspect = $container->getClient()->containerInspect($container->getId());
        self::assertTrue($inspect?->getHostConfig()?->getAutoRemove());

        $stoppedContainer = $container->stop();

        self::assertSame($container->getId(), $stoppedContainer->getId());
    }

    public function testShouldRestartContainer(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->start();

        $this->container = $container;

        $containerIdBeforeRestart = $container->getId();
        $container->restart();
        $containerIdAfterRestart = $container->getId();

        self::assertSame(
            $containerIdBeforeRestart,
            $containerIdAfterRestart,
            'Container ID should remain the same after restart'
        );
    }

    public function testShouldRefreshMappedPortAfterRestart(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['sh', '-c', 'trap "exit 0" TERM; while true; do sleep 0.1; done'])
            ->withExposedPorts(8080)
            ->start();

        $this->container = $container;

        // Populate the inspect cache before restarting
        self::assertGreaterThan(0, $container->getMappedPort(8080));

        $container->restart();

        /** @var ContainersIdJsonGetResponse200|null $inspect */
        $inspect = $container->getClient()->containerInspect($container->getId());
        $livePorts = (array) $inspect?->getNetworkSettings()?->getPorts();
        /** @var PortBinding|null $liveBinding */
        $liveBinding = $livePorts['8080/tcp'][0] ?? null;

        self::assertNotNull($liveBinding);
        self::assertSame((int) $liveBinding->getHostPort(), $container->getMappedPort(8080));
    }

    public function testShouldRetrieveLogs(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['sh', '-c', 'echo "Hello from logs!" && tail -f /dev/null'])
            ->start();

        $this->container = $container;

        $logs = $container->logs();
        self::assertStringContainsString('Hello from logs!', $logs);
    }

    public function testShouldRetrieveMultilineLogsFromStdoutAndStderr(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['sh', '-c', 'echo first; sleep 0.2; echo second >&2; sleep 0.2; printf "a\tb\n"; tail -f /dev/null'])
            ->withWait(new WaitForLog("a\tb"))
            ->start();

        $this->container = $container;

        self::assertSame("first\nsecond\na\tb", $container->logs());
    }

    public function testShouldRetrieveHost(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;

        $host = $container->getHost();
        self::assertSame('127.0.0.1', $host, 'Host should be 127.0.0.1');
    }

    public function testShouldRetrieveFirstMappedPort(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->start();

        $this->container = $container;

        $mappedPort = $container->getFirstMappedPort();
        self::assertGreaterThan(0, $mappedPort, 'Mapped port should be greater than 0');
    }

    public function testShouldRetrieveMappedPort(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->start();

        $this->container = $container;

        $mappedPort = $container->getMappedPort(80);
        self::assertGreaterThan(0, $mappedPort, 'Mapped port for 80 should be greater than 0');
    }

    public function testShouldRetrieveContainerName(): void
    {
        $name = uniqid('test-container-name-');
        $container = (new GenericContainer('alpine'))
            ->withName($name)
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;

        self::assertSame($name, $container->getName(), 'Container name should match');
    }

    public function testShouldRetrieveLabels(): void
    {
        $labels = [
            'label-1' => 'value-1',
            'label-2' => 'value-2',
        ];

        $container = (new GenericContainer('alpine'))
            ->withLabels($labels)
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $this->container = $container;

        $retrievedLabels = $container->getLabels();

        self::assertArrayHasKey('label-1', $retrievedLabels);
        self::assertSame('value-1', $retrievedLabels['label-1']);
        self::assertArrayHasKey('label-2', $retrievedLabels);
        self::assertSame('value-2', $retrievedLabels['label-2']);
    }

    public function testShouldRetrieveNetworkNames(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->start();

        $this->container = $container;

        $networks = $container->getNetworkNames();

        self::assertNotEmpty($networks, 'Networks should not be empty');
    }

    public function testShouldRetrieveIpAddressFromNetwork(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->start();

        $this->container = $container;

        $networks = $container->getNetworkNames();
        $networkName = $networks[0] ?? null;

        self::assertNotNull($networkName, 'Network name should not be null');

        $ipAddress = $container->getIpAddress($networkName);

        self::assertNotEmpty($ipAddress, 'IP address should not be empty');
    }
}
