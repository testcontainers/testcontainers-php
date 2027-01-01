<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Container;

use Closure;
use Docker\API\Exception\ContainerCreateNotFoundException;
use Docker\API\Exception\ImageCreateNotFoundException;
use Docker\API\Model\ContainerCreateResponse;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\CreateImageInfo;
use Docker\API\Model\ErrorDetail;
use Docker\API\Model\ErrorResponse;
use Docker\API\Model\HostConfig;
use Docker\Docker as DockerClient;
use Docker\Exception\UnexpectedClientErrorException;
use Docker\Stream\CreateImageStream;
use Docker\Stream\DockerRawStream;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Container\StartedTestContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Exception\ContainerWaitingTimeoutException;
use Testcontainers\Exception\ImagePullException;
use Testcontainers\Exception\ImagePullUnauthorizedException;
use Testcontainers\Utils\DockerAuthConfig;
use Testcontainers\Utils\PortGenerator\FixedPortGenerator;
use Testcontainers\Utils\PortGenerator\PortGenerator;
use Testcontainers\Wait\WaitStrategy;
use Throwable;

/**
 * @covers \Testcontainers\Container\GenericContainer
 */
class GenericContainerTest extends TestCase
{
    private const EXTRA_HOST = 'tc-modifier.test:10.10.10.10';

    private const CONTAINER_ID = 'container-id';

    /** @var list<ContainersCreatePostBody> */
    private array $createdBodies = [];

    /** @var list<array<string, string>> Query parameters of each container create request */
    private array $createQueries = [];

    /** @var list<array<string, string>> Query parameters of each image pull request */
    private array $pullQueries = [];

