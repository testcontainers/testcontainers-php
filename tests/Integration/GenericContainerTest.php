<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Integration;

use Docker\API\Exception\ApiException;
use Docker\API\Exception\ContainerInspectNotFoundException;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\NetworksCreatePostBody;
use Docker\API\Model\SystemInfo;
use InvalidArgumentException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Exception\ContainerWaitingTimeoutException;
use Testcontainers\Wait\WaitForHostPort;
use Testcontainers\Wait\WaitForHttp;
use Testcontainers\Wait\WaitForLog;

class GenericContainerTest extends ContainerTestCase
{
    public function testExec(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();
        $result = $container->exec(['echo', 'testcontainers']);

        self::assertSame('testcontainers', $result);

        $container->stop();
    }

    public function testExecReturnsCompleteOutput(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        try {
            self::assertSame("first\nsecond", $container->exec(['sh', '-c', 'echo first; sleep 0.2; echo second']));
            self::assertSame("out\nerr", $container->exec(['sh', '-c', 'echo out; sleep 0.2; echo err >&2']));
            self::assertSame("a\tb", $container->exec(['printf', 'a\tb']));

            // The output is sent in frames whose 8-byte header encodes the size; sizes like 128 or 300
            // used to leak header bytes into the output or make it empty
            foreach ([39, 100, 127, 128, 200, 300, 70000] as $size) {
                $output = $container->exec(['sh', '-c', "head -c {$size} /dev/zero | tr '\\000' x"]);
                self::assertSame(str_repeat('x', $size), $output, "Output of {$size} bytes");
            }
        } finally {
            $container->stop();
        }
    }

    public function testShouldCopyContentToContainer(): void
    {
        $inlineContent = 'hello world';

        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCopyContentToContainer([[
                'content' => $inlineContent,
                'target' => '/tmp/inline.txt',
            ]])
            ->start();

        $output = $container->exec(['cat', '/tmp/inline.txt']);

        self::assertSame($inlineContent, $output);

        $container->stop();
    }

    public function testShouldCopyDirectoryToContainer(): void
    {
        $testDir = sys_get_temp_dir() . '/copy-dir-test';
        if (!is_dir($testDir)) {
            mkdir($testDir);
        }
        file_put_contents($testDir . '/file1.txt', 'file1 contents');
        file_put_contents($testDir . '/file2.txt', 'file2 contents');

        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCopyDirectoriesToContainer([[
                'source' => $testDir,
                'target' => '/test-dir',
            ]])
            ->start();

        $output1 = $container->exec(['cat', '/test-dir/file1.txt']);
        $output2 = $container->exec(['cat', '/test-dir/file2.txt']);

        self::assertSame('file1 contents', $output1);
        self::assertSame('file2 contents', $output2);

        $container->stop();
    }

    public function testShouldCopyFileToContainer(): void
    {
        $localFilePath = sys_get_temp_dir() . '/copy-file-test.txt';
        file_put_contents($localFilePath, 'hello from file');

        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCopyFilesToContainer([[
                'source' => $localFilePath,
                'target' => '/tmp/test-file.txt',
            ]])
            ->start();

        $output = $container->exec(['cat', '/tmp/test-file.txt']);

        self::assertSame('hello from file', $output);

        $container->stop();
    }

    public function testShouldCopyFileWithPermissions(): void
    {
        $localFilePath = sys_get_temp_dir() . '/copy-perms-test.txt';
        file_put_contents($localFilePath, 'check perms');

        $mode = 0o777;

        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCopyFilesToContainer([[
                'source' => $localFilePath,
                'target' => '/tmp/perm-file.txt',
                'mode'   => $mode,
            ]])
            ->start();

        $output = $container->exec(['stat', '-c', '%a', '/tmp/perm-file.txt']);

        self::assertSame('777', trim($output));

        $container->stop();
    }

