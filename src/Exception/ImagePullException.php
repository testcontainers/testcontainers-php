<?php

declare(strict_types=1);

namespace Testcontainers\Exception;

class ImagePullException extends \RuntimeException
{
    private string $image;

    public function __construct(string $image, string $reason, ?\Throwable $previous = null)
    {
        $this->image = $image;

        parent::__construct(sprintf('Failed to pull image "%s": %s', $image, $reason), 0, $previous);
    }

    public function getImage(): string
    {
        return $this->image;
    }
}
