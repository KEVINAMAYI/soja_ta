<?php

use App\Models\Employee;
use App\Models\User;
use App\Models\WarehouseConnection;
use App\Models\WarehousePreflightRun;
use App\Services\Warehouse\WarehouseConfiguration;
use App\Services\Warehouse\WarehouseDbaScript;
use App\Services\Warehouse\WarehousePreflight;
use App\Services\Warehouse\WarehouseTarget;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'warehouse.allow_mysql_mock' => true,
        'cache.default' => 'array',
    ]);
    DB::purge('sqlite');

    // Historical migrations contain MySQL-only SQL; run this feature's real migration.
    Schema::create('organizations', function (Blueprint $table) {
        $table->id();
    });
    Schema::create('users', function (Blueprint $table) {
        $table->id();
    });
    Schema::create('employees', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        $table->boolean('is_system_user')->default(false);
        $table->softDeletes();
    });
    DB::table('organizations')->insert([['id' => 1], ['id' => 2]]);
    DB::table('users')->insert(['id' => 1]);
    (require database_path('migrations/2026_12_08_090000_create_warehouse_connections.php'))->up();
    (require database_path('migrations/2026_12_09_090000_create_warehouse_sync_tables.php'))->up();
    (require database_path('migrations/2026_12_10_090000_add_report_recipients_to_warehouse_sync_runs.php'))->up();
});

function integrationsForm(): array
{
    return array_replace(app(WarehouseConfiguration::class)->form(), [
        'driver' => 'mysql_mock',
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'soja_warehouse_mock_testing',
        'username' => 'svc_soja_probe',
    ]);
}

function integrationsUser(string $role, ?int $organizationId = 1): User
{
    $user = new User(['name' => 'Integration viewer']);
    $user->id = 1;
    $user->setRelation('roles', new Collection([
        new Role(['name' => $role, 'guard_name' => 'web']),
    ]));
    $user->setRelation('employee', $organizationId === null
        ? null
        : new Employee(['organization_id' => $organizationId]));

    return $user;
}

test('company admins see monitoring without configuration or credential fields', function () {
    $this->actingAs(integrationsUser('admin'));

    Volt::test('admin.account-settings.integrations.index')
        ->assertOk()
        ->assertSee('Data Warehouse Integration')
        ->assertSee('Run sync now')
        ->assertSee('Retry failed run')
        ->assertSee('Run History')
        ->assertSee('Not configured')
        ->assertSee('No sync runs yet.')
        ->assertDontSee('aria-label="Configuration"', false)
        ->assertDontSee('id="dw-host"', false)
        ->assertDontSee('id="dw-password"', false)
        ->assertDontSee('id="dw-trust-certificate"', false)
        ->assertDontSee('Preview as');
});

test('super admins also see all four setup steps and pending initial load', function () {
    $this->actingAs(integrationsUser('super-admin'));

    Volt::test('admin.account-settings.integrations.index')
        ->assertOk()
        ->assertSee('Monitoring')
        ->assertSee('1 Connection')
        ->assertSee('2 Schema')
        ->assertSee('3 Sync settings')
        ->assertSee('4 Test &amp; go live', false)
        ->assertSee('Pre-flight tests')
        ->assertSee('Initial load')
        ->assertSee('Not started')
        ->assertSee('Save configuration')
        ->assertDontSee('Integration is live')
        ->assertDontSee('Passed')
        ->assertDontSee('Healthy');
});

test('integration view rejects other roles and guests', function (?string $role) {
    if ($role !== null) {
        $this->actingAs(integrationsUser($role));
    }

    Volt::test('admin.account-settings.integrations.index')->assertForbidden();
})->with(['employee', 'supervisor', null]);

test('integration view requires an organization even for super admins', function () {
    $this->actingAs(integrationsUser('super-admin', null));

    Volt::test('admin.account-settings.integrations.index')->assertForbidden();
});

test('configuration is removed when a super admin loses that role', function () {
    $user = integrationsUser('super-admin');
    $this->actingAs($user);

    $component = Volt::test('admin.account-settings.integrations.index')
        ->assertSee('id="dw-host"', false);

    $user->setRelation('roles', new Collection([
        new Role(['name' => 'admin', 'guard_name' => 'web']),
    ]));

    $component->call('$refresh')
        ->assertOk()
        ->assertDontSee('id="dw-host"', false)
        ->assertDontSee('aria-label="Configuration"', false);
});

