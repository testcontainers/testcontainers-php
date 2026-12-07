<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForExec;

class MongoDBContainer extends GenericContainer
{
    private const STARTUP_TIMEOUT_MS = 30_000;

    public function __construct(
        string $version = 'latest',
        public readonly string $username = 'test',
        public readonly string $password = 'test',
        public readonly string $database = 'test',
    ) {
        parent::__construct('mongo:' . $version);

        $this
            ->withExposedPorts("27017/tcp")
            ->withEnvironment([
                "MONGO_INITDB_ROOT_USERNAME" => $this->username,
                "MONGO_INITDB_ROOT_PASSWORD" => $this->password,
                "MONGO_INITDB_DATABASE" => $this->database,
            ])
            // The mongo image starts a temporary forked mongod on 127.0.0.1:27017 for initdb
            // before restarting the real server; reject the forked instance so start() doesn't
            // return while mongod is about to shut down and restart.
            ->withWait(new WaitForExec([
                'mongosh', 'admin',
                '-u', $this->username,
                '-p', $this->password,
                '--quiet',
                '--eval', 'const res = db.adminCommand({ getCmdLineOpts: 1 }); if (res.ok !== 1 || (res.parsed && res.parsed.processManagement && res.parsed.processManagement.fork)) { quit(1); }',
            ], null, self::STARTUP_TIMEOUT_MS));
    }
}
