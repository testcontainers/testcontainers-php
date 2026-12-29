<?php

declare(strict_types=1);

namespace Testcontainers\Container;

use Closure;
use Docker\API\Exception\ApiException;
use Docker\API\Exception\ContainerCreateNotFoundException;
use Docker\API\Exception\ImageCreateInternalServerErrorException;
use Docker\API\Exception\ImageCreateNotFoundException;
use Docker\API\Exception\WithResponseInterface;
use Docker\API\Model\ContainerCreateResponse;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\CreateImageInfo;
use Docker\API\Model\EndpointSettings;
use Docker\API\Model\HealthConfig;
use Docker\API\Model\HostConfig;
use Docker\API\Model\Mount;
use Docker\API\Model\NetworkingConfig;
use Docker\API\Model\PortBinding;
use Docker\Docker;
use Docker\Exception\UnexpectedStatusCodeException;
use Docker\Stream\CreateImageStream;
use Docker\Stream\FrameError;
use InvalidArgumentException;
use RuntimeException;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Exception\ContainerException;
use Testcontainers\Exception\ImagePullException;
use Testcontainers\Exception\ImagePullUnauthorizedException;
use Testcontainers\Utils\DockerImageName;
use Testcontainers\Utils\PortGenerator\PortGenerator;
use Testcontainers\Utils\PortGenerator\RandomUniquePortGenerator;
use Testcontainers\Utils\PortNormalizer;
use Testcontainers\Utils\TarBuilder;
use Testcontainers\Wait\WaitForContainer;
use Testcontainers\Wait\WaitStrategy;
use Testcontainers\Utils\DockerAuthConfig;
use Throwable;

/**
 * @template TStarted of StartedGenericContainer = StartedGenericContainer
 */
class GenericContainer implements TestContainer
{
    protected Docker $dockerClient;

    protected string $image;

    protected ?string $name = null;

    /**
     * User-defined key/value metadata.
     * @var array<string, string>|null $labels
     */
    protected ?array $labels = null;

    protected ?string $hostname = null;

    protected string $id;

    /** @var list<string> */
    protected array $command = [];

    protected bool $autoRemove = false;

    protected ?string $entryPoint = null;

    protected ?HealthConfig $healthConfig = null;

    /**
    * @var array<string, string>
    */
    protected array $env = [];

    protected WaitStrategy $waitStrategy;

    /**
     * @deprecated Default host port allocation is handled by the Docker daemon; only used when explicitly configured.
     */
    protected PortGenerator $portGenerator;

    private PortGenerator $defaultPortGenerator;

    private bool $useCustomPortGenerator = false;

    protected bool $isPrivileged = false;

    protected ?string $networkName = null;

    /** @var list<string> */
    protected array $aliases = [];

    protected ?string $user = null;

    protected ?string $workingDir = null;

    /**
     * @var array<array{source: string, target: string, mode?: int}>
     */
    protected array $filesToCopy = [];

    /**
     * @var array<array{source: string, target: string, mode?: int}>
     */
    protected array $directoriesToCopy = [];

    /**
     * @var array<array{content: string, target: string, mode?: int}>
     */
    protected array $contentsToCopy = [];

    protected int $startAttempts = 0;
    protected const MAX_START_ATTEMPTS = 2;

    /** Number of log lines added to the exception when the container fails to start */
    protected const FAILED_START_LOG_LINES = 10;

    /**
     * @var list<Mount>
     */
    protected array $mounts = [];

    /** @var array<string, string> */
    protected array $tmpfs = [];

    /** @var array<string> List of exposed ports in the format ['8080/tcp'] */
    protected array $exposedPorts = [];

    /** @var list<string> Entries for /etc/hosts in the format ['hostname:ip'] */
    private array $extraHosts = [];

    private ?int $sharedMemorySize = null;

    private ?string $networkMode = null;

    private ?string $platform = null;

    /** @var list<Closure(ContainersCreatePostBody): mixed> */
    private array $createContainerModifiers = [];