test('agent actions require setup and historical completion while credential collection remains enabled', function () {
    $this->actingAs(integrationsUser('super-admin'));

    $html = Volt::test('admin.account-settings.integrations.index')->html();
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    foreach (['Run sync now', 'Retry failed run', 'Run tests', 'Start load', 'Activate'] as $label) {
        expect($xpath->query("//button[contains(normalize-space(.), '{$label}') and @disabled]")->length)->toBe(1);
    }

    expect($xpath->query('//input[@id="dw-password" and not(@disabled) and not(@value) and not(@*[name()="wire:model"])]')->length)->toBe(1)
        ->and($xpath->query('//input[@name="dw-connection-mode" and @value="vpn" and @checked and not(@disabled)]')->length)->toBe(1)
        ->and($xpath->query('//input[@name="dw-connection-mode" and @value!="vpn" and @disabled]')->length)->toBe(2)
        ->and($xpath->query('//*[@role="progressbar" and @aria-valuenow!="0"]')->length)->toBe(0);
});

test('super admins save encrypted credentials without returning secrets in HTML or snapshots', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $component = Volt::test('admin.account-settings.integrations.index')
        ->set('form', integrationsForm())
        ->call('saveConfiguration', 'test-only-password')
        ->assertHasNoErrors()
        ->assertSee('Configuration saved.')
        ->assertDontSee('test-only-password');

    $connection = WarehouseConnection::sole();
    expect($connection->password)->toBe('test-only-password')
        ->and($connection->getRawOriginal('password'))->not->toBe('test-only-password')
        ->and($connection->toArray())->not->toHaveKey('password')
        ->and(json_encode($component->snapshot))->not->toContain('test-only-password')
        ->and($connection->settings['schedule'])->toBe('00:00')
        ->and($connection->settings['timezone'])->toBe('Africa/Nairobi');
});

test('only super admins can opt into and persist the certificate verification exception', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $component = Volt::test('admin.account-settings.integrations.index')
        ->assertSee('id="dw-trust-certificate"', false)
        ->assertSet('form.trust_server_certificate', false)
        ->set('form', integrationsForm())
        ->set('form.trust_server_certificate', true)
        ->call('saveConfiguration', 'test-password')->assertHasNoErrors();
    $connection = WarehouseConnection::sole();
    expect($connection->trustsServerCertificate())->toBeTrue();
    $version = $connection->configuration_version;
    Volt::test('admin.account-settings.integrations.index')->assertSet('form.trust_server_certificate', true);
    $component->set('form.trust_server_certificate', false)->call('saveConfiguration')->assertHasNoErrors();
    expect($connection->fresh()->trustsServerCertificate())->toBeFalse()
        ->and($connection->fresh()->configuration_version)->not->toBe($version);
    $component->set('form.trust_server_certificate', 'yes')->call('saveConfiguration')
        ->assertHasErrors(['trust_server_certificate']);

    $this->actingAs(integrationsUser('admin'));
    Volt::test('admin.account-settings.integrations.index')
        ->set('form.trust_server_certificate', true)
        ->call('saveConfiguration')->assertForbidden();
    expect($connection->fresh()->trustsServerCertificate())->toBeFalse();
});

test('super admins can configure multiple warehouse alert email recipients', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $form = array_replace(integrationsForm(), [
        'alert_email' => 'it@example.test; operations@example.test, audit@example.test',
    ]);

    Volt::test('admin.account-settings.integrations.index')
        ->set('form', $form)
        ->call('saveConfiguration', 'test-only-password')
        ->assertHasNoErrors();

    expect(WarehouseConnection::sole()->settings['alert_emails'])
        ->toBe(['it@example.test', 'operations@example.test', 'audit@example.test']);
});

test('every configured warehouse alert recipient must be a valid email address', function () {
    $this->actingAs(integrationsUser('super-admin'));

    Volt::test('admin.account-settings.integrations.index')
        ->set('form', array_replace(integrationsForm(), [
            'alert_email' => 'it@example.test, not-an-email',
        ]))
        ->call('saveConfiguration', 'test-only-password')
        ->assertHasErrors(['alert_emails.1']);

    expect(WarehouseConnection::count())->toBe(0);
});

