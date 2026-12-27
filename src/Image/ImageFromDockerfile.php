<?php

declare(strict_types=1);

namespace Testcontainers\Image;

use Docker\API\Model\BuildInfo;
use Docker\Stream\BuildStream;
use InvalidArgumentException;
use RuntimeException;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Exception\ImageBuildException;
use Testcontainers\Utils\DockerAuthConfig;
use Testcontainers\Utils\DockerImageName;
use Testcontainers\Utils\TarBuilder;

/**
 * Builds a Docker image from a Dockerfile or Containerfile build context.
 */
class ImageFromDockerfile
{
    /**
     * @var list<array{source: string, target: string, mode: int|null}>
     */
    private array $files = [];

    /**
     * @var list<array{source: string, target: string, mode: int|null}>
     */
    private array $directories = [];

    /**
     * @var list<array{content: string, target: string, mode: int|null}>
     */
    private array $contents = [];

    private ?string $tag = null;

    private string $dockerfilePath = 'Dockerfile';

    /**
     * @var array<string, string>
     */
    private array $buildArgs = [];

    private ?string $target = null;

    private ?string $platform = null;

    private bool $noCache = false;

    private bool $pull = false;

    /**
     * Add an inline file to the build context.
     */
    public function withFileFromString(string $path, string $content, ?int $mode = null): static
    {
        $this->assertFilePath($path);
        $this->assertMode($mode);

        $this->contents[] = [
            'content' => $content,
            'target' => $path,
            'mode' => $mode,
        ];

        return $this;
    }

    /**
     * Add a local file to the build context under the given path.
     */
    public function withFileFromPath(string $path, string $sourcePath, ?int $mode = null): static
    {
        $this->assertFilePath($path);
        $this->assertMode($mode);

        if (!is_file($sourcePath)) {
            throw new InvalidArgumentException("Invalid file path: {$sourcePath}");
        }

        $this->files[] = [
            'source' => $sourcePath,
            'target' => $path,
            'mode' => $mode,
        ];

        return $this;
    }

    /**
     * Add a local directory, recursively, to the build context under the given path.
     * An empty path or '.' adds the directory contents at the context root.
     */
    public function withDirectoryFromPath(string $path, string $sourcePath, ?int $mode = null): static
    {
        $this->assertDirectoryPath($path);
        $this->assertMode($mode);

        if (!is_dir($sourcePath)) {
            throw new InvalidArgumentException("Directory not found: {$sourcePath}");
        }

        $this->directories[] = [
            'source' => $sourcePath,
            'target' => $path,
            'mode' => $mode,
        ];

        return $this;
    }

    /**
     * Add a local Dockerfile/Containerfile to the build context and build with it.
     */
    public function withDockerfile(string $sourcePath, string $pathInContext = 'Dockerfile'): static
    {
        $this->assertFilePath($pathInContext);

        return $this
            ->withFileFromPath($pathInContext, $sourcePath)
            ->withDockerfilePath($pathInContext);
    }

    /**
     * Set the path of the Dockerfile/Containerfile inside the build context, like `docker build -f`.
     */
    public function withDockerfilePath(string $path): static
    {
        $this->assertFilePath($path);
        $this->dockerfilePath = $path;

        return $this;
    }

    /**
     * Set the tag of the built image. A unique tag is generated when none is set.
     */
    public function withTag(string $tag): static
    {
        DockerImageName::parse($tag)->assertValid();
        $this->tag = $tag;

        return $this;
    }

