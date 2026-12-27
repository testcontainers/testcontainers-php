# Containers

## Starting a container

Start any image with `GenericContainer`:

```php
<?php

use Testcontainers\Container\GenericContainer;

$container = (new GenericContainer('alpine:3.20'))
    ->withCommand(['sleep', 'infinity'])
    ->start();
```

The image name can include a registry, a tag, and a digest, for example `registry.example.com:5000/team/app:1.0@sha256:…`. A digest pins the exact image that gets pulled. Invalid names, such as ones with uppercase letters, are rejected by the constructor with an `InvalidArgumentException`.

To build the image from a Dockerfile or Containerfile instead, see [Building images](building-images.md).

## Common container options

### Environment variables

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withEnvironment([
        'APP_ENV' => 'test',
        'FEATURE_X' => 'enabled',
    ])
    ->start();
```

### Exposed ports

```php
$container = (new GenericContainer('nginx:alpine'))
    ->withExposedPorts(80)
    ->start();

$host = $container->getHost();
$port = $container->getMappedPort(80);
```

### Files and directories

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withCommand(['sleep', 'infinity'])
    ->withCopyFilesToContainer([
        ['source' => __DIR__ . '/app.conf', 'target' => '/etc/app.conf'],
    ])
    ->withCopyContentToContainer([
        ['content' => 'hello from php', 'target' => '/tmp/message.txt'],
    ])
    ->start();
```

### Networking

`withNetwork()` connects the container to an existing Docker network. Create the network before starting the container, for example with `docker network create my-test-network`.

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withNetwork('my-test-network')
    ->withAliases(['service-a'])
    ->start();
```

### User, working directory, labels, and mounts

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withUser('1000:1000')
    ->withWorkingDir('/app')
    ->withLabels(['suite' => 'integration'])
    ->withMount(__DIR__, '/workspace')
    ->start();
```

### tmpfs mounts

`withTmpfs()` mounts an in-memory filesystem at the given container path. The second argument takes mount options and defaults to `rw,noexec`. Modules support it too, which is handy for database data directories such as the [PostgreSQL module](../modules/postgresql.md)'s: data stays in memory instead of being written to disk, which speeds up tests.

```php
$container = (new PostgresContainer('16'))
    ->withTmpfs('/var/lib/postgresql/data', 'rw,size=256m')
    ->start();
```

### Image platform

`withPlatform()` pulls and runs the image for another platform, for example an amd64-only image on an Apple Silicon Mac. Running an architecture other than the Docker host's needs emulation, which Docker Desktop provides. Without Docker's containerd image store, pulling another platform replaces the local image of that tag.

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withCommand(['sleep', 'infinity'])
    ->withPlatform('linux/amd64')
    ->start();
```

### Host settings

`withExtraHost()` adds an `/etc/hosts` entry. Pass `host-gateway` as the IP address to reach the Docker host, for example as `host.docker.internal` on Docker Engine on Linux, where that name isn't defined. `withSharedMemorySize()` sets the size of `/dev/shm` in bytes (Docker's default is 64 MB).

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withCommand(['sleep', 'infinity'])
    ->withExtraHost('host.docker.internal', 'host-gateway')
    ->withSharedMemorySize(256 * 1024 * 1024)
    ->start();
```

### Network mode

`withNetworkMode()` sets Docker's network mode, such as `host`, `none` or `container:<name or ID>`, and is ignored when `withNetwork()` is set. In `host` and `none` mode ports aren't published, so `getMappedPort()` fails; `container:` mode can't be combined with exposed ports, `withHostname()` or `withExtraHost()`.

```php
$container = (new GenericContainer('alpine:3.20'))
    ->withCommand(['sleep', 'infinity'])
    ->withNetworkMode('none')
    ->start();
```

### Low-level container settings

For Docker settings without a `with*()` method, such as capabilities, ulimits or memory limits, `withCreateContainerModifier()` lets you change Docker's container create request, a [docker-php-api](https://github.com/docker-php/docker-php-api) model, just before it's sent. Modifiers run in the order added, after all other settings, so they can override them. The container name and platform aren't part of the request: use `withName()` and `withPlatform()`.

```php
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\ResourcesUlimitsItem;

$container = (new GenericContainer('alpine:3.20'))
    ->withCommand(['sleep', 'infinity'])
    ->withCreateContainerModifier(static function (ContainersCreatePostBody $request): void {
        $request->getHostConfig()
            ?->setCapAdd(['NET_ADMIN'])
            ->setUlimits([(new ResourcesUlimitsItem())->setName('nofile')->setSoft(4096)->setHard(8192)])
            ->setMemory(512 * 1024 * 1024);
    })
    ->start();
```

## Stopping and restarting

```php
$container->restart();
$container->stop();
```

`stop()` stops and removes the container, together with its anonymous volumes. Named volumes and bind mounts are kept.

Related docs: [building images](building-images.md), [wait strategies](wait-strategies.md), [networking](networking.md).
