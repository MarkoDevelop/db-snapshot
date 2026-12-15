<?php

namespace Overthink\DbSnapshot;

use Illuminate\Support\Manager;
use InvalidArgumentException;
use Overthink\DbSnapshot\Contracts\Driver;
use Overthink\DbSnapshot\Drivers\MysqlDriver;
use Overthink\DbSnapshot\Drivers\PgsqlDriver;

/**
 * Resolves database drivers by name, like Laravel's own managers.
 *
 * @method Driver driver(?string $driver = null)
 */
class DriverManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('db-snapshot.driver', 'mysql');
    }

    /**
     * Names of the built-in and registered drivers.
     *
     * @return list<string>
     */
    public function available(): array
    {
        return array_values(array_unique(['mysql', 'pgsql', ...array_keys($this->customCreators)]));
    }

    /**
     * The SSH settings plus the transport, which decides whether SSH is used at
     * all. Pass this to a custom driver extending SshDriver.
     *
     * @return array<string, mixed>
     */
    public function connectionConfig(): array
    {
        $transport = strtolower(trim((string) ($this->config->get('db-snapshot.transport') ?? '')));
        $transport = $transport === '' ? 'ssh' : $transport;

        if (! in_array($transport, ['ssh', 'direct'], true)) {
            throw new InvalidArgumentException("SNAPSHOT_TRANSPORT must be ssh or direct, got [{$transport}].");
        }

        return [...$this->config->get('db-snapshot.ssh', []), 'transport' => $transport];
    }

    protected function createMysqlDriver(): MysqlDriver
    {
        return new MysqlDriver(
            $this->connectionConfig(),
            $this->config->get('db-snapshot.remote', []),
            $this->config->get('db-snapshot.drivers.mysql.dump_options', []),
            $this->config->get('db-snapshot.drivers.mysql.skip_gtid_purged', 'auto'),
            (bool) $this->config->get('db-snapshot.drivers.mysql.direct_compress', true),
        );
    }

    protected function createPgsqlDriver(): PgsqlDriver
    {
        return new PgsqlDriver(
            $this->connectionConfig(),
            $this->config->get('db-snapshot.remote', []),
            $this->config->get('db-snapshot.drivers.pgsql.schema', 'public'),
            $this->config->get('db-snapshot.drivers.pgsql.dump_options', []),
            $this->config->get('db-snapshot.drivers.pgsql.maintenance_database', 'postgres'),
        );
    }
}