    public function withBuildArg(string $name, string $value): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('Build argument name cannot be empty.');
        }

        $this->buildArgs[$name] = $value;

        return $this;
    }

    /**
     * @param array<string, string> $args
     */
    public function withBuildArgs(array $args): static
    {
        foreach ($args as $name => $value) {
            $this->withBuildArg($name, $value);
        }

        return $this;
    }

    /**
     * Build a specific stage of a multi-stage Dockerfile.
     */
    public function withTarget(string $target): static
    {
        $this->target = $target;

        return $this;
    }

    /**
     * Build the image for the given platform, e.g. 'linux/amd64'.
     */
    public function withPlatform(string $platform): static
    {
        $this->platform = $platform;

        return $this;
    }

    public function withNoCache(bool $noCache = true): static
    {
        $this->noCache = $noCache;

        return $this;
    }

    public function withPull(bool $pull = true): static
    {
        $this->pull = $pull;

        return $this;
    }

    /**
     * Build the image and return its image reference (tag).
     *
     * @param string|null $platform Overrides the platform set with withPlatform().
     * @throws ImageBuildException If Docker reports an error while building the image.
     */
    public function build(?string $platform = null): string
    {
        $tag = $this->tag ?? $this->generateTag();
        $queryParameters = $this->createQueryParameters($tag, $platform ?? $this->platform);
        $headers = $this->createAuthHeaders();

        $tarPath = null;
        $handle = null;

        try {
            $tarBuilder = new TarBuilder();
            foreach ($this->files as $file) {
                $tarBuilder->addFile($file['source'], $file['target'], $file['mode']);
            }
            foreach ($this->directories as $directory) {
                $tarBuilder->addDirectory($directory['source'], $directory['target'], $directory['mode']);
            }
            foreach ($this->contents as $content) {
                $tarBuilder->addContent($content['content'], $content['target'], $content['mode']);
            }

            $tarPath = $tarBuilder->buildTarArchive();
            $handle = fopen($tarPath, 'rb');
            if ($handle === false) {
                throw new RuntimeException("Cannot open temporary tar archive at: {$tarPath}");
            }

            $buildStream = DockerContainerClient::getDockerClient()->imageBuild($handle, $queryParameters, $headers);
            if (!$buildStream instanceof BuildStream) {
                throw new RuntimeException('Docker did not return a build stream.');
            }

            $error = null;
            $buildStream->onFrame(static function (BuildInfo $info) use (&$error, $buildStream): void {
                if ($error !== null) {
                    return;
                }

                $message = $info->getError() ?? $info->getErrorDetail()?->getMessage();
                if ($message !== null && $message !== '') {
                    $error = $message;
                    $buildStream->stop();
                }
            });
            $buildStream->wait();

            if ($error !== null) {
                throw new ImageBuildException("Failed to build image {$tag}: {$error}");
            }

            return $tag;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($tarPath !== null && is_file($tarPath)) {
                unlink($tarPath);
            }
        }
    }

    /**
     * @return array{
     *     t: string,
     *     dockerfile: string,
     *     buildargs?: string,
     *     target?: string,
     *     platform?: string,
     *     nocache?: bool,
     *     pull?: string,
     * }
     */
    private function createQueryParameters(string $tag, ?string $platform): array
    {
        $queryParameters = [
            't' => $tag,
            'dockerfile' => $this->dockerfilePath,
        ];

        if ($this->buildArgs !== []) {
            $queryParameters['buildargs'] = json_encode($this->buildArgs, JSON_THROW_ON_ERROR);
        }
        if ($this->target !== null) {
            $queryParameters['target'] = $this->target;
        }
        if ($platform !== null) {
            $queryParameters['platform'] = $platform;
        }
        if ($this->noCache) {
            $queryParameters['nocache'] = true;
        }
        if ($this->pull) {
            $queryParameters['pull'] = 'true';
        }

        return $queryParameters;
    }

    /**
     * @return array<string, string>
     */
    private function createAuthHeaders(): array
    {
        $authConfigs = DockerAuthConfig::getInstance()->getAuthConfigs($this->registriesFromDockerfile());
        if ($authConfigs === []) {
            return [];
        }

        return [
            'X-Registry-Config' => base64_encode(json_encode($authConfigs, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @return list<string>
     */
    private function registriesFromDockerfile(): array
    {
        $dockerfile = $this->readDockerfileContent();
        if ($dockerfile === null) {
            return [];
        }

        $registries = [];
        foreach (preg_split('/\R/', $dockerfile) ?: [] as $line) {
            if (preg_match('/^\s*FROM\s+(?:--platform=\S+\s+)?(\S+)/i', $line, $matches) !== 1) {
                continue;
            }

            $image = $matches[1];
            if (str_contains($image, '$')) {
                continue;
            }

            try {
                $imageName = DockerImageName::parse($image);
                $imageName->assertValid();
            } catch (InvalidArgumentException) {
                continue;
            }

            $registry = $imageName->getRegistry();
            $registries[] = $registry !== '' ? $registry : 'docker.io';
        }

        return array_values(array_unique($registries));
    }

    private function readDockerfileContent(): ?string
    {
        $dockerfilePath = ltrim($this->dockerfilePath, '/');

        for ($i = count($this->contents) - 1; $i >= 0; $i--) {
            if (ltrim($this->contents[$i]['target'], '/') === $dockerfilePath) {
                return $this->contents[$i]['content'];
            }
        }

        for ($i = count($this->directories) - 1; $i >= 0; $i--) {
            $target = trim($this->directories[$i]['target'], '/');
            if ($target === '' || $target === '.') {
                $path = rtrim($this->directories[$i]['source'], '/') . '/' . $dockerfilePath;
            } elseif (str_starts_with($dockerfilePath, $target . '/')) {
                $path = rtrim($this->directories[$i]['source'], '/') . '/' . substr($dockerfilePath, strlen($target) + 1);
            } else {
                continue;
            }

            if (is_file($path)) {
                $content = file_get_contents($path);
                if ($content !== false) {
                    return $content;
                }
            }
        }

        for ($i = count($this->files) - 1; $i >= 0; $i--) {
            if (ltrim($this->files[$i]['target'], '/') === $dockerfilePath) {
                $content = file_get_contents($this->files[$i]['source']);
                if ($content !== false) {
                    return $content;
                }
            }
        }

        return null;
    }

    private function generateTag(): string
    {
        return 'testcontainers-php/build-' . bin2hex(random_bytes(8)) . ':latest';
    }

    private function assertFilePath(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);
        if (
            $normalized === ''
            || $normalized === '.'
            || str_starts_with($normalized, '/')
            || in_array('..', explode('/', $normalized), true)
        ) {
            throw new InvalidArgumentException("Invalid path in build context: {$path}");
        }
    }

    private function assertDirectoryPath(string $path): void
    {
        if ($path === '' || $path === '.') {
            return;
        }

        $this->assertFilePath($path);
    }

    private function assertMode(?int $mode): void
    {
        if ($mode !== null && ($mode < 0 || $mode > 0o777)) {
            throw new InvalidArgumentException("Invalid mode: {$mode}");
        }
    }
}
