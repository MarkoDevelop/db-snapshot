<?php

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Overthink\DbSnapshot\DriverManager;
use Overthink\DbSnapshot\Drivers\MysqlDriver;
use Overthink\DbSnapshot\Facades\DbSnapshot;
use Overthink\DbSnapshot\Profile\Profile;
use Overthink\DbSnapshot\Snapshot\Puller;
use Overthink\DbSnapshot\Snapshot\Restorer;
use Overthink\DbSnapshot\Snapshot\Snapshot;
use Overthink\DbSnapshot\Tests\Fixtures\FakeDriver;

it('pulls with a registered driver when it is configured', function () {
    Sleep::fake();
    Process::fake();
    DbSnapshot::extend('fake', fn () => new FakeDriver);
    config()->set('db-snapshot.driver', 'fake');

    $snapshot = app(Puller::class)->pull(new Profile('default'), 1);

    expect($snapshot->driver())->toBe('fake')
        ->and($snapshot->manifest['database'])->toBe('source');
    Process::assertRan(fn ($process) => str_starts_with(commandLine($process), 'fake-dump orders > '));
});

it('lists registered drivers next to the built-in ones', function () {
    DbSnapshot::extend('fake', fn () => new FakeDriver);

    expect(DbSnapshot::available())->toBe(['mysql', 'pgsql', 'fake']);
});

it('restores with the driver the snapshot was pulled with', function () {
    Sleep::fake();
    Process::fake();
    DbSnapshot::extend('fake', fn () => new FakeDriver);
    $snapshot = makeSnapshot($this->workspace.'/snap', ['orders' => 1], withRoutines: false);
    $manifest = json_decode(file_get_contents($snapshot->path.'/manifest.json'), true);
    file_put_contents($snapshot->path.'/manifest.json', json_encode([...$manifest, 'driver' => 'fake']));

    app(Restorer::class)->restore(Snapshot::load($snapshot->path), [...localConnection(), 'driver' => 'fakesql'], 1);

    Process::assertRan(fn ($process) => commandLine($process) === 'fake-recreate dev_wt');
    Process::assertRan(fn ($process) => str_starts_with(commandLine($process), 'fake-import '));
});

it('refuses to restore into a connection of another kind', function () {
    Process::fake();
    $snapshot = makeSnapshot($this->workspace.'/snap', ['orders' => 1]);

    app(Restorer::class)->restore($snapshot, [...localConnection(), 'driver' => 'pgsql'], 1);
})->throws(InvalidArgumentException::class, 'pulled with the mysql driver and cannot be restored into a pgsql connection');

it('passes the transport to the drivers, normalized', function () {
    config()->set('db-snapshot.transport', ' Direct ');
    expect(app(DriverManager::class)->connectionConfig()['transport'])->toBe('direct');

    config()->set('db-snapshot.transport', null);
    expect(app(DriverManager::class)->connectionConfig()['transport'])->toBe('ssh');
});

it('rejects an unknown transport instead of falling back to ssh', function () {
    config()->set('db-snapshot.transport', 'local');

    app(DriverManager::class)->connectionConfig();
})->throws(InvalidArgumentException::class, 'SNAPSHOT_TRANSPORT must be ssh or direct, got [local].');

it('needs the database host with the direct transport, instead of using this machine\'s', function () {
    Process::fake();
    $driver = new MysqlDriver(['transport' => 'direct'], ['database' => 'production']);

    expect(fn () => $driver->serverVersion())->toThrow(InvalidArgumentException::class, 'SNAPSHOT_REMOTE_DB_HOST is not set.');
    Process::assertNothingRan();
});

it('compresses direct connections with the option the local client knows', function (string $version, ?string $option, bool $compress) {
    Process::fake(['*mysqldump --version*' => Process::result($version)]);
    $driver = new MysqlDriver(['transport' => 'direct'], ['host' => '10.11.0.2', 'database' => 'production'], directCompress: $compress);

    $command = $driver->dumpTableCommand('orders', false, null, '/tmp/orders.sql.gz');

    $option === null
        ? expect($command)->not->toContain("'--compress'")->not->toContain('--compression-algorithms')
        : expect($command)->toContain("'{$option}'");
})->with([
    'mysql' => ['mysqldump  Ver 8.4.8 for Linux', '--compression-algorithms=zlib', true],
    'mariadb' => ['mysqldump from 11.8.2-MariaDB, client 10.19', '--compress', true],
    'off' => ['mysqldump  Ver 8.4.8 for Linux', null, false],
]);