    /**
     * @throws InvalidArgumentException If the image name is not a valid Docker image name.
     */
    public function __construct(string $image)
    {
        DockerImageName::parse($image)->assertValid();

        $this->image = $image;
        $this->dockerClient = DockerContainerClient::getDockerClient();
        $this->waitStrategy = new WaitForContainer();
        $this->portGenerator = $this->defaultPortGenerator = new RandomUniquePortGenerator();
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @param list<string> $command
     */
    public function withCommand(array $command): static
    {
        $this->command = $command;

        return $this;
    }

    /**
     * @deprecated Not needed: stop() already removes the container. Set AutoRemove via withCreateContainerModifier().
     */
    public function withAutoRemove(bool $autoRemove): static
    {
        $this->autoRemove = $autoRemove;

        return $this;
    }

    /**
     * @param array<array{source: string, target: string, mode?: int}> $files
     */
    public function withCopyFilesToContainer(array $files): static
    {
        $this->filesToCopy = array_merge($this->filesToCopy, $files);

        return $this;
    }

    /**
     * @param array<array{source: string, target: string, mode?: int}> $directories
     */
    public function withCopyDirectoriesToContainer(array $directories): static
    {
        $this->directoriesToCopy = array_merge($this->directoriesToCopy, $directories);

        return $this;
    }

    /**
     * @param array<array{content: string, target: string, mode?: int}> $contents
     */
    public function withCopyContentToContainer(array $contents): static
    {
        $this->contentsToCopy = array_merge($this->contentsToCopy, $contents);

        return $this;
    }

    public function withEntryPoint(string $entryPoint): static
    {
        $this->entryPoint = $entryPoint;

        return $this;
    }

    /**
     * @param array<string, string> $env An array of key-value pairs: $object->withEnvironment(['key1' => 'value1', 'key2' => 'value2']);
     * @return static Returns itself for chaining purposes.
     */
    public function withEnvironment(array $env): static
    {
        foreach ($env as $key => $val) {
            $this->env[$key] = $val;
        }

        return $this;
    }

    public function withWait(WaitStrategy $waitStrategy): static
    {
        $this->waitStrategy = $waitStrategy;

        return $this;
    }

    public function withHealthCheckCommand(
        string $command,
        int $intervalInMilliseconds = 1000,
        int $timeoutInMilliseconds = 3000,
        int $retries = 3,
        int $startPeriodInMilliseconds = 0
    ): static {
        $this->healthConfig = new HealthConfig();
        $this->healthConfig->setTest(['CMD-SHELL', $command]);
        $this->healthConfig->setInterval($intervalInMilliseconds * 1_000_000);
        $this->healthConfig->setTimeout($timeoutInMilliseconds * 1_000_000);
        $this->healthConfig->setRetries($retries);
        $this->healthConfig->setStartPeriod($startPeriodInMilliseconds * 1_000_000);

        return $this;
    }

    public function withHostname(string $hostname): static
    {
        $this->hostname = $hostname;

        return $this;
    }

    public function withMount(string $localPath, string $containerPath): static
    {
        $mount = new Mount();
        $mount->setType('bind');
        $mount->setSource($localPath);
        $mount->setTarget($containerPath);
        $this->mounts[] = $mount;

        return $this;
    }

    public function withTmpfs(string $containerPath, string $options = 'rw,noexec'): static
    {
        $this->tmpfs[$containerPath] = $options;

        return $this;
    }

    /**
     * Add an entry to the container's /etc/hosts.
     *
     * @param string $ipAddress An IP address, or 'host-gateway' for the IP address of the Docker host.
     */
    public function withExtraHost(string $hostname, string $ipAddress): static
    {
        // Docker's API rejects IPv6 addresses in brackets, which the docker CLI accepts
        if (str_starts_with($ipAddress, '[') && str_ends_with($ipAddress, ']')) {
            $ipAddress = substr($ipAddress, 1, -1);
        }
        $this->extraHosts = array_values(array_unique([...$this->extraHosts, "{$hostname}:{$ipAddress}"]));

        return $this;
    }

    /**
     * Set the size of /dev/shm. 0 keeps Docker's default of 64 MB.
     */
    public function withSharedMemorySize(int $bytes): static
    {
        $this->sharedMemorySize = $bytes;

        return $this;
    }

    /**
     * Set Docker's network mode, e.g. 'host', 'none' or 'container:<name or ID>'. Ignored when withNetwork() is set.
     */
    public function withNetworkMode(string $networkMode): static
    {
        $this->networkMode = $networkMode;

        return $this;
    }

    /**
     * Pull and run the image for the given platform, e.g. 'linux/amd64' to run an amd64-only image on ARM.
     *
     * @param string $platform In the format os[/arch[/variant]].
     */
    public function withPlatform(string $platform): static
    {
        $this->platform = $platform;

        return $this;
    }

    /**
     * Add ports to be exposed by the Docker container.
     * This method accepts multiple inputs: single port, multiple ports, or ports with specific protocols
     * to attempt to align with other language implementations.
     *
     * @psalm-param int|string|array<int|string> $ports One or more ports to expose.
     * @return static Fluent interface for chaining.
     */
    public function withExposedPorts(...$ports): static
    {
        foreach ($ports as $port) {
            if (is_array($port)) {
                // Flatten the array and recurse
                $this->withExposedPorts(...$port);
            } else {
                // Handle single port entry, either string or int
                $this->exposedPorts[] = PortNormalizer::normalizePort($port);
            }
        }

        return $this;
    }

    public function withName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @param array<string, string> $labels
     */
    public function withLabels(array $labels): static
    {
        $this->labels = $labels;

        return $this;
    }

    public function withPrivilegedMode(bool $privileged = true): static
    {
        $this->isPrivileged = $privileged;

        return $this;
    }

    public function withNetwork(string $networkName): static
    {
        $this->networkName = $networkName;

        return $this;
    }

    /**
     * @param array<string> $aliases
     */
    public function withAliases(array $aliases): static
    {
        $this->aliases = array_values($aliases);

        return $this;
    }

    public function withPortGenerator(PortGenerator $portGenerator): static
    {
        $this->portGenerator = $portGenerator;
        $this->useCustomPortGenerator = true;

        return $this;
    }

    public function withUser(string $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function withWorkingDir(string $workingDir): static
    {
        $this->workingDir = $workingDir;

        return $this;
    }

    /**
     * Change Docker's container create request directly, for settings without a with*() method.
     * Modifiers run in the order added, after all other settings, on each create attempt.
     *
     * @param Closure(ContainersCreatePostBody): mixed $modifier The return value is ignored.
     */
    public function withCreateContainerModifier(Closure $modifier): static
    {
        $this->createContainerModifiers[] = $modifier;

        return $this;
    }

    /**
     * @return TStarted
     */
    public function start(): StartedGenericContainer
    {
        $this->startAttempts++;
        $containerConfig = $this->createContainerConfig();
        foreach ($this->createContainerModifiers as $modifier) {
            $modifier($containerConfig);
        }
        $queryParameters = [];
        if ($this->name !== null) {
            $queryParameters['name'] = $this->name;
        }
        if ($this->platform !== null) {
            // Without it, Docker uses a local image of another platform and never pulls the requested one
            $queryParameters['platform'] = $this->platform;
        }
        try {
            /** @var ContainerCreateResponse|null $containerCreateResponse */
            $containerCreateResponse = $this->dockerClient->containerCreate($containerConfig, $queryParameters);
            $this->id = $containerCreateResponse?->getId() ?? '';
        } catch (ContainerCreateNotFoundException) {
            if ($this->startAttempts >= self::MAX_START_ATTEMPTS) {
                throw new RuntimeException("Failed to start container after pulling image.");
            }
            // If the image is not found, pull it and try again
            // TODO: add withPullPolicy support
            $this->pullImage();
            return $this->start();
        }

        try {
            if ($this->filesToCopy !== [] || $this->directoriesToCopy !== [] || $this->contentsToCopy !== []) {
                $this->copyToContainer();
            }

            $this->dockerClient->containerStart($this->id);

            /** @var TStarted $startedContainer */
            $startedContainer = $this->createStartedContainer($this->id, $containerConfig);
            $this->waitStrategy->wait($startedContainer);
        } catch (Throwable $e) {
            // The caller gets no started container to stop, so the container would stay behind
            if ($e instanceof ContainerException) {
                $logs = $this->readLastLogLines();
                if ($logs !== null) {
                    $e->attachContainerLogs($logs);
                }
            }
            $this->removeAfterFailedStart();

            throw $e;
        }

        return $startedContainer;
    }

    protected function createStartedContainer(string $id, ContainersCreatePostBody $containerConfig): StartedGenericContainer
    {
        return new StartedGenericContainer($id);
    }

    /**
     * Read the last lines of the container's stdout and stderr, or null if they can't be read.
     */
    private function readLastLogLines(): ?string
    {
        try {
            $stream = $this->dockerClient->containerLogs($this->id, [
                'stdout' => true,
                'stderr' => true,
                'tail' => (string) self::FAILED_START_LOG_LINES,
            ]);
            if ($stream === null) {
                return null;
            }

            $output = '';
            $append = static function (string $chunk) use (&$output): void {
                $output .= $chunk;
            };
            $stream->onStdout($append);
            $stream->onStderr($append);
            $stream->wait();

            return rtrim($output, "\r\n");
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Remove the container, running or not, with its anonymous volumes.
     * Errors are ignored: the failure that made the start fail is the one to report.
     */
    private function removeAfterFailedStart(): void
    {
        if ($this->id === '') {
            return;
        }

        try {
            $this->dockerClient->containerDelete($this->id, ['force' => true, 'v' => true]);
        } catch (Throwable) {
            // Already gone, or Docker is unreachable
        }
    }

    /**
     * Uploads a tar archive containing files/directories/content to the container,
     * extracting it into a chosen directory (`$containerPath`). Allows setting
     * Docker's `noOverwriteDirNonDir` and `copyUIDGID` query parameters.
     *
     * @param string $containerPath Path within the container to extract the tar contents. Must be a directory in the container.
     * @param bool $noOverwriteDirNonDir If true, Docker will error if it would replace an existing directory with a non-directory and vice versa.
     * @param bool $copyUIDGID If true, Docker will attempt to preserve UID/GID from the tar entries.
     * @throws RuntimeException|InvalidArgumentException
     */
    protected function copyToContainer(
        string $containerPath = '/',
        bool $noOverwriteDirNonDir = false,
        bool $copyUIDGID = false
    ): void {
        $tarBuilder = new TarBuilder();
        foreach ($this->filesToCopy as $file) {
            $tarBuilder->addFile($file['source'], $file['target'], $file['mode'] ?? null);
        }

        foreach ($this->directoriesToCopy as $directory) {
            $tarBuilder->addDirectory($directory['source'], $directory['target'], $directory['mode'] ?? null);
        }

        foreach ($this->contentsToCopy as $content) {
            $tarBuilder->addContent($content['content'], $content['target'], $content['mode'] ?? null);
        }

        $tarFilePath = $tarBuilder->buildTarArchive();

        if (!is_file($tarFilePath)) {
            throw new RuntimeException("Tar file does not exist at: $tarFilePath");
        }

        $handle = fopen($tarFilePath, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot open temporary tar archive at: $tarFilePath");
        }

        $queryParams = [
            'path' => $containerPath,
        ];

        if ($noOverwriteDirNonDir) {
            $queryParams['noOverwriteDirNonDir'] = 'true';
        }

        if ($copyUIDGID) {
            $queryParams['copyUIDGID'] = 'true';
        }

        /**
         * TODO: should be improved. Currently without using dummy $result or FETCH_RESPONSE, the request is failing.
         * Probably an issue with the beluga-php/docker-php client library.
         * */
        $result = $this->dockerClient->putContainerArchive(
            $this->id,
            $handle,
            $queryParams,
            $this->dockerClient::FETCH_RESPONSE
        );

        fclose($handle);
        unlink($tarFilePath);
    }


    protected function createContainerConfig(): ContainersCreatePostBody
    {
        $containerCreatePostBody = new ContainersCreatePostBody();
        $containerCreatePostBody->setImage($this->image);
        $containerCreatePostBody->setCmd($this->command);
        $containerCreatePostBody->setLabels($this->labels);
        $containerCreatePostBody->setHostname($this->hostname);
        $containerCreatePostBody->setWorkingDir($this->workingDir);
        $containerCreatePostBody->setUser($this->user);

        $envs = array_map(static fn ($key, $value) => "$key=$value", array_keys($this->env), $this->env);
        $containerCreatePostBody->setEnv($envs);

        // An overriding createHostConfig() may still return null
        $containerCreatePostBody->setHostConfig($this->createHostConfig() ?? new HostConfig());

        if ($this->entryPoint !== null) {
            $containerCreatePostBody->setEntrypoint([$this->entryPoint]);
        }

        if ($this->healthConfig !== null) {
            // Copies, so a modifier's changes don't carry over to the next create attempt
            $containerCreatePostBody->setHealthcheck(clone $this->healthConfig);
        }

        if ($this->networkName !== null) {
            $networkingConfig = new NetworkingConfig();
            $aliases = $this->aliases;
            if ($this->name) {
                $aliases[] = $this->name;
            }
            $endpointSettings = new EndpointSettings();
            $endpointSettings->setNetworkID($this->networkName);
            $endpointSettings->setAliases($aliases);
            $endpointsConfig = [
                $this->networkName => $endpointSettings,
            ];
            $networkingConfig->setEndpointsConfig($endpointsConfig);
            $containerCreatePostBody->setNetworkingConfig($networkingConfig);
        }

        return $containerCreatePostBody;
    }

    /**
     * Never returns null; nullable only so existing overrides stay compatible.
     */
    protected function createHostConfig(): ?HostConfig
    {
        $hostConfig = new HostConfig();

        $hostConfig->setAutoRemove($this->autoRemove);

        if ($this->exposedPorts !== []) {
            $portBindings = $this->createPortBindings();
            $hostConfig->setPortBindings($portBindings);
        }

        if ($this->isPrivileged) {
            $hostConfig->setPrivileged(true);
        }

        if ($this->mounts !== []) {
            // Copies, so a modifier's changes don't carry over to the next create attempt
            $hostConfig->setMounts(array_map(static fn (Mount $mount): Mount => clone $mount, $this->mounts));
        }

        if ($this->tmpfs !== []) {
            $hostConfig->setTmpfs($this->tmpfs);
        }

        if ($this->extraHosts !== []) {
            $hostConfig->setExtraHosts($this->extraHosts);
        }

        if ($this->sharedMemorySize !== null) {
            $hostConfig->setShmSize($this->sharedMemorySize);
        }

        // withNetwork() wins: with both set, Docker ignores one of them or fails to start
        if ($this->networkMode !== null && $this->networkName === null) {
            $hostConfig->setNetworkMode($this->networkMode);
        }

        return $hostConfig;
    }

    /**
     * @return array<string, list<PortBinding>>
     */
    protected function createPortBindings(): array
    {
        $portBindings = [];

        foreach ($this->exposedPorts as $port) {
            $portBinding = new PortBinding();
            if ($this->useCustomPortGenerator || $this->portGenerator !== $this->defaultPortGenerator) {
                $portBinding->setHostPort((string)$this->portGenerator->generatePort());
            }
            $portBinding->setHostIp('0.0.0.0');
            $portBindings[$port] = [$portBinding];
        }

        return $portBindings;
    }

    protected function pullImage(): void
    {
        $imageName = DockerImageName::parse($this->image);

        // Build headers for the request
        $headers = [];

        // Try to get authentication for the registry
        $registry = DockerAuthConfig::getRegistryFromImage($this->image);
        $credentials = DockerAuthConfig::getInstance()->getAuthForRegistry($registry);

        if ($credentials !== null) {
            // Docker expects the X-Registry-Auth header to be a base64-encoded JSON
            $authData = [
                'username' => $credentials['username'],
                'password' => $credentials['password'],
            ];
            $headers['X-Registry-Auth'] = base64_encode(json_encode($authData, JSON_THROW_ON_ERROR));
        }

        $queryParameters = [
            'fromImage' => $imageName->getUnversionedPart(),
            // Pull by digest when one is given, so the pinned image is what gets pulled
            'tag' => $imageName->getDigest() ?? $imageName->getVersionPart(),
        ];
        if ($this->platform !== null) {
            $queryParameters['platform'] = $this->platform;
        }

        try {
            /** @var CreateImageStream|null $imageCreateResponse */
            $imageCreateResponse = $this->dockerClient->imageCreate(null, $queryParameters, $headers);
        } catch (ApiException $e) {
            throw $this->createPullException($this->describePullError($e), $this->getPullStatus($e), $e);
        }

        if ($imageCreateResponse === null) {
            throw new ImagePullException($this->image, 'repository does not exist or no read access');
        }

        $pullError = null;
        $imageCreateResponse->onFrame(static function (CreateImageInfo $frame) use (&$pullError): void {
            $message = FrameError::message($frame);
            if ($message !== null) {
                $pullError ??= $message;
            }
        });
        $imageCreateResponse->wait();

        if ($pullError !== null) {
            throw $this->createPullException($pullError, null);
        }
    }

    private function createPullException(string $reason, ?int $statusCode, ?Throwable $previous = null): ImagePullException
    {
        if ($this->isUnauthorizedPullError($reason, $statusCode)) {
            return new ImagePullUnauthorizedException(
                $this->image,
                DockerAuthConfig::getRegistryFromImage($this->image),
                $reason,
                $previous
            );
        }

        return new ImagePullException($this->image, $reason, $previous);
    }

    private function isUnauthorizedPullError(string $reason, ?int $statusCode): bool
    {
        if ($statusCode !== null) {
            return $statusCode === 401 || $statusCode === 403;
        }

        return preg_match('/unauthorized|authentication required|incorrect username or password|denied/i', $reason) === 1;
    }

    private function getPullStatus(ApiException $e): ?int
    {
        if ($e instanceof WithResponseInterface) {
            return $e->getResponse()?->getStatusCode();
        }

        return null;
    }

    private function describePullError(ApiException $e): string
    {
        if ($e instanceof UnexpectedStatusCodeException) {
            return $e->getErrorMessage();
        }

        if ($e instanceof ImageCreateNotFoundException || $e instanceof ImageCreateInternalServerErrorException) {
            $message = $e->getErrorResponse()->getMessage();
            if (is_string($message) && $message !== '') {
                return $message;
            }
        }

        return $e->getMessage();
    }
}
