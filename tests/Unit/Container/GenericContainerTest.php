<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Container;

use Docker\API\Exception\ContainerCreateNotFoundException;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\ErrorResponse;
use Docker\API\Model\HostConfig;
use Docker\Docker as DockerClient;
use Docker\Stream\CreateImageStream;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Utils\DockerAuthConfig;
use Testcontainers\Utils\PortGenerator\FixedPortGenerator;
use Testcontainers\Utils\PortGenerator\PortGenerator;

/**
 * @covers \Testcontainers\Container\GenericContainer
 */
class GenericContainerTest extends TestCase
{
    private const EXTRA_HOST = 'tc-modifier.test:10.10.10.10';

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
        $container = new class ('alpine') extends GenericContainer {
            protected function createHostConfig(): ?HostConfig
            {
                return null;
            }
        };

        try {
            $container->start();
            self::fail('Expected the create request to be intercepted');
        } catch (RuntimeException $e) {
            self::assertSame('created', $e->getMessage());
        }

        self::assertNotNull($httpClient->createBody);
        self::assertStringContainsString('"HostConfig":{}', $httpClient->createBody);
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
