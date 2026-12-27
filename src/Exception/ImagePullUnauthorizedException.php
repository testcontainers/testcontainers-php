<?php

declare(strict_types=1);

namespace Testcontainers\Exception;

class ImagePullUnauthorizedException extends ImagePullException
{
    private string $registry;

    public function __construct(string $image, string $registry, string $reason, ?\Throwable $previous = null)
    {
        $this->registry = $registry;
        $loginCommand = $registry === 'docker.io' ? 'docker login' : sprintf('docker login %s', $registry);

        parent::__construct(
            $image,
            sprintf(
                "%s\nAuthenticate with %s, for example by running \"%s\" or setting DOCKER_AUTH_CONFIG.",
                $reason,
                $registry,
                $loginCommand
            ),
            $previous
        );
    }

    public function getRegistry(): string
    {
        return $this->registry;
    }
}
