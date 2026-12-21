<?php

use App\Models\WarehouseConnection;
use App\Services\Warehouse\WarehouseCheckFailed;
use App\Services\Warehouse\WarehouseDbaScript;
use App\Services\Warehouse\WarehouseSchema;
use App\Services\Warehouse\WarehouseTarget;
use Tests\TestCase;

uses(TestCase::class);

function warehouseTarget(array $overrides = []): WarehouseConnection
{
    return new WarehouseConnection(array_replace([
        'driver' => 'mysql_mock', 'host' => '127.0.0.1', 'port' => 3306,
        'database' => 'soja_warehouse_mock_testing', 'username' => 'svc_probe',
        'schema_name' => 'soja_ta', 'source_ips' => [], 'vpn_confirmed' => false,
    ], $overrides));
}

beforeEach(function () {
    config(['warehouse.allow_mysql_mock' => true, 'warehouse.allowed_target_cidrs' => ['10.20.4.15/32']]);
});

test('target validation blocks unsafe identifiers and out-of-scope network destinations', function (array $overrides) {
    expect(fn () => app(WarehouseTarget::class)->assertAllowed(warehouseTarget($overrides)))
        ->toThrow(WarehouseCheckFailed::class);
})->with([
    'application database' => [['database' => 'soja_attendance']],
    'remote mock' => [['host' => '10.20.4.15']],
    'public SQL Server' => [['driver' => 'sqlsrv', 'host' => '8.8.8.8']],
    'SQL destination outside operator allowlist' => [['driver' => 'sqlsrv', 'host' => '10.20.4.16']],
    'loopback SQL Server' => [['driver' => 'sqlsrv']],
    'database DSN injection' => [['database' => 'WarehouseDB;Encrypt=no']],
    'TLS DSN injection' => [['tls_server_name' => 'server;TrustServerCertificate=yes']],
    'schema SQL injection' => [['schema_name' => 'soja]; DROP TABLE users;--']],
    'privileged login' => [['username' => 'root']],
    'system schema' => [['schema_name' => 'dbo']],
    'unsupported driver' => [['driver' => 'sqlite']],
    'no network confirmation' => [['driver' => 'sqlsrv', 'host' => '10.20.4.15']],
]);

test('local mock cannot run when disabled or in production', function () {
    config(['warehouse.allow_mysql_mock' => false]);
    expect(fn () => app(WarehouseTarget::class)->assertAllowed(warehouseTarget()))
        ->toThrow(WarehouseCheckFailed::class);

    config(['warehouse.allow_mysql_mock' => true]);
    $this->app->detectEnvironment(fn () => 'production');
    expect(fn () => app(WarehouseTarget::class)->assertAllowed(warehouseTarget()))
        ->toThrow(WarehouseCheckFailed::class);
});

test('an allowed SQL Server target still reports a missing driver instead of using MySQL', function () {
    if (in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
        $this->markTestSkipped('This runtime has pdo_sqlsrv; driver absence cannot be tested here.');
    }

    expect(fn () => app(WarehouseTarget::class)->connect(warehouseTarget([
        'driver' => 'sqlsrv', 'host' => '10.20.4.15',
        'source_ips' => ['41.90.10.10'], 'vpn_confirmed' => true,
    ])))->toThrow(WarehouseCheckFailed::class, 'pdo_sqlsrv');
});

test('SQL Server encryption stays enabled and certificate trust requires an explicit boolean opt-in', function () {
    $target = new class extends WarehouseTarget
    {
        public function dsn(WarehouseConnection $connection): string
        {
            return $this->sqlServerDsn($connection);
        }
    };
    $connection = warehouseTarget([
        'driver' => 'sqlsrv', 'host' => '10.20.4.15', 'port' => 1433,
        'tls_server_name' => 'sql.example.test', 'settings' => [],
    ]);

    expect($target->dsn($connection))->toContain('Encrypt=yes;TrustServerCertificate=no', 'HostNameInCertificate=sql.example.test');
    $connection->settings = ['trust_server_certificate' => true];
    expect($target->dsn($connection))->toContain('Encrypt=yes;TrustServerCertificate=yes')
        ->not->toContain('HostNameInCertificate=');
    $connection->settings = ['trust_server_certificate' => 'true'];
    expect($target->dsn($connection))->toContain('Encrypt=yes;TrustServerCertificate=no');
});

test('TCP checks verify the actual port without claiming VPN readiness', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    try {
        app(WarehouseTarget::class)->checkNetwork(warehouseTarget(['port' => $port]));
        expect(is_resource($server))->toBeTrue();
    } finally {
        fclose($server);
    }
    expect(fn () => app(WarehouseTarget::class)->checkNetwork(warehouseTarget(['port' => $port])))
        ->toThrow(WarehouseCheckFailed::class, 'could not be reached');
});

test('probe CRUD and rollback leave existing rows untouched and no synthetic row committed', function () {
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE dw_connection_probe (probe_id VARCHAR(36) PRIMARY KEY, payload VARCHAR(200) NOT NULL)');
    $pdo->exec("INSERT INTO dw_connection_probe VALUES ('existing', 'keep this row')");

    app(WarehouseTarget::class)->testRollback($pdo, warehouseTarget(), 'new-probe');

    expect($pdo->inTransaction())->toBeFalse()
        ->and($pdo->query('SELECT * FROM dw_connection_probe')->fetchAll(PDO::FETCH_ASSOC))
        ->toBe([['probe_id' => 'existing', 'payload' => 'keep this row']]);
});

