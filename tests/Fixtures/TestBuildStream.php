<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Fixtures;

use Docker\API\Model\BuildInfo;
use Docker\Stream\BuildStream;

/**
 * In-memory BuildStream for unit tests.
 */
class TestBuildStream extends BuildStream
{
    public bool $stopped = false;

    /** @var list<callable> */
    private array $callbacks = [];

    /**
     * @param list<BuildInfo> $frames
     */
    public function __construct(private readonly array $frames = [])
    {
    }

    public function onFrame(callable $onNewFrame): void
    {
        $this->callbacks[] = $onNewFrame;
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    public function wait(): void
    {
        foreach ($this->frames as $frame) {
            foreach ($this->callbacks as $callback) {
                $callback($frame);
            }

            if ($this->stopped) {
                return;
            }
        }
    }
}
