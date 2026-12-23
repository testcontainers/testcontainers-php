<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Exception;

use PHPUnit\Framework\TestCase;
use Testcontainers\Exception\ContainerException;

/**
 * @covers \Testcontainers\Exception\ContainerException
 */
class ContainerExceptionTest extends TestCase
{
    public function testHasNoContainerLogsByDefault(): void
    {
        $exception = new ContainerException('start failed', 'container-id');

        self::assertNull($exception->getContainerLogs());
        self::assertSame('start failed', $exception->getMessage());
    }

    public function testAttachedContainerLogsAreAddedToMessage(): void
    {
        $exception = new ContainerException('start failed', 'container-id');

        $exception->attachContainerLogs("first line\nsecond line");

        self::assertSame("first line\nsecond line", $exception->getContainerLogs());
        self::assertSame("start failed\nLast lines of the container log:\nfirst line\nsecond line", $exception->getMessage());
    }

    public function testEmptyContainerLogsLeaveMessageUnchanged(): void
    {
        $exception = new ContainerException('start failed', 'container-id');

        $exception->attachContainerLogs('');

        self::assertSame('', $exception->getContainerLogs());
        self::assertSame('start failed', $exception->getMessage());
    }

    public function testContainerLogsAreAttachedOnlyOnce(): void
    {
        $exception = new ContainerException('start failed', 'container-id');

        $exception->attachContainerLogs('first');
        $exception->attachContainerLogs('second');

        self::assertSame('first', $exception->getContainerLogs());
        self::assertSame("start failed\nLast lines of the container log:\nfirst", $exception->getMessage());
    }
}