test('a mid-probe write failure rolls back the insert and closes the transaction', function () {
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE dw_connection_probe (probe_id VARCHAR(36) PRIMARY KEY, payload VARCHAR(200) NOT NULL)');
    $pdo->exec("CREATE TRIGGER reject_update BEFORE UPDATE ON dw_connection_probe BEGIN SELECT RAISE(ABORT, 'test write failure'); END");

    expect(fn () => app(WarehouseTarget::class)->testRollback($pdo, warehouseTarget(), 'failed-probe'))
        ->toThrow(PDOException::class, 'test write failure');
    expect($pdo->inTransaction())->toBeFalse()
        ->and((int) $pdo->query('SELECT COUNT(*) FROM dw_connection_probe')->fetchColumn())->toBe(0);
});

test('DBA scripts never include stored passwords and grant only delivered table access', function () {
    $connection = warehouseTarget(['password' => 'never-copy-this-secret']);
    $mockScript = app(WarehouseDbaScript::class)->generate($connection);
    $connection->driver = 'sqlsrv';
    $sqlScript = app(WarehouseDbaScript::class)->generate($connection);

    expect($mockScript)->toContain('ENGINE=InnoDB', 'LOCAL MYSQL MOCK')
        ->not->toContain('never-copy-this-secret', 'GRANT ALL', 'WITH GRANT OPTION');
    expect($sqlScript)->toContain('ON OBJECT::[soja_ta].[dw_connection_probe]', 'VIEW DEFINITION')
        ->not->toContain('never-copy-this-secret', 'GRANT CREATE TABLE', 'GRANT ALTER', 'GRANT CONTROL');
});

test('SQL Server permission checks reject elevated server grants', function () {
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('fetchAll')->with(PDO::FETCH_COLUMN)->once()
        ->andReturn(['CONNECT SQL', 'VIEW ANY DATABASE', 'CONTROL SERVER']);
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('query')->with("SELECT permission_name FROM fn_my_permissions(NULL, 'SERVER')")
        ->once()->andReturn($statement);
    $pdo->shouldNotReceive('prepare');

    expect(fn () => app(WarehouseTarget::class)->checkPermissions($pdo, warehouseTarget(['driver' => 'sqlsrv'])))
        ->toThrow(WarehouseCheckFailed::class, 'elevated server permissions');
});

test('SQL Server preflight permits other object access while checking delivered table permissions', function () {
    $server = Mockery::mock(PDOStatement::class);
    $server->shouldReceive('fetchAll')->with(PDO::FETCH_COLUMN)->andReturn(['CONNECT SQL']);
    $database = Mockery::mock(PDOStatement::class);
    $database->shouldReceive('fetchAll')->with(PDO::FETCH_COLUMN)->andReturn(['CONNECT']);
    $user = Mockery::mock(PDOStatement::class);
    $user->shouldReceive('fetchColumn')->andReturn('soja_ta_writer');
    $count = Mockery::mock(PDOStatement::class);
    $count->shouldReceive('fetchColumn')->andReturn(0);
    $otherObjects = Mockery::mock(PDOStatement::class);
    $otherObjects->shouldReceive('execute')->andReturnTrue();
    $otherObjects->shouldReceive('fetchColumn')->andReturn(1);
    $permissions = Mockery::mock(PDOStatement::class);
    $permissions->shouldReceive('execute')->times(count(app(WarehouseSchema::class)->targetTables()))->andReturnTrue();
    $permissions->shouldReceive('fetchAll')->with(PDO::FETCH_COLUMN)
        ->andReturn(['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'VIEW DEFINITION']);
    $triggers = Mockery::mock(PDOStatement::class);
    $triggers->shouldReceive('execute')->andReturnTrue();
    $triggers->shouldReceive('fetchColumn')->andReturn(0);

    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('query')->with("SELECT permission_name FROM fn_my_permissions(NULL, 'SERVER')")->andReturn($server);
    $pdo->shouldReceive('query')->with("SELECT permission_name FROM fn_my_permissions(NULL, 'DATABASE')")->andReturn($database);
    $pdo->shouldReceive('query')->with('SELECT USER_NAME()')->andReturn($user);
    $pdo->shouldReceive('query')->with(Mockery::on(fn ($sql) => str_contains($sql, 'FROM sys.schemas')))->andReturn($count);
    $pdo->shouldReceive('query')->with(Mockery::on(fn ($sql) => str_contains($sql, 'FROM sys.database_permissions')))->andReturn($count);
    $pdo->shouldReceive('prepare')->with(Mockery::on(fn ($sql) => str_contains($sql, 'FROM sys.objects o JOIN sys.schemas')))->andReturn($otherObjects);
    $pdo->shouldReceive('prepare')->with("SELECT permission_name FROM fn_my_permissions(?, 'OBJECT')")->andReturn($permissions);
    $pdo->shouldReceive('prepare')->with('SELECT COUNT(*) FROM sys.triggers WHERE parent_id = OBJECT_ID(?) AND is_disabled = 0')->andReturn($triggers);

    app(WarehouseTarget::class)->checkPermissions($pdo, warehouseTarget(['driver' => 'sqlsrv']));
});
