# Building images

Most tests can run an existing image, but sometimes you need to build one from a Dockerfile or Containerfile. `ImageFromDockerfile` collects a build context and builds it with Docker when the container starts, or when `build()` is called explicitly.

## Inline Dockerfile

Files can be added to the build context as strings:

```php
<?php

use Testcontainers\Container\GenericContainer;
use Testcontainers\Image\ImageFromDockerfile;

$image = (new ImageFromDockerfile())
    ->withFileFromString('Dockerfile', <<<'DOCKERFILE'
        FROM alpine:3.20
        COPY hello.txt /hello.txt
        DOCKERFILE)
    ->withFileFromString('hello.txt', 'hello');

$container = (new GenericContainer($image))
    ->withCommand(['sleep', 'infinity'])
    ->start();

echo $container->exec(['cat', '/hello.txt']);
```

## Local context and Containerfiles

`withDirectoryFromPath()` adds a local directory recursively; the first argument is the path inside the build context, and an empty string or `.` puts it at the context root. `withFileFromPath()` adds a single local file.

`withDockerfile()` adds a local Dockerfile to the context root and builds with it. To use a file already in the context with a different name, such as a `Containerfile`, set it with `withDockerfilePath()`:

```php
$image = (new ImageFromDockerfile())
    ->withDirectoryFromPath('', __DIR__ . '/docker-context')
    ->withDockerfilePath('Containerfile');
```

Or add files individually:

```php
$image = (new ImageFromDockerfile())
    ->withDockerfile(__DIR__ . '/Dockerfile')
    ->withFileFromPath('app/config.json', __DIR__ . '/config.json')
    ->withDirectoryFromPath('app/src', __DIR__ . '/src');
```

## Build options

`withTag()` sets the image tag; without it a unique tag is generated, so parallel tests do not collide. `withBuildArg()`/`withBuildArgs()` set build arguments, `withTarget()` picks a stage of a multi-stage Dockerfile, `withPlatform()` builds for another platform, and `withNoCache()`/`withPull()` map to Docker's `nocache` and `pull` build options.

```php
$image = (new ImageFromDockerfile())
    ->withDockerfile(__DIR__ . '/Dockerfile')
    ->withTag('my-app:test')
    ->withBuildArgs(['VERSION' => '1.0'])
    ->withTarget('runtime')
    ->withPlatform('linux/amd64');
```

Registry credentials from your Docker auth configuration are sent along with the build request for private base images.

## Building explicitly

`build()` builds the image immediately and returns its reference, which can be passed to `GenericContainer` as a string:

```php
$reference = (new ImageFromDockerfile())
    ->withDockerfile(__DIR__ . '/Dockerfile')
    ->build();

$container = (new GenericContainer($reference))->start();
```

When an `ImageFromDockerfile` is passed directly to `GenericContainer`, the build runs inside `start()` before the container is created. A platform set on the container is passed to the build.

## Build errors

If Docker reports an error while building, an `ImageBuildException` is thrown with the daemon's error message. When a built image is used with `GenericContainer`, this happens before any container is created.
