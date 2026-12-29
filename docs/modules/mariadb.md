# MariaDB

`MariaDBContainer` configures MariaDB and waits for `mariadb-admin ping`.

## Requirements

- PHP extension: `ext-pdo_mysql`

```php
<?php

declare(strict_types=1);

use Testcontainers\Modules\MariaDBContainer;

$container = (new MariaDBContainer())
    ->withDatabaseName('foo')
    ->withUsername('bar')
    ->withPassword('baz')
    ->start();

try {
    $pdo = new PDO(
        $container->getPdoDsn(),
        $container->getUsername(),
        $container->getPassword(),
    );

    $query = $pdo->query('SHOW databases');
    $databases = $query->fetchAll(PDO::FETCH_COLUMN);
} finally {
    $container->stop();
}
```
