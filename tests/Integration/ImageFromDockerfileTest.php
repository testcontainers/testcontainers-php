<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Integration;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Exception\ImageBuildException;
use Testcontainers\Image\ImageFromDockerfile;

class ImageFromDockerfileTest extends ContainerTestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->temporaryPaths as $path) {
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testBuildsInlineDockerfileAndRunsContainer(): void
    {
        $image = (new ImageFromDockerfile())
            ->withFileFromString('Dockerfile', "FROM alpine:3.20\nCOPY message.txt /message.txt\n")
            ->withFileFromString('message.txt', 'hello from dockerfile');

        $this->container = (new GenericContainer($image))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        self::assertSame('hello from dockerfile', $this->container->exec(['cat', '/message.txt']));
    }

    public function testBuildsFromLocalContextWithContainerfile(): void
    {
        $contextDir = sys_get_temp_dir() . '/tc_containerfile_context_' . uniqid('', true);
        mkdir($contextDir);
        $this->temporaryPaths[] = $contextDir;

        file_put_contents(
            $contextDir . '/Containerfile',
            "FROM alpine:3.20\nCOPY entrypoint.sh /entrypoint.sh\nCOPY data.txt /data.txt\n"
        );
        file_put_contents($contextDir . '/entrypoint.sh', "#!/bin/sh\necho script-ran\n");
        chmod($contextDir . '/entrypoint.sh', 0o755);
        file_put_contents($contextDir . '/data.txt', 'context data');

        $image = (new ImageFromDockerfile())
            ->withDirectoryFromPath('', $contextDir)
            ->withDockerfilePath('Containerfile');

        $this->container = (new GenericContainer($image))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        self::assertSame('context data', $this->container->exec(['cat', '/data.txt']));
        self::assertSame('yes', $this->container->exec(['sh', '-c', 'test -x /entrypoint.sh && echo yes']));
        self::assertSame('script-ran', $this->container->exec(['/entrypoint.sh']));
    }

    public function testBuildsFromLocalDockerfileAndFiles(): void
    {
        $suffix = uniqid('', true);
        $dockerfile = sys_get_temp_dir() . '/tc_Dockerfile_' . $suffix;
        $appFile = sys_get_temp_dir() . '/tc_app_' . $suffix;
        file_put_contents($dockerfile, "FROM alpine:3.20\nCOPY app.txt /app.txt\n");
        file_put_contents($appFile, 'local file content');
        $this->temporaryPaths[] = $dockerfile;
        $this->temporaryPaths[] = $appFile;

        $reference = (new ImageFromDockerfile())
            ->withDockerfile($dockerfile)
            ->withFileFromPath('app.txt', $appFile)
            ->build();

        $this->container = (new GenericContainer($reference))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        self::assertSame('local file content', $this->container->exec(['cat', '/app.txt']));
    }

    public function testBuildsWithBuildArgsAndTargetStage(): void
    {
        $dockerfile = <<<'DOCKERFILE'
            FROM alpine:3.20 AS builder
            ARG GREETING
            RUN echo "$GREETING" > /greeting.txt

            FROM alpine:3.20 AS runtime
            COPY --from=builder /greeting.txt /greeting.txt
            DOCKERFILE;

        $image = (new ImageFromDockerfile())
            ->withFileFromString('Dockerfile', $dockerfile)
            ->withBuildArg('GREETING', 'hello-from-build-arg')
            ->withTarget('runtime');

        $this->container = (new GenericContainer($image))
            ->withCommand(['tail', '-f', '/dev/null'])
            ->start();

        self::assertSame('hello-from-build-arg', $this->container->exec(['cat', '/greeting.txt']));
    }

    public function testReportsBuildFailure(): void
    {
        $image = (new ImageFromDockerfile())
            ->withFileFromString('Dockerfile', "FROM scratch\nRUN true\n");

        $this->expectException(ImageBuildException::class);
        $this->expectExceptionMessage('Failed to build image');

        $image->build();
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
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
}