test('blank passwords retain the credential and new passwords rotate it', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $component = Volt::test('admin.account-settings.integrations.index')
        ->set('form', integrationsForm())->call('saveConfiguration', ' first-test-password ')
        ->assertHasNoErrors();
    $version = WarehouseConnection::sole()->configuration_version;

    $component->call('saveConfiguration', '')->assertHasNoErrors();
    expect(WarehouseConnection::sole()->password)->toBe(' first-test-password ')
        ->and(WarehouseConnection::sole()->configuration_version)->not->toBe($version);

    $component->call('saveConfiguration', 'replacement-test-password')->assertHasNoErrors()
        ->assertDontSee('replacement-test-password');
    expect(WarehouseConnection::sole()->password)->toBe('replacement-test-password');
});

test('failed validation never echoes a submitted credential or saves a connection', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $component = Volt::test('admin.account-settings.integrations.index')
        ->set('form', array_replace(integrationsForm(), ['port' => 70000]))
        ->call('saveConfiguration', 'do-not-echo-this-password')
        ->assertHasErrors(['port'])
        ->assertDontSee('do-not-echo-this-password');

    expect(WarehouseConnection::count())->toBe(0)
        ->and(json_encode($component->snapshot))->not->toContain('do-not-echo-this-password');
});

test('admins cannot invoke setup actions directly', function (string $action) {
    $this->actingAs(integrationsUser('admin'));
    Volt::test('admin.account-settings.integrations.index')->call($action)->assertForbidden();
    expect(WarehouseConnection::count())->toBe(0);
})->with(['saveConfiguration', 'runPreflight']);

test('organisation identifiers cannot be supplied by the browser', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $this->expectException(CannotUpdateLockedPropertyException::class);
    Volt::test('admin.account-settings.integrations.index')->set('organizationId', 2);
});

test('configuration and results remain scoped to the signed-in organisation', function () {
    $other = app(WarehouseConfiguration::class)->save(2, array_replace(integrationsForm(), [
        'database' => 'soja_warehouse_mock_other',
        'username' => 'svc_other_organisation',
    ]), 'other-test-password');
    $this->actingAs(integrationsUser('super-admin'));
    Volt::test('admin.account-settings.integrations.index')
        ->assertDontSee('svc_other_organisation')
        ->set('form', array_replace(integrationsForm(), ['organization_id' => 2]))
        ->call('saveConfiguration', 'own-test-password')
        ->assertHasNoErrors();

    expect($other->fresh()->password)->toBe('other-test-password')
        ->and(WarehouseConnection::where('organization_id', 1)->sole()->password)->toBe('own-test-password');
});

test('changed configuration invalidates the displayed pre-flight result', function () {
    $connection = app(WarehouseConfiguration::class)->save(1, integrationsForm(), 'test-password');
    $connection->preflightRuns()->create([
        'created_by' => 1, 'configuration_version' => $connection->configuration_version,
        'is_mock' => true, 'status' => 'passed', 'checks' => [], 'started_at' => now(), 'finished_at' => now(),
    ]);
    $this->actingAs(integrationsUser('super-admin'));
    Volt::test('admin.account-settings.integrations.index')->assertSee('Local mock passed')
        ->call('saveConfiguration')->assertHasNoErrors()
        ->assertDontSee('Local mock passed')->assertSee('previous configuration');
    expect(WarehousePreflightRun::count())->toBe(1);
});

test('pre-flight cannot test unsaved details or an unsaved connection', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $component = Volt::test('admin.account-settings.integrations.index')
        ->call('runPreflight')->assertHasErrors(['operation']);

    $component->set('form', integrationsForm())->call('saveConfiguration', 'test-password')
        ->assertHasNoErrors()->set('form.port', 3307)
        ->call('runPreflight')->assertHasErrors(['operation']);
    expect(WarehousePreflightRun::count())->toBe(0);
});

test('an active setup lock prevents concurrent configuration changes', function () {
    $this->actingAs(integrationsUser('super-admin'));
    $lock = Cache::lock('warehouse-setup:1', 180);
    $lock->get();
    try {
        Volt::test('admin.account-settings.integrations.index')
            ->set('form', integrationsForm())->call('saveConfiguration', 'test-password')
            ->assertHasErrors(['operation']);
        expect(WarehouseConnection::count())->toBe(0);
    } finally {
        $lock->release();
    }
});

