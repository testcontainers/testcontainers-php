<?php

declare(strict_types=1);

namespace Testcontainers\Exception;

class ContainerException extends \RuntimeException
{
    protected string $containerId;

    protected ?string $containerLogs = null;

    public function __construct(string $message, string $containerId = '', ?\Throwable $previous = null)
    {
        $this->containerId = $containerId;
        parent::__construct($message, 0, $previous);
    }

    public function getContainerId(): string
    {
        return $this->containerId;
    }

    /**
     * The last lines the container logged before a failed start removed it, or null if they were not read.
     */
    public function getContainerLogs(): ?string
    {
        return $this->containerLogs;
    }

    /**
     * Keep the given log lines and add them to the message. Logs attached earlier are kept as they are.
     */
    public function attachContainerLogs(string $logs): void
    {
        if ($this->containerLogs !== null) {
            return;
        }

        $this->containerLogs = $logs;
        if ($logs !== '') {
            $this->message .= "\nLast lines of the container log:\n" . $logs;
        }
    }
}
