<?php

declare(strict_types=1);

namespace Testcontainers\Wait;

use Testcontainers\Container\StartedTestContainer;

abstract class BaseWaitStrategy implements WaitStrategy
{
    public const DEFAULT_TIMEOUT = 60_000;

    public const DEFAULT_POLL_INTERVAL = 500;

    public function __construct(
        protected int $timeout = self::DEFAULT_TIMEOUT,
        protected int $pollInterval = self::DEFAULT_POLL_INTERVAL
    ) {
    }

    abstract public function wait(StartedTestContainer $container): void;

    public function withTimeout(int $timeout): static
    {
        $this->timeout = $timeout;
        return $this;
    }

    public function withPollInterval(int $pollInterval): static
    {
        $this->pollInterval = $pollInterval;
        return $this;
    }
}