test('pre-flight persists real check results and never samples another organisation', function () {
    app(WarehouseConfiguration::class)->save(1, integrationsForm(), 'test-password');
    DB::table('employees')->insert(['organization_id' => 2]);
    $target = Mockery::mock(WarehouseTarget::class)->makePartial();
    $target->shouldReceive('checkNetwork')->once();
    $target->shouldReceive('connect')->once()->andReturn(new PDO('sqlite::memory:'));
    $target->shouldReceive('checkPermissions')->once();
    $target->shouldReceive('testRollback')->once();
    $this->app->instance(WarehouseTarget::class, $target);
    $this->actingAs(integrationsUser('super-admin'));

    Volt::test('admin.account-settings.integrations.index')
        ->call('runPreflight')->assertHasNoErrors()
        ->assertSee('Local mock passed')
        ->assertSee('0 sample record')
        ->assertDontSee('test-password');

    $run = WarehousePreflightRun::sole();
    expect($run->status)->toBe('passed')
        ->and($run->is_mock)->toBeTrue()
        ->and(array_column($run->checks, 'status'))->each->toBe('passed')
        ->and($run->finished_at)->not->toBeNull();
});

test('SQL Server pre-flight reports when certificate verification is disabled', function () {
    $connection = app(WarehouseConfiguration::class)->save(1, integrationsForm(), 'test-password');
    $connection->driver = 'sqlsrv';
    $connection->settings = array_replace($connection->settings, ['trust_server_certificate' => true]);
    $target = Mockery::mock(WarehouseTarget::class)->makePartial();
    $target->shouldReceive('checkNetwork')->once();
    $target->shouldReceive('connect')->once()->andReturn(new PDO('sqlite::memory:'));
    $target->shouldReceive('checkPermissions')->once();
    $target->shouldReceive('testRollback')->once();
    $this->app->instance(WarehouseTarget::class, $target);

    $run = app(WarehousePreflight::class)->run($connection, 1);
    expect($run->status)->toBe('passed')
        ->and($run->checks['login']['message'])->toContain('encryption', 'verification is disabled');
});

test('driver errors are redacted and dependent checks are skipped', function () {
    $connection = app(WarehouseConfiguration::class)->save(1, integrationsForm(), 'test-password');
    $target = Mockery::mock(WarehouseTarget::class)->makePartial();
    $target->shouldReceive('checkNetwork')->once();
    $target->shouldReceive('connect')->once()->andThrow(new PDOException('sensitive-driver-diagnostic'));
    $target->shouldNotReceive('checkPermissions');
    $target->shouldNotReceive('testRollback');
    $this->app->instance(WarehouseTarget::class, $target);
    Log::spy();

    $run = app(WarehousePreflight::class)->run($connection, 1);
    expect($run->status)->toBe('failed')
        ->and($run->checks['network']['status'])->toBe('passed')
        ->and($run->checks['login']['status'])->toBe('failed')
        ->and($run->checks['rollback']['status'])->toBe('skipped')
        ->and(json_encode($run->toArray()))->not->toContain('sensitive-driver-diagnostic', 'test-password');
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn ($message, $context) => ! str_contains(json_encode([$message, $context]), 'sensitive-driver-diagnostic')
    );
});

test('source-read failures block probe writes and are reported as failed', function () {
    $connection = app(WarehouseConfiguration::class)->save(1, integrationsForm(), 'test-password');
    Schema::drop('employees');
    $target = Mockery::mock(WarehouseTarget::class)->makePartial();
    $target->shouldReceive('checkNetwork')->once();
    $target->shouldReceive('connect')->once()->andReturn(new PDO('sqlite::memory:'));
    $target->shouldReceive('checkPermissions')->once();
    $target->shouldNotReceive('testRollback');
    $this->app->instance(WarehouseTarget::class, $target);

    $run = app(WarehousePreflight::class)->run($connection, 1);
    expect($run->status)->toBe('failed')
        ->and($run->checks['source']['status'])->toBe('failed')
        ->and($run->checks['rollback']['status'])->toBe('skipped');
});

test('configuration validation rejects missing credentials and non-string network declarations', function () {
    $this->actingAs(integrationsUser('super-admin'));
    Volt::test('admin.account-settings.integrations.index')
        ->set('form', integrationsForm())->call('saveConfiguration')
        ->assertHasErrors(['password'])
        ->set('form.source_ips', ['127.0.0.1'])->call('saveConfiguration', 'test-password')
        ->assertHasErrors(['source_ips']);
    expect(WarehouseConnection::count())->toBe(0);
});