    public function testShouldReturnFirstMappedPortWithWaitForHostPort(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->withWait(new WaitForHostPort())
            ->start();
        $firstMappedPort = $container->getFirstMappedPort();

        self::assertSame($firstMappedPort, $container->getMappedPort(80));

        $container->stop();
    }

    public function testShouldReturnFirstMappedPortWithWaitForHttp(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->withWait((new WaitForHttp())->withMethod('GET')->withPath('/'))
            ->start();
        $firstMappedPort = $container->getFirstMappedPort();

        self::assertSame($firstMappedPort, $container->getMappedPort(80));

        $container->stop();
    }

    public function testShouldReturnMappedPortWithWaitForHttp(): void
    {
        $container = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->withWait((new WaitForHttp(80))->withMethod('GET')->withPath('/'))
            ->start();
        $mappedPort = $container->getMappedPort(80);

        self::assertSame($mappedPort, $container->getFirstMappedPort());

        $container->stop();
    }

    public function testShouldReachPortThatTheImageDoesNotExpose(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['nc', '-lk', '-p', '8080', '-e', 'echo', 'pong'])
            ->withExposedPorts(8080)
            ->withWait(new WaitForHostPort())
            ->start();
        $this->container = $container;

        // Docker Desktop accepts connections even when it doesn't pass them on, so read what the container sends
        $connection = fsockopen($container->getHost(), $container->getMappedPort(8080), $errorCode, $errorMessage, 5);
        self::assertIsResource($connection, $errorMessage);
        stream_set_timeout($connection, 5);
        self::assertSame("pong\n", fgets($connection));
        fclose($connection);
    }

    public function testShouldReuseWaitForHttpForSeveralContainers(): void
    {
        $waitStrategy = (new WaitForHttp(80))->withPath('/');

        $firstContainer = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->withWait($waitStrategy)
            ->start();
        $firstContainer->stop();

        // The second container must be polled on its own host port, not on the stopped container's one
        $secondContainer = (new GenericContainer('nginx'))
            ->withExposedPorts(80)
            ->withWait($waitStrategy)
            ->start();

        self::assertNotSame($firstContainer->getId(), $secondContainer->getId());

        $secondContainer->stop();
    }

    public function testShouldReachContainerByNetworkAlias(): void
    {
        $dockerClient = DockerContainerClient::getDockerClient();
        $networkName = 'tc-php-test-' . uniqid();
        $network = new NetworksCreatePostBody();
        $network->setName($networkName);
        $dockerClient->networkCreate($network);

        $server = null;
        $client = null;
        try {
            $server = (new GenericContainer('alpine'))
                ->withCommand(['tail', '-f', '/dev/null'])
                ->withNetwork($networkName)
                ->withAliases(['service-a'])
                ->start();

            $client = (new GenericContainer('alpine'))
                ->withCommand(['tail', '-f', '/dev/null'])
                ->withNetwork($networkName)
                ->start();

            // getent prints nothing if the alias does not resolve
            $result = $client->exec(['getent', 'hosts', 'service-a']);

            self::assertMatchesRegularExpression('/\d+\.\d+\.\d+\.\d+\s+service-a/', $result);
        } finally {
            $client?->stop();
            $server?->stop();
            $dockerClient->networkDelete($networkName);
        }
    }

    public function testShouldSetLabels(): void
    {
        $labels = [
            'label-1' => 'value-1',
            'label-2' => 'value-2',
        ];
        $container = (new GenericContainer('alpine'))
            ->withLabels($labels)
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        /** @var ContainersIdJsonGetResponse200|null $inspectResult */
        $inspectResult = $container->getClient()->containerInspect($container->getId());
        $this->assertArrayHasKey('label-1', (array)$inspectResult?->getConfig()?->getLabels());
        $this->assertSame('value-1', ((array)$inspectResult?->getConfig()?->getLabels())['label-1']);
        $this->assertArrayHasKey('label-2', (array)$inspectResult?->getConfig()?->getLabels());
        $this->assertSame('value-2', ((array)$inspectResult?->getConfig()?->getLabels())['label-2']);

        $container->stop();
    }

    public function testShouldSetName(): void
    {
        $name = uniqid('test-container-name-');
        $container = (new GenericContainer('alpine'))
            ->withName($name)
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        /** @var ContainersIdJsonGetResponse200|null $inspectResult */
        $inspectResult = $container->getClient()->containerInspect($container->getId());
        $this->assertSame('/'.$name, $inspectResult?->getName());

        $container->stop();
    }

    public function testShouldSetUser(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withUser('nobody')
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $output = $container->exec(['whoami']);
        $this->assertStringContainsString('nobody', $output);

        $container->stop();
    }

    public function testShouldSetWorkingDir(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withWorkingDir('/tmp')
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $output = $container->exec(['pwd']);
        $this->assertStringContainsString('/tmp', $output);

        $container->stop();
    }

    public function testShouldCaptureStderrWhenCommandFails(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();
        $result = $container->exec(['ls', '/nonexistent/path']);

        self::assertStringContainsString('No such file or directory', $result, 'Expected stderr in the output');

        $container->stop();
    }

    public function testShouldSetEnvironmentVariables(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withEnvironment(['TEST_ENV' => 'testValue'])
            ->start();
        $output = $container->exec(['env']);

        self::assertStringContainsString('TEST_ENV=testValue', $output);

        $container->stop();
    }

    public function testShouldSetHealthCheckCommand(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withHealthCheckCommand('echo "healthy" || exit 1')
            ->start();

        /** @var ContainersIdJsonGetResponse200|null $inspectResult */
        $inspectResult = $container->getClient()->containerInspect($container->getId());
        $healthConfig = $inspectResult?->getConfig()?->getHealthcheck();

        $this->assertNotNull($healthConfig);
        $this->assertEquals(['CMD-SHELL', 'echo "healthy" || exit 1'], $healthConfig->getTest());
        $this->assertSame(1000000000, $healthConfig->getInterval());
        $this->assertSame(3000000000, $healthConfig->getTimeout());
        $this->assertSame(3, $healthConfig->getRetries());

        $container->stop();
    }

    public function testShouldSetEntrypoint(): void
    {
        $container = (new GenericContainer('cristianrgreco/testcontainer:1.1.14'))
            ->withEntrypoint('node')
            ->withCommand(['index.js'])
            ->withExposedPorts(8080)
            ->start();

        /** @var ContainersIdJsonGetResponse200|null $inspectResult */
        $inspectResult = $container->getClient()->containerInspect($container->getId());
        $entrypoint = $inspectResult?->getConfig()?->getEntrypoint() ?? [];

        self::assertContains('node', $entrypoint);

        $container->stop();
    }

    public function testShouldSetMount(): void
    {
        $localPath = __DIR__ . '/../Fixtures/Docker';
        $containerPath = '/mnt/test-data';

        $container = (new GenericContainer('alpine'))
            ->withMount($localPath, $containerPath)
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $result = $container->exec(["cat", $containerPath.'/test.txt']);
        self::assertSame('hello world', $result);

        $container->stop();
    }

    public function testShouldSetTmpfs(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withTmpfs('/mnt/tmpfs')
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        $result = $container->exec(['stat', '-f', '-c', '%T', '/mnt/tmpfs']);
        self::assertSame('tmpfs', $result);

        $container->stop();
    }

    public function testShouldSetPrivilegedMode(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withPrivilegedMode()
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        /** @var ContainersIdJsonGetResponse200|null $inspectResult */
        $inspectResult = $container->getClient()->containerInspect($container->getId());
        $privileged = $inspectResult?->getHostConfig()?->getPrivileged();

        self::assertTrue($privileged);

        $container->stop();
    }

    public function testShouldApplyCreateContainerModifier(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->getHostConfig()?->setExtraHosts(['tc-modifier.test:10.10.10.10']);
            })
            ->start();

        $this->container = $container;

        self::assertStringContainsString("10.10.10.10\ttc-modifier.test", $container->exec(['cat', '/etc/hosts']));
    }

    public function testShouldSetExtraHost(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withExtraHost('tc-extra.test', '10.10.10.11')
            ->start();

        $this->container = $container;

        self::assertStringContainsString("10.10.10.11\ttc-extra.test", $container->exec(['cat', '/etc/hosts']));
    }

    public function testShouldSetSharedMemorySize(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withSharedMemorySize(128 * 1024 * 1024)
            ->start();

        $this->container = $container;

        // Size of /dev/shm in 1K blocks
        self::assertSame('131072', $container->exec(['sh', '-c', "df -k /dev/shm | tail -n 1 | awk '{print \$2}'"]));
    }

    public function testShouldSetNetworkMode(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withNetworkMode('none')
            ->start();

        $this->container = $container;

        // Without a network there is no eth0, only loopback (and kernel tunnel devices on some hosts)
        $interfaces = explode("\n", $container->exec(['ls', '/sys/class/net']));
        self::assertContains('lo', $interfaces);
        self::assertNotContains('eth0', $interfaces);
    }

    public function testShouldRunImageForPlatform(): void
    {
        /** @var SystemInfo $info */
        $info = DockerContainerClient::getDockerClient()->systemInfo();
        $hostArchitecture = $info->getArchitecture() === 'aarch64' ? 'arm64' : 'amd64';
        // Docker Desktop emulates other architectures; elsewhere use the host's own, as emulation may be missing
        $architecture = str_contains((string) $info->getOperatingSystem(), 'Docker Desktop')
            ? ($hostArchitecture === 'arm64' ? 'amd64' : 'arm64')
            : $hostArchitecture;

        // A tag no other test uses, as pulling a platform can replace the local image of the tag
        $container = (new GenericContainer('alpine:3.20'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withPlatform("linux/{$architecture}")
            ->start();

        $this->container = $container;

        self::assertSame($architecture === 'arm64' ? 'aarch64' : 'x86_64', $container->exec(['uname', '-m']));
    }

    public function testShouldRemoveContainerAndReportLogsWhenWaitStrategyFails(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['sh', '-c', 'for i in $(seq 1 15); do echo "line $i"; done; exec tail -f /dev/null'])
            ->withWait(new WaitForLog('this line is never printed', false, 1000));

        try {
            $container->start();
            self::fail('Expected the wait strategy to time out');
        } catch (ContainerWaitingTimeoutException $e) {
            $lastLines = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(6, 15)));
            self::assertSame($lastLines, $e->getContainerLogs());
            self::assertStringEndsWith("\nLast lines of the container log:\n" . $lastLines, $e->getMessage());
        }

        $this->assertContainerRemoved($container->getId());
    }

    public function testShouldRemoveContainerWhenDockerRefusesToStartIt(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['/does-not-exist']);

        try {
            $container->start();
            self::fail('Expected Docker to refuse to start the container');
        } catch (ApiException) {
            // Which error Docker reports for a missing executable depends on its version
        }

        $this->assertContainerRemoved($container->getId());
    }

    public function testShouldRemoveContainerWhenCopyingFilesFails(): void
    {
        $container = (new GenericContainer('alpine'))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->withCopyFilesToContainer([[
                'source' => __DIR__ . '/does-not-exist.txt',
                'target' => '/tmp/file.txt',
            ]]);

        try {
            $container->start();
            self::fail('Expected copying the missing file to fail');
        } catch (InvalidArgumentException) {
            // The container was created before the copy was attempted
        }

        $this->assertContainerRemoved($container->getId());
    }

    private function assertContainerRemoved(string $containerId): void
    {
        self::assertNotSame('', $containerId, 'The container was never created');

        try {
            DockerContainerClient::getDockerClient()->containerInspect($containerId);
            self::fail("Container {$containerId} still exists");
        } catch (ContainerInspectNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }
}
