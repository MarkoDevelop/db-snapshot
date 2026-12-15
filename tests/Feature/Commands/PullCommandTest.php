<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Overthink\DbSnapshot\Analysis\Analysis;
use Overthink\DbSnapshot\Analysis\TableInfo;
use Overthink\DbSnapshot\Profile\AnonymizeStrategy;
use Overthink\DbSnapshot\Profile\ColumnRule;
use Overthink\DbSnapshot\Profile\Profile;
use Overthink\DbSnapshot\Profile\TableMode;
use Overthink\DbSnapshot\Profile\TableRule;

const STALE_QUESTION = 'The analysis of the remote database is from 2 months ago. Refresh it?';

function prepareStalePull(string $workspace): void
{
    Sleep::fake();
    Process::preventStrayProcesses();
    Process::fake([
        '*KEY_COLUMN_USAGE*' => Process::result(''),
        '*SELECT DISTINCT TABLE_NAME, COLUMN_NAME*' => Process::result(''),
        '*information_schema.TABLES*' => Process::result("orders\tBASE TABLE\t10\t1000\t0"),
        '*information_schema.COLUMNS*' => Process::result(''),
        '*mysqldump*' => Process::result(),
    ]);

    (new Profile('default'))->save($workspace.'/profiles');
    (new Analysis('production', now()->toImmutable()->subMonths(2), []))->save($workspace.'/analysis.json');
}

it('re-analyzes before pulling when the user picks analyze now', function () {
    prepareStalePull($this->workspace);

    $this->artisan('snapshot:pull')
        ->expectsChoice(STALE_QUESTION, 'analyze', ['analyze' => 'Analyze now', 'continue' => 'Continue with the current analysis'])
        ->assertSuccessful();

    expect(Analysis::load($this->workspace.'/analysis.json')->analyzedAt->isToday())->toBeTrue();
});

it('keeps the old analysis when the user continues', function () {
    prepareStalePull($this->workspace);

    $this->artisan('snapshot:pull')
        ->expectsChoice(STALE_QUESTION, 'continue', ['analyze' => 'Analyze now', 'continue' => 'Continue with the current analysis'])
        ->assertSuccessful();

    Process::assertNotRan(fn ($process) => str_contains(commandLine($process), 'information_schema.COLUMNS'));
});

it('does not ask about a recent analysis', function () {
    prepareStalePull($this->workspace);
    (new Analysis('production', now()->toImmutable()->subDays(29), []))->save($this->workspace.'/analysis.json');

    $this->artisan('snapshot:pull')->assertSuccessful();

    Process::assertNotRan(fn ($process) => str_contains(commandLine($process), 'information_schema.COLUMNS'));
});

it('only warns about a stale analysis when not interactive', function () {
    prepareStalePull($this->workspace);

    $this->artisan('snapshot:pull', ['--no-interaction' => true])
        ->expectsOutputToContain('run snapshot:analyze to refresh it')
        ->assertSuccessful();

    Process::assertNotRan(fn ($process) => str_contains(commandLine($process), 'information_schema.COLUMNS'));
});

it('re-analyzes without asking when --analyze is given', function () {
    prepareStalePull($this->workspace);
    File::delete($this->workspace.'/analysis.json');

    $this->artisan('snapshot:pull', ['--analyze' => true])->assertSuccessful();

    expect(File::exists($this->workspace.'/analysis.json'))->toBeTrue();
});

it('offers to create a missing profile and stops when declined', function () {
    prepareStalePull($this->workspace);
    File::delete($this->workspace.'/profiles/default.json');
    (new Analysis('production', now()->toImmutable(), []))->save($this->workspace.'/analysis.json');

    $this->artisan('snapshot:pull')
        ->expectsConfirmation("Profile [default] doesn't exist yet. Create it now?", 'no')
        ->expectsOutputToContain('Run snapshot:configure default first')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains(commandLine($process), 'mysqldump'));
});

it('warns about columns that look personal and are not decided on', function () {
    prepareStalePull($this->workspace);
    (new Analysis('production', now()->toImmutable(), [
        'orders' => new TableInfo('orders', false, 10, 1000, 0, personalData: [
            'customer_email' => new ColumnRule(AnonymizeStrategy::Email),
        ]),
    ]))->save($this->workspace.'/analysis.json');

    $this->artisan('snapshot:pull')
        ->expectsOutputToContain('orders.customer_email → email')
        ->assertSuccessful();
});

it('says which tables are copied as they are when anonymization is off', function () {
    prepareStalePull($this->workspace);
    config()->set('db-snapshot.anonymize.enabled', false);
    (new Analysis('production', now()->toImmutable(), []))->save($this->workspace.'/analysis.json');
    (new Profile('default', tables: ['orders' => TableRule::fromArray(['mode' => 'full', 'anonymize' => ['email' => 'email']])]))->save($this->workspace.'/profiles');

    $this->artisan('snapshot:pull')
        ->expectsOutputToContain('Anonymization is off (SNAPSHOT_ANONYMIZE), so these tables are copied as they are: orders')
        ->assertSuccessful();
});

it('warns about followers of a table that copies no rows', function () {
    prepareStalePull($this->workspace);
    (new Analysis('production', now()->toImmutable(), []))->save($this->workspace.'/analysis.json');
    (new Profile('default', TableMode::Full, [
        'orders' => new TableRule(TableMode::Schema),
        'order_items' => new TableRule(TableMode::Follow, 'order_id', parent: 'orders'),
    ]))->save($this->workspace.'/profiles');

    $this->artisan('snapshot:pull')
        ->expectsOutputToContain('order_items follows orders, which copies no rows, so order_items stays empty.')
        ->assertSuccessful();
});

it('counts finished dumps', function () {
    prepareStalePull($this->workspace);
    (new Analysis('production', now()->toImmutable(), []))->save($this->workspace.'/analysis.json');

    $this->artisan('snapshot:pull')
        ->expectsOutputToContain('1/2')
        ->expectsOutputToContain('2/2')
        ->assertSuccessful();
});

it('runs the client tools on this machine with the direct transport', function () {
    Process::preventStrayProcesses();
    Process::fake([
        '*information_schema.TABLES*' => Process::result("orders\tBASE TABLE\t10\t1000\t0"),
        '*mysqldump --version*' => Process::result('mysqldump  Ver 8.4.8 for Linux'),
        '*' => Process::result(),
    ]);
    config()->set('db-snapshot.transport', 'direct');
    config()->set('db-snapshot.ssh', ['host' => null]);
    config()->set('db-snapshot.remote.host', '10.11.0.2');
    config()->set('db-snapshot.remote.nice', 'nice -n 19');
    (new Profile('default'))->save($this->workspace.'/profiles');
    (new Analysis('production', now()->toImmutable(), []))->save($this->workspace.'/analysis.json');

    $this->artisan('snapshot:pull', ['--no-interaction' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => str_contains(commandLine($process), 'mysqldump') && str_contains(commandLine($process), "'--host=10.11.0.2'"));
    Process::assertDidntRun(fn ($process) => str_starts_with(commandLine($process), "'ssh'"));
    Process::assertRan(fn ($process) => str_contains(commandLine($process), "'--compression-algorithms=zlib'"));
    Process::assertDidntRun(fn ($process) => str_contains(commandLine($process), 'nice -n 19'));
});
