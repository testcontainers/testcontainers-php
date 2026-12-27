<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Image;

use Docker\API\Model\BuildInfo;
use Docker\API\Model\ErrorDetail;
use Docker\Docker as DockerClient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Exception\ImageBuildException;
use Testcontainers\Image\ImageFromDockerfile;
use Testcontainers\Tests\Fixtures\TestBuildStream;
use Testcontainers\Utils\DockerAuthConfig;
use Testcontainers\Utils\DockerImageName;

/**
 * @covers \Testcontainers\Image\ImageFromDockerfile
 */
class ImageFromDockerfileTest extends TestCase
{
    private string|false $originalAuthConfig = false;

    /** @var list<string> */
    private array $temporaryFiles = [];

    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalAuthConfig = getenv('DOCKER_AUTH_CONFIG');
        putenv('DOCKER_AUTH_CONFIG={}');
        DockerAuthConfig::resetInstance();
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass(DockerContainerClient::class))->getProperty('dockerClient')->setValue(null, null);
        putenv($this->originalAuthConfig === false ? 'DOCKER_AUTH_CONFIG' : 'DOCKER_AUTH_CONFIG=' . $this->originalAuthConfig);
        DockerAuthConfig::resetInstance();
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
        parent::tearDown();
    }

    public function testRejectsInvalidTag(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('InvalidTag is not a valid Docker image name (in InvalidTag)');

        (new ImageFromDockerfile())->withTag('InvalidTag');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidContextPaths(): array
    {
        return [
            'empty' => [''],
            'current directory' => ['.'],
            'absolute' => ['/etc/passwd'],
            'parent directory' => ['../secret.txt'],
        ];
    }

    /**
     * @dataProvider invalidContextPaths
     */
    public function testRejectsInvalidContextPath(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid path in build context: {$path}");

        (new ImageFromDockerfile())->withFileFromString($path, 'content');
    }

    public function testRejectsMissingLocalFile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid file path: /does/not/exist');

        (new ImageFromDockerfile())->withFileFromPath('app.txt', '/does/not/exist');
    }

    public function testRejectsMissingLocalDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Directory not found: /does/not/exist');

        (new ImageFromDockerfile())->withDirectoryFromPath('app', '/does/not/exist');
    }

    public function testRejectsEmptyBuildArgName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Build argument name cannot be empty.');

        (new ImageFromDockerfile())->withBuildArg('', 'value');
    }

    public function testPassesOptionsAndContextToDocker(): void
    {
        $stream = new TestBuildStream();
        $queries = [];
        $headers = [];
        $tarPath = null;
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::once())->method('imageBuild')->willReturnCallback(
            function (mixed $body, array $queryParameters, array $headerParameters) use (&$queries, &$headers, &$tarPath, $stream): TestBuildStream {
                $queries[] = $queryParameters;
                $headers[] = $headerParameters;
                $tarPath = $this->captureTar($body);

                return $stream;
            }
        );
        DockerContainerClient::setDockerClient($docker);

        $image = (new ImageFromDockerfile())
            ->withFileFromString('Dockerfile', "FROM scratch\nCOPY hello.txt /hello.txt\n")
            ->withFileFromString('hello.txt', 'hello')
            ->withTag('my-app:test')
            ->withBuildArg('VERSION', '1.0')
            ->withBuildArgs(['ENV' => 'test'])
            ->withTarget('runtime')
            ->withPlatform('linux/amd64')
            ->withNoCache()
            ->withPull();

        self::assertSame('my-app:test', $image->build('linux/arm64'));

        self::assertSame([[
            't' => 'my-app:test',
            'dockerfile' => 'Dockerfile',
            'buildargs' => '{"VERSION":"1.0","ENV":"test"}',
            'target' => 'runtime',
            'platform' => 'linux/arm64',
            'nocache' => true,
            'pull' => 'true',
        ]], $queries);
        self::assertSame([[]], $headers);
        self::assertNotNull($tarPath);

        $entries = $this->tarEntries($tarPath);
        self::assertContains('Dockerfile', $entries);
        self::assertContains('hello.txt', $entries);
    }

    public function testUsesLocalDockerfileAndRootContextDirectory(): void
    {
        $contextDir = sys_get_temp_dir() . '/tc_build_context_' . uniqid('', true);
        mkdir($contextDir);
        $this->temporaryDirectories[] = $contextDir;
        file_put_contents($contextDir . '/Containerfile', "FROM scratch\nCOPY app.txt /app.txt\n");
        file_put_contents($contextDir . '/app.txt', 'local content');

        $stream = new TestBuildStream();
        $queries = [];
        $tarPath = null;
        $docker = $this->createMock(DockerClient::class);
        $docker->method('imageBuild')->willReturnCallback(
            function (mixed $body, array $queryParameters) use (&$queries, &$tarPath, $stream): TestBuildStream {
                $queries[] = $queryParameters;
                $tarPath = $this->captureTar($body);

                return $stream;
            }
        );
        DockerContainerClient::setDockerClient($docker);

        $tag = (new ImageFromDockerfile())
            ->withDirectoryFromPath('', $contextDir)
            ->withDockerfilePath('Containerfile')
            ->build();

        DockerImageName::parse($tag)->assertValid();
        self::assertStringStartsWith('testcontainers-php/build-', $tag);
        self::assertStringEndsWith(':latest', $tag);
        self::assertSame([[
            't' => $tag,
            'dockerfile' => 'Containerfile',
        ]], $queries);
        self::assertNotNull($tarPath);

        $entries = $this->tarEntries($tarPath);
        self::assertContains('Containerfile', $entries);
        self::assertContains('app.txt', $entries);
    }

    public function testGeneratesUniqueTagWhenNoneConfigured(): void
    {
        $tags = [];
        $stream = new TestBuildStream();
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::exactly(2))->method('imageBuild')->willReturnCallback(
            function (mixed $body, array $queryParameters) use (&$tags, $stream): TestBuildStream {
                self::assertArrayHasKey('t', $queryParameters);
                self::assertIsString($queryParameters['t']);
                $tags[] = $queryParameters['t'];

                return $stream;
            }
        );
        DockerContainerClient::setDockerClient($docker);

        $first = (new ImageFromDockerfile())->withFileFromString('Dockerfile', 'FROM scratch')->build();
        $second = (new ImageFromDockerfile())->withFileFromString('Dockerfile', 'FROM scratch')->build();

        self::assertSame([$first, $second], $tags);
        self::assertNotSame($first, $second);
    }

    public function testSendsRegistryAuthForBaseImages(): void
    {
        putenv('DOCKER_AUTH_CONFIG=' . json_encode([
            'auths' => [
                'https://index.docker.io/v1/' => ['auth' => base64_encode('user:pass')],
                'registry.example.com:5000' => ['auth' => base64_encode('private-user:private-pass')],
            ],
        ]));
        DockerAuthConfig::resetInstance();

        $headers = [];
        $stream = new TestBuildStream();
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::once())->method('imageBuild')->willReturnCallback(
            function (mixed $body, array $queryParameters, array $headerParameters) use (&$headers, $stream): TestBuildStream {
                $headers[] = $headerParameters;

                return $stream;
            }
        );
        DockerContainerClient::setDockerClient($docker);

        (new ImageFromDockerfile())
            ->withFileFromString('Dockerfile', "FROM registry.example.com:5000/base:1\nFROM alpine:3.20\n")
            ->withTag('my-app:test')
            ->build();

        $encodedConfig = $headers[0]['X-Registry-Config'] ?? null;
        self::assertIsString($encodedConfig);
        $decoded = base64_decode($encodedConfig, true);
        self::assertIsString($decoded);

        /** @var array<string, array{username: string, password: string}> $config */
        $config = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['username' => 'user', 'password' => 'pass'], $config['https://index.docker.io/v1/'] ?? null);
        self::assertSame(['username' => 'private-user', 'password' => 'private-pass'], $config['registry.example.com:5000'] ?? null);
    }

    /**
     * @return array<string, array{BuildInfo}>
     */
    public static function buildErrorFrames(): array
    {
        return [
            'error' => [(new BuildInfo())->setError('invalid Dockerfile')],
            'errorDetail' => [(new BuildInfo())->setErrorDetail((new ErrorDetail())->setMessage('missing FROM'))],
        ];
    }

    /**
     * @dataProvider buildErrorFrames
     */
    public function testThrowsAndStopsStreamWhenBuildReportsError(BuildInfo $frame): void
    {
        $stream = new TestBuildStream([$frame]);
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::once())->method('imageBuild')->willReturn($stream);
        DockerContainerClient::setDockerClient($docker);

        $image = (new ImageFromDockerfile())
            ->withFileFromString('Dockerfile', 'FROM scratch')
            ->withTag('my-app:test');

        $expectedMessage = 'Failed to build image my-app:test: ' . ($frame->getError() ?? $frame->getErrorDetail()?->getMessage());
        try {
            $image->build();
            self::fail('Expected the build to fail');
        } catch (ImageBuildException $e) {
            self::assertSame($expectedMessage, $e->getMessage());
        }

        self::assertTrue($stream->stopped);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }

    private function captureTar(mixed $body): string
    {
        self::assertIsResource($body);
        $content = stream_get_contents($body);
        self::assertIsString($content);

        $path = tempnam(sys_get_temp_dir(), 'tc_build_test_');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /**
     * @return list<string>
     */
    private function tarEntries(string $tarPath): array
    {
        $output = [];
        exec('tar -tf ' . escapeshellarg($tarPath) . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        $entries = [];
        foreach ($output as $entry) {
            $entry = preg_replace('#^\./#', '', $entry) ?? $entry;
            $entry = rtrim($entry, '/');
            if ($entry !== '' && $entry !== '.') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