test('pending tests cannot be reused after the user changes organisation', function () {
    $user = integrationsUser('super-admin');
    $this->actingAs($user);
    $component = Volt::test('admin.account-settings.integrations.index');
    $user->employee->organization_id = 2;
    $component->call('saveConfiguration', 'test-password')->assertForbidden();
    expect(WarehouseConnection::count())->toBe(0);
});

test('pre-flight attempts are rate limited before any network operation', function () {
    app(WarehouseConfiguration::class)->save(1, integrationsForm(), 'test-password');
    $this->actingAs(integrationsUser('super-admin'));
    for ($attempt = 0; $attempt < 5; $attempt++) {
        RateLimiter::hit('warehouse-preflight:1', 60);
    }

    Volt::test('admin.account-settings.integrations.index')
        ->call('runPreflight')->assertHasErrors(['operation'])
        ->assertSee('limited to five attempts per minute');
    expect(WarehousePreflightRun::count())->toBe(0);
});

test('real local MySQL mock verifies grants and rollback without touching application tables', function () {
    if (env('WAREHOUSE_MYSQL_SMOKE') !== true) {
        $this->markTestSkipped('Opt in with WAREHOUSE_MYSQL_SMOKE=true on a disposable local MySQL instance.');
    }
    $mysql = config('database.connections.mysql');
    if ($mysql['host'] !== '127.0.0.1') {
        throw new RuntimeException('The MySQL smoke test is restricted to 127.0.0.1.');
    }
    $admin = new PDO("mysql:host=127.0.0.1;port={$mysql['port']};charset=utf8mb4",
        $mysql['username'], $mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $suffix = bin2hex(random_bytes(6));
    $database = 'soja_warehouse_mock_'.$suffix;
    $username = 'svc_soja_'.$suffix;
    $password = bin2hex(random_bytes(24));
    $created = false;
    try {
        // A unique name and CREATE without IF NOT EXISTS establish cleanup ownership.
        $admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
        $created = true;
        $connection = app(WarehouseConfiguration::class)->save(1, array_replace(integrationsForm(), [
            'database' => $database, 'username' => $username, 'port' => $mysql['port'],
        ]), $password);
        $script = app(WarehouseDbaScript::class)->generate($connection);
        $admin->exec(str_replace('<set a strong password>', $password, $script));
        DB::table('employees')->insert(['organization_id' => 1]);

        $run = app(WarehousePreflight::class)->run($connection, 1);
        expect($run->status)->toBe('passed')
            ->and(array_column($run->checks, 'status'))->each->toBe('passed')
            ->and((int) $admin->query("SELECT COUNT(*) FROM `{$database}`.`dw_connection_probe`")->fetchColumn())->toBe(0);

        $connection->password = 'intentionally-wrong-test-password';
        $failedLogin = app(WarehousePreflight::class)->run($connection, 1);
        expect($failedLogin->checks['login']['status'])->toBe('failed')
            ->and($failedLogin->checks['rollback']['status'])->toBe('skipped');
        $connection->password = $password;

        $admin->exec("GRANT SELECT ON `{$database}`.* TO '{$username}'@'127.0.0.1'");
        $excessAccess = app(WarehousePreflight::class)->run($connection, 1);
        expect($excessAccess->checks['permissions']['status'])->toBe('failed')
            ->and($excessAccess->checks['rollback']['status'])->toBe('skipped');
        $admin->exec("REVOKE SELECT ON `{$database}`.* FROM '{$username}'@'127.0.0.1'");

        $admin->exec("REVOKE UPDATE ON `{$database}`.`dw_connection_probe` FROM '{$username}'@'127.0.0.1'");
        $target = app(WarehouseTarget::class);
        $pdo = $target->connect($connection);
        expect(fn () => $target->testRollback($pdo, $connection, (string) Str::uuid()))
            ->toThrow(PDOException::class);
        expect($pdo->inTransaction())->toBeFalse()
            ->and((int) $admin->query("SELECT COUNT(*) FROM `{$database}`.`dw_connection_probe`")->fetchColumn())->toBe(0);
        $pdo = null;
    } finally {
        if ($created) {
            $admin->exec("DROP USER IF EXISTS '{$username}'@'127.0.0.1'");
            $admin->exec("DROP DATABASE `{$database}`");
        }
    }
});
