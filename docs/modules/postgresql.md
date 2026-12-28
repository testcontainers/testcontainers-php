# PostgreSQL

`PostgresContainer` sets `POSTGRES_USER`, `POSTGRES_PASSWORD`, and `POSTGRES_DB`, then waits with `pg_isready`.

## Requirements

- PHP extension: `ext-pdo_pgsql`

```php
<?php

declare(strict_types=1);

use Testcontainers\Modules\PostgresContainer;

$container = (new PostgresContainer())
    ->withUsername('bar')
    ->withDatabaseName('foo')
    ->start();

try {
    $pdo = new PDO(
        $container->getPdoDsn(),
        $container->getUsername(),
        $container->getPassword(),
    );

    $query = $pdo->query('SELECT datname FROM pg_database');
    $databases = $query->fetchAll(PDO::FETCH_COLUMN);
} finally {
    $container->stop();
}
```