    private string|false $originalAuthConfig = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalAuthConfig = getenv('DOCKER_AUTH_CONFIG');
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass(DockerContainerClient::class))->getProperty('dockerClient')->setValue(null, null);
        putenv($this->originalAuthConfig === false ? 'DOCKER_AUTH_CONFIG' : 'DOCKER_AUTH_CONFIG=' . $this->originalAuthConfig);
        DockerAuthConfig::resetInstance();
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidImageNames(): array
    {
        return [
            'uppercase repository' => ['MyImage:1.0', 'MyImage is not a valid Docker image name (in MyImage:1.0)'],
            'invalid tag' => ['nginx:-bad', '-bad is not a valid image versioning identifier (in nginx:-bad)'],
            'invalid registry port' => [
                'localhost:99999/app:1.0',
                'localhost:99999 is not a valid registry address (in localhost:99999/app:1.0)',
            ],
        ];
    }

    /**
     * The image name is validated before the Docker client is used, so no daemon is needed here.
     *
     * @dataProvider invalidImageNames
     */
    public function testRejectsInvalidImageName(string $image, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new GenericContainer($image);
    }

    /**
     * @return array<string, array{?PortGenerator, ?string}>
     */
    public static function portGenerators(): array
    {
        return [
            'docker allocates by default' => [null, null],
            'port generator' => [new FixedPortGenerator([8080]), '8080'],
        ];
    }

    /**
     * @dataProvider portGenerators
     */
    public function testHostPortOfExposedPort(?PortGenerator $portGenerator, ?string $hostPort): void
    {
        $this->useDockerCapturingCreate();
        $container = (new GenericContainer('nginx'))->withExposedPorts(80);
        if ($portGenerator !== null) {
            $container->withPortGenerator($portGenerator);
        }

        $binding = $this->startAndCaptureCreate($container)->getHostConfig()?->getPortBindings()['80/tcp'][0] ?? null;

        self::assertNotNull($binding);
        self::assertSame($hostPort, $binding->isInitialized('hostPort') ? $binding->getHostPort() : null);
    }

    public function testSubclassCanUseProtectedPortGeneratorProperty(): void
    {
        $this->useDockerCapturingCreate();
        $container = new class ('nginx') extends GenericContainer {
            protected PortGenerator $portGenerator;

            public function __construct(string $image)
            {
                parent::__construct($image);
                $this->withExposedPorts(80);
                $this->portGenerator = new FixedPortGenerator([8081]);
            }
        };

        $binding = $this->startAndCaptureCreate($container)->getHostConfig()?->getPortBindings()['80/tcp'][0] ?? null;

        self::assertNotNull($binding);
        self::assertSame('8081', $binding->getHostPort());
    }

    public function testSendsHostConfigWithoutHostSettings(): void
    {
        $this->useDockerCapturingCreate();
        $hostConfig = $this->startAndCaptureCreate(new GenericContainer('alpine'))->getHostConfig();

        self::assertNotNull($hostConfig);
        self::assertFalse($hostConfig->getAutoRemove());
    }

    public function testSendsAutoRemoveWithoutHostSettings(): void
    {
        $this->useDockerCapturingCreate();
        $body = $this->startAndCaptureCreate((new GenericContainer('alpine'))->withAutoRemove(true));

        self::assertTrue($body->getHostConfig()?->getAutoRemove());
    }

    public function testSendsHostConfigWhenSubclassReturnsNone(): void
    {
        $this->useDockerCapturingCreate();
        $container = new class ('alpine') extends GenericContainer {
            protected function createHostConfig(): ?HostConfig
            {
                return null;
            }
        };

        self::assertNotNull($this->startAndCaptureCreate($container)->getHostConfig());
    }

    /**
     * Docker rejects "HostConfig":[] with a 400, which docker-php reports only as "bad parameter".
     * beluga-php/docker-php-api before 7.1.45.5 encoded an empty host config that way.
     */
    public function testSendsEmptyHostConfigAsJsonObject(): void
    {
        $body = $this->captureCreateJson(static fn (): GenericContainer => new class ('alpine') extends GenericContainer {
            protected function createHostConfig(): ?HostConfig
            {
                return null;
            }
        });

        self::assertStringContainsString('"HostConfig":{}', $body);
    }

    public function testSendsExposedPortsAsJsonObjects(): void
    {
        $body = $this->captureCreateJson(
            static fn (): GenericContainer => (new GenericContainer('alpine'))->withExposedPorts(8080, '53/udp')
        );

        self::assertStringContainsString('"ExposedPorts":{"8080\/tcp":{},"53\/udp":{}}', $body);
    }

    public function testDedicatedHostSettings(): void
    {
        $this->useDockerCapturingCreate();
        $container = (new GenericContainer('alpine'))
            ->withExtraHost('tc-extra.test', '10.10.10.11')
            ->withExtraHost('host.docker.internal', 'host-gateway')
            ->withExtraHost('tc-extra.test', '10.10.10.11')
            ->withExtraHost('tc-ipv6.test', '[::1]')
            ->withSharedMemorySize(128 * 1024 * 1024)
            ->withNetworkMode('none');

        $hostConfig = $this->startAndCaptureCreate($container)->getHostConfig();
        self::assertNotNull($hostConfig);

        self::assertSame(
            ['tc-extra.test:10.10.10.11', 'host.docker.internal:host-gateway', 'tc-ipv6.test:::1'],
            $hostConfig->getExtraHosts()
        );
        self::assertSame(128 * 1024 * 1024, $hostConfig->getShmSize());
        self::assertSame('none', $hostConfig->getNetworkMode());
    }

    public function testNetworkModeIsIgnoredWhenJoiningNetwork(): void
    {
        $this->useDockerCapturingCreate();
        $container = (new GenericContainer('alpine'))
            ->withNetworkMode('none')
            ->withNetwork('tc-test-network');

        $body = $this->startAndCaptureCreate($container);

        self::assertNull($body->getHostConfig()?->getNetworkMode());
        self::assertArrayHasKey('tc-test-network', $body->getNetworkingConfig()?->getEndpointsConfig() ?? []);
    }

    public function testPlatformIsUsedToCreateContainerAndPullImage(): void
    {
        $this->useDockerCapturingCreate(imageMissing: true);

        $this->startAndCaptureCreate((new GenericContainer('alpine:3.20'))->withPlatform('linux/amd64'));

        self::assertSame([['platform' => 'linux/amd64'], ['platform' => 'linux/amd64']], $this->createQueries);
        self::assertSame([['fromImage' => 'alpine', 'tag' => '3.20', 'platform' => 'linux/amd64']], $this->pullQueries);
    }

    public function testSendsNoPlatformByDefault(): void
    {
        $this->useDockerCapturingCreate();

        $this->startAndCaptureCreate(new GenericContainer('alpine'));

        self::assertSame([[]], $this->createQueries);
    }

    public function testPullFailureIncludesHttpErrorMessage(): void
    {
        $failure = new UnexpectedClientErrorException(
            'POST',
            '/images/create',
            'authentication required - incorrect username or password',
            new Response(401, ['Content-Type' => 'application/json'], '{"message":"authentication required"}')
        );
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willThrowException($failure);

        try {
            $this->createPullableContainer('registry.example.com/team/app:1.0')->pull();
            self::fail('Expected pulling the image to fail');
        } catch (ImagePullUnauthorizedException $e) {
            self::assertSame(
                "Failed to pull image \"registry.example.com/team/app:1.0\": authentication required - incorrect username or password\n"
                . 'Authenticate with registry.example.com, for example by running "docker login registry.example.com" or setting DOCKER_AUTH_CONFIG.',
                $e->getMessage()
            );
            self::assertSame('registry.example.com/team/app:1.0', $e->getImage());
            self::assertSame('registry.example.com', $e->getRegistry());
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testForbiddenPullFailureUsesUnauthorizedException(): void
    {
        $failure = new UnexpectedClientErrorException(
            'POST',
            '/images/create',
            'access to the resource is denied',
            new Response(403, ['Content-Type' => 'application/json'], '{"message":"access to the resource is denied"}')
        );
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willThrowException($failure);

        $this->expectException(ImagePullUnauthorizedException::class);

        $this->createPullableContainer('alpine')->pull();
    }

    public function testDockerHubUnauthorizedMessageSuggestsPlainDockerLogin(): void
    {
        $failure = new UnexpectedClientErrorException(
            'POST',
            '/images/create',
            'pull access denied',
            new Response(401, ['Content-Type' => 'application/json'], '{"message":"pull access denied"}')
        );
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willThrowException($failure);

        try {
            $this->createPullableContainer('shyim/private-image')->pull();
            self::fail('Expected pulling the image to fail');
        } catch (ImagePullUnauthorizedException $e) {
            self::assertSame('docker.io', $e->getRegistry());
            self::assertStringContainsString('running "docker login"', $e->getMessage());
        }
    }

    public function testPullFailureIncludesNotFoundErrorMessage(): void
    {
        $failure = new ImageCreateNotFoundException(
            (new ErrorResponse())->setMessage('pull access denied for missing/repo, repository does not exist or may require \'docker login\''),
            new Response(404, ['Content-Type' => 'application/json'], '{}')
        );
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willThrowException($failure);

        try {
            $this->createPullableContainer('missing/repo')->pull();
            self::fail('Expected pulling the image to fail');
        } catch (ImagePullException $e) {
            self::assertNotInstanceOf(ImagePullUnauthorizedException::class, $e);
            self::assertSame(
                'Failed to pull image "missing/repo": pull access denied for missing/repo, repository does not exist or may require \'docker login\'',
                $e->getMessage()
            );
            self::assertSame('missing/repo', $e->getImage());
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testPullFailureFallsBackToNotFoundMessageWithoutErrorBody(): void
    {
        $failure = new ImageCreateNotFoundException(
            new ErrorResponse(),
            new Response(404, ['Content-Type' => 'application/json'], '{}')
        );
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willThrowException($failure);

        try {
            $this->createPullableContainer('missing/repo')->pull();
            self::fail('Expected pulling the image to fail');
        } catch (ImagePullException $e) {
            self::assertSame(
                'Failed to pull image "missing/repo": repository does not exist or no read access',
                $e->getMessage()
            );
        }
    }

    public function testPullFailureWhenDockerReturnsNoStream(): void
    {
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willReturn(null);

        $this->expectException(ImagePullException::class);
        $this->expectExceptionMessage('Failed to pull image "missing/repo": repository does not exist or no read access');

        $this->createPullableContainer('missing/repo')->pull();
    }

    /**
     * @dataProvider pullErrorFrames
     */
    public function testPullFailureIncludesStreamError(CreateImageInfo $frame, string $expectedMessage): void
    {
        $stream = $this->createMock(CreateImageStream::class);
        $stream->method('onFrame')->willReturnCallback(static function (callable $onFrame) use ($frame): void {
            $onFrame($frame);
        });
        $stream->expects(self::once())->method('wait');
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willReturn($stream);

        $this->expectException(ImagePullException::class);
        $this->expectExceptionMessage('Failed to pull image "registry.example.com/team/app:1.0": ' . $expectedMessage);

        $this->createPullableContainer('registry.example.com/team/app:1.0')->pull();
    }

    public function testUnauthorizedStreamErrorUsesUnauthorizedException(): void
    {
        $frame = (new CreateImageInfo())->setErrorDetail((new ErrorDetail())->setMessage('unauthorized: authentication required'));
        $stream = $this->createMock(CreateImageStream::class);
        $stream->method('onFrame')->willReturnCallback(static function (callable $onFrame) use ($frame): void {
            $onFrame($frame);
        });
        $docker = $this->useDockerForPull();
        $docker->method('imageCreate')->willReturn($stream);

        try {
            $this->createPullableContainer('registry.example.com/team/app:1.0')->pull();
            self::fail('Expected pulling the image to fail');
        } catch (ImagePullUnauthorizedException $e) {
            self::assertStringContainsString('unauthorized: authentication required', $e->getMessage());
            self::assertStringContainsString('docker login registry.example.com', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{CreateImageInfo, string}>
     */
    public static function pullErrorFrames(): array
    {
        return [
            'error detail' => [
                (new CreateImageInfo())->setErrorDetail((new ErrorDetail())->setMessage('manifest for image not found')),
                'manifest for image not found',
            ],
            'deprecated error field' => [
                (new CreateImageInfo())->setError('failed to register layer'),
                'failed to register layer',
            ],
        ];
    }

    public function testCreateContainerModifierAcceptsFirstClassCallable(): void
    {
        $this->useDockerCapturingCreate();
        $container = (new GenericContainer('alpine'))
            ->withCreateContainerModifier($this->setModifiedUser(...));

        self::assertSame('modified', $this->startAndCaptureCreate($container)->getUser());
    }

    public function testCreateContainerModifierRunsWhenSubclassBuildsItsOwnRequest(): void
    {
        $this->useDockerCapturingCreate();
        $container = (new class ('alpine') extends GenericContainer {
            protected function createContainerConfig(): ContainersCreatePostBody
            {
                return (new ContainersCreatePostBody())->setImage('alpine')->setHostConfig(new HostConfig());
            }
        })->withCreateContainerModifier(static fn (ContainersCreatePostBody $body) => $body->setUser('modified'));

        self::assertSame('modified', $this->startAndCaptureCreate($container)->getUser());
    }

    public function testCreateContainerModifierChangesCreateRequest(): void
    {
        $this->useDockerCapturingCreate();
        $container = (new GenericContainer('alpine'))
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $body->getHostConfig()?->setExtraHosts([self::EXTRA_HOST]);
            });

        self::assertSame([self::EXTRA_HOST], $this->startAndCaptureCreate($container)->getHostConfig()?->getExtraHosts());
    }

    public function testCreateContainerModifiersRunInOrderAdded(): void
    {
        $this->useDockerCapturingCreate();
        $calls = [];
        $container = (new GenericContainer('alpine'))
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body) use (&$calls): void {
                $calls[] = 'first';
                $body->setUser('first');
            })
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body) use (&$calls): void {
                $calls[] = 'second';
                $body->setUser('second');
            });

        $body = $this->startAndCaptureCreate($container);

        self::assertSame(['first', 'second'], $calls);
        self::assertSame('second', $body->getUser());
    }

    public function testCreateContainerModifierRunsAfterBuiltInSettings(): void
    {
        $this->useDockerCapturingCreate();
        $env = null;
        $container = (new GenericContainer('alpine'))
            ->withPrivilegedMode()
            ->withEnvironment(['A' => '1'])
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body) use (&$env): void {
                $env = $body->getEnv();
                $body->getHostConfig()?->setPrivileged(false);
            });

        $body = $this->startAndCaptureCreate($container);

        self::assertSame(['A=1'], $env);
        self::assertFalse($body->getHostConfig()?->getPrivileged());
    }

    public function testCreateContainerModifierExceptionPreventsCreate(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::never())->method('containerCreate');
        DockerContainerClient::setDockerClient($docker);
        $container = (new GenericContainer('alpine'))
            ->withCreateContainerModifier(static function (): void {
                throw new LogicException('modifier failed');
            });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('modifier failed');

        $container->start();
    }

    public function testCreateContainerModifierChangesDontCarryOverToNextAttempt(): void
    {
        $this->useDockerCapturingCreate();
        $container = (new GenericContainer('alpine'))
            ->withHealthCheckCommand('true', retries: 1)
            ->withMount('/tmp', '/data')
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body): void {
                $healthcheck = $body->getHealthcheck();
                $healthcheck?->setRetries((int) $healthcheck->getRetries() + 1);
                foreach ($body->getHostConfig()?->getMounts() ?? [] as $mount) {
                    // Toggles, so a mount shared between attempts would flip back
                    $mount->setReadOnly(!$mount->getReadOnly());
                }
            });

        $this->startAndCaptureCreate($container);
        $body = $this->startAndCaptureCreate($container);

        self::assertSame(2, $body->getHealthcheck()?->getRetries());
        $mount = $body->getHostConfig()?->getMounts()[0] ?? null;
        self::assertNotNull($mount);
        self::assertTrue($mount->getReadOnly());
    }

    public function testCreateContainerModifierRunsOnRetryAfterPull(): void
    {
        $this->useDockerCapturingCreate(imageMissing: true);
        $modifierCalls = 0;
        $container = (new GenericContainer('alpine'))
            ->withCreateContainerModifier(static function (ContainersCreatePostBody $body) use (&$modifierCalls): void {
                $modifierCalls++;
                $hostConfig = $body->getHostConfig();
                $hostConfig?->setExtraHosts([...($hostConfig->getExtraHosts() ?? []), self::EXTRA_HOST]);
            });

        $body = $this->startAndCaptureCreate($container);

        self::assertCount(1, $this->pullQueries);
        self::assertSame(2, $modifierCalls);
        self::assertSame([self::EXTRA_HOST], $body->getHostConfig()?->getExtraHosts());
    }

    public function testRemovesContainerAndAttachesLogsWhenWaitStrategyFails(): void
    {
        $calls = [];
        $docker = $this->useDockerCreatingContainer();
        $docker->expects(self::once())
            ->method('containerLogs')
            ->with(self::CONTAINER_ID, ['stdout' => true, 'stderr' => true, 'tail' => '10'])
            ->willReturnCallback(function () use (&$calls): DockerRawStream {
                $calls[] = 'logs';

                return $this->logStream([[1, "starting\n"], [2, "cannot bind port\n"]]);
            });
        $docker->expects(self::once())
            ->method('containerDelete')
            ->with(self::CONTAINER_ID, ['force' => true, 'v' => true])
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'delete';
            });
        $failure = new ContainerWaitingTimeoutException(self::CONTAINER_ID);
        $container = (new GenericContainer('alpine'))->withWait($this->waitThatThrows($failure));

        try {
            $container->start();
            self::fail('Expected the wait strategy failure');
        } catch (ContainerWaitingTimeoutException $e) {
            self::assertSame($failure, $e);
        }

        // The logs must be read while the container still exists
        self::assertSame(['logs', 'delete'], $calls);
        self::assertSame("starting\ncannot bind port", $failure->getContainerLogs());
        self::assertSame(
            'Timeout reached while waiting for container ' . self::CONTAINER_ID
            . "\nLast lines of the container log:\nstarting\ncannot bind port",
            $failure->getMessage()
        );
    }

    public function testRemovesContainerWhenWaitStrategyThrowsOtherException(): void
    {
        $docker = $this->useDockerCreatingContainer();
        $docker->expects(self::never())->method('containerLogs');
        $docker->expects(self::once())->method('containerDelete')->with(self::CONTAINER_ID, ['force' => true, 'v' => true]);
        $failure = new LogicException('custom wait failed');
        $container = (new GenericContainer('alpine'))->withWait($this->waitThatThrows($failure));

        try {
            $container->start();
            self::fail('Expected the wait strategy failure');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
            self::assertSame('custom wait failed', $e->getMessage());
        }
    }

    public function testRemovesContainerWhenDockerRefusesToStartIt(): void
    {
        $failure = new RuntimeException('start refused');
        $docker = $this->useDockerCreatingContainer();
        $docker->method('containerStart')->willThrowException($failure);
        $docker->expects(self::never())->method('containerLogs');
        $docker->expects(self::once())->method('containerDelete')->with(self::CONTAINER_ID, ['force' => true, 'v' => true]);

        try {
            (new GenericContainer('alpine'))->start();
            self::fail('Expected the start failure');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    public function testRemovesContainerWhenCopyingFilesFails(): void
    {
        $docker = $this->useDockerCreatingContainer();
        $docker->expects(self::never())->method('containerStart');
        $docker->expects(self::once())->method('containerDelete')->with(self::CONTAINER_ID, ['force' => true, 'v' => true]);
        $container = (new GenericContainer('alpine'))
            ->withCopyFilesToContainer([['source' => __DIR__ . '/does-not-exist.txt', 'target' => '/tmp/file.txt']]);

        $this->expectException(InvalidArgumentException::class);

        $container->start();
    }

    public function testReportsStartFailureWhenCleanupFails(): void
    {
        $docker = $this->useDockerCreatingContainer();
        $docker->method('containerLogs')->willThrowException(new RuntimeException('logs failed'));
        $docker->expects(self::once())
            ->method('containerDelete')
            ->willThrowException(new RuntimeException('delete failed'));
        $failure = new ContainerWaitingTimeoutException(self::CONTAINER_ID);
        $container = (new GenericContainer('alpine'))->withWait($this->waitThatThrows($failure));

        try {
            $container->start();
            self::fail('Expected the wait strategy failure');
        } catch (ContainerWaitingTimeoutException $e) {
            self::assertSame($failure, $e);
        }

        self::assertNull($failure->getContainerLogs());
        self::assertSame('Timeout reached while waiting for container ' . self::CONTAINER_ID, $failure->getMessage());
    }

    public function testKeepsContainerWhenStartSucceeds(): void
    {
        $docker = $this->useDockerCreatingContainer();
        $docker->expects(self::never())->method('containerLogs');
        $docker->expects(self::never())->method('containerDelete');
        $container = (new GenericContainer('alpine'))->withWait($this->waitThatThrows(null));

        self::assertSame(self::CONTAINER_ID, $container->start()->getId());
    }

    /**
     * Start the container against a client that intercepts the create request, and return the request's JSON.
     *
     * @param Closure(): GenericContainer $createContainer Called once the client is replaced.
     */
    private function captureCreateJson(Closure $createContainer): string
    {
        $httpClient = new class () implements ClientInterface {
            public ?string $createBody = null;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                if (str_ends_with($request->getUri()->getPath(), '/containers/create')) {
                    $this->createBody = (string) $request->getBody();
                    throw new RuntimeException('created');
                }

                return new Response(200, ['Content-Type' => 'application/json'], '{}');
            }
        };
        DockerContainerClient::setDockerClient(DockerClient::create($httpClient));

        try {
            $createContainer()->start();
            self::fail('Expected the create request to be intercepted');
        } catch (RuntimeException $e) {
            self::assertSame('created', $e->getMessage());
        }

        self::assertNotNull($httpClient->createBody);

        return $httpClient->createBody;
    }

    /**
     * Replace the Docker client with a mock that creates the container, so start() goes on to the steps
     * after it. Call this before creating the container: its constructor fetches the client.
     */
    private function useDockerCreatingContainer(): DockerClient&MockObject
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturn((new ContainerCreateResponse())->setId(self::CONTAINER_ID));
        DockerContainerClient::setDockerClient($docker);

        return $docker;
    }

    private function waitThatThrows(?Throwable $failure): WaitStrategy
    {
        return new class ($failure) implements WaitStrategy {
            public function __construct(private ?Throwable $failure)
            {
            }

            public function wait(StartedTestContainer $container): void
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }
            }
        };
    }

    /**
     * Build the stream Docker sends for container logs: frames with an 8-byte header holding
     * the stream type (1 for stdout, 2 for stderr) and the payload size.
     *
     * @param list<array{int, string}> $frames
     */
    private function logStream(array $frames): DockerRawStream
    {
        $bytes = '';
        foreach ($frames as [$type, $payload]) {
            $bytes .= pack('C4N', $type, 0, 0, 0, strlen($payload)) . $payload;
        }

        return new DockerRawStream(Stream::create($bytes));
    }

    /**
     * Replace the Docker client with a mock whose containerCreate() records the request and then fails,
     * so start() stops right after building it. With $imageMissing, the first create reports a missing image,
     * so start() pulls it and tries again. Call this before creating the container: its constructor
     * fetches the client.
     */
    private function useDockerCapturingCreate(bool $imageMissing = false): void
    {
        // No saved logins, so pulling doesn't run a credential helper
        putenv('DOCKER_AUTH_CONFIG={}');
        DockerAuthConfig::resetInstance();

        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturnCallback(
            /** @param array<string, string> $queryParameters */
            function (ContainersCreatePostBody $body, array $queryParameters) use (&$imageMissing): never {
                $this->createdBodies[] = $body;
                $this->createQueries[] = $queryParameters;
                if ($imageMissing) {
                    $imageMissing = false;
                    throw new ContainerCreateNotFoundException(new ErrorResponse(), $this->createMock(ResponseInterface::class));
                }
                throw new RuntimeException('created');
            }
        );
        $docker->method('imageCreate')->willReturnCallback(
            /** @param array<string, string> $queryParameters */
            function (?string $body, array $queryParameters): CreateImageStream {
                $this->pullQueries[] = $queryParameters;

                return $this->createMock(CreateImageStream::class);
            }
        );
        DockerContainerClient::setDockerClient($docker);
    }

    private function setModifiedUser(ContainersCreatePostBody $body): void
    {
        $body->setUser('modified');
    }

    private function useDockerForPull(): DockerClient&MockObject
    {
        // No saved logins, so pulling doesn't run a credential helper
        putenv('DOCKER_AUTH_CONFIG={}');
        DockerAuthConfig::resetInstance();

        $docker = $this->createMock(DockerClient::class);
        DockerContainerClient::setDockerClient($docker);

        return $docker;
    }

    private function createPullableContainer(string $image): PullableGenericContainer
    {
        return new PullableGenericContainer($image);
    }

    private function startAndCaptureCreate(GenericContainer $container): ContainersCreatePostBody
    {
        try {
            $container->start();
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'created') {
                throw $e;
            }
        }

        $body = end($this->createdBodies);
        self::assertInstanceOf(ContainersCreatePostBody::class, $body, 'No container create request was sent');

        return $body;
    }
}

class PullableGenericContainer extends GenericContainer
{
    public function pull(): void
    {
        $this->pullImage();
    }
}
