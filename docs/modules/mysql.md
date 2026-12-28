# MySQL

`MySQLContainer` configures MySQL and waits for `mysqladmin ping`.

## Requirements

- PHP extension: `ext-pdo_mysql`

```php
<?php

declare(strict_types=1);

use Testcontainers\Modules\MySQLContainer;

$container = (new MySQLContainer())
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
