<?php

use App\Mail\WarehouseRunReportMail;
use App\Models\Employee;
use App\Models\User;
use App\Models\WarehouseConnection;
use App\Models\WarehouseSyncRun;
use App\Services\Warehouse\WarehouseCheckFailed;
use App\Services\Warehouse\WarehouseConfiguration;
use App\Services\Warehouse\WarehouseDbaScript;
use App\Services\Warehouse\WarehouseReports;
use App\Services\Warehouse\WarehouseSchema;
use App\Services\Warehouse\WarehouseSource;
use App\Services\Warehouse\WarehouseSync;
use App\Services\Warehouse\WarehouseTarget;
use App\Services\Warehouse\WarehouseWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

uses(TestCase::class);

class RecordingWarehouseWriter extends WarehouseWriter
{
    public array $rows = [];

    public array $calls = [];

    public array $failures = [];

    public function __construct() {}

    public function upload(WarehouseConnection $connection, string $dataset, array $rows): array
    {
        $ids = array_column($rows, 'source_id');
        $this->calls[] = ['operation' => 'upload', 'dataset' => $dataset, 'ids' => $ids];
        $key = $dataset.':'.($ids[0] ?? 0);
        if (($this->failures[$key] ?? 0) > 0) {
            $this->failures[$key]--;
            throw new WarehouseCheckFailed('Injected target constraint rejection.');
        }
        $written = 0;
        foreach ($rows as $row) {
            $identity = $connection->organization_id.':'.$row['source_id'];
            if (($this->rows[$dataset][$identity]['payload_hash'] ?? null) !== $row['payload_hash']) {
                $this->rows[$dataset][$identity] = $row;
                $written++;
            }
        }

        return ['acknowledged' => count($rows), 'written' => $written, 'unchanged' => count($rows) - $written, 'deleted' => 0];
    }

    public function delete(WarehouseConnection $connection, string $dataset, array $ids): array
    {
        $this->calls[] = ['operation' => 'delete', 'dataset' => $dataset, 'ids' => $ids];
        foreach ($ids as $id) {
            unset($this->rows[$dataset][$connection->organization_id.':'.$id]);
        }

        return ['acknowledged' => 0, 'written' => 0, 'unchanged' => 0, 'deleted' => count($ids)];
    }
}

beforeEach(function () {
    config([
        'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'warehouse.allow_mysql_mock' => true, 'cache.default' => 'array',
        'mail.default' => 'smtp',
    ]);
    DB::purge('sqlite');
    Http::preventStrayRequests();
    Schema::create('users', fn (Blueprint $table) => $table->id());
    Schema::create('organizations', function (Blueprint $table) {
        $table->id();
        foreach (['name', 'address', 'email', 'phone_number', 'zkbio_base_url', 'zkbio_access_token', 'zkbio_device_sn'] as $name) {
            $table->string($name)->nullable();
        }
        $table->boolean('zkbio_enabled')->default(true);
        $table->timestamps();
    });
    Schema::create('departments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        $table->string('name');
        $table->text('description')->nullable();
        $table->unsignedBigInteger('unit_id')->nullable();
        $table->unsignedBigInteger('default_shift_id')->nullable();
        $table->timestamps();
    });
    Schema::create('shifts', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        foreach (['name', 'start_time', 'end_time', 'pattern_type', 'pattern_days', 'status'] as $name) {
            $table->string($name)->nullable();
        }
        $table->decimal('duration_hours')->nullable();
        $table->timestamps();
    });
    Schema::create('work_locations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        foreach (['name', 'type', 'address'] as $name) {
            $table->string($name)->nullable();
        }
        $table->boolean('active')->default(true);
        $table->decimal('latitude', 10, 7)->nullable();
        $table->decimal('longitude', 10, 7)->nullable();
        $table->timestamps();
    });
    Schema::create('employees', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        $table->unsignedBigInteger('department_id')->nullable();
        $table->unsignedBigInteger('shift_id')->nullable();
        foreach (['name', 'email', 'phone', 'zkbio_pin'] as $name) {
            $table->string($name)->nullable();
        }
        $table->boolean('is_system_user')->default(false);
        $table->boolean('active')->default(true);
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('employee_shifts', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->unsignedBigInteger('shift_id');
        $table->boolean('is_primary')->default(false);
        $table->timestamps();
    });
    Schema::create('employee_assignments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->unsignedBigInteger('work_location_id');
        $table->date('start_date')->nullable();
        $table->date('end_date')->nullable();
        $table->boolean('is_current')->default(false);
        $table->timestamps();
    });
    Schema::create('attendances', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->unsignedBigInteger('shift_id')->nullable();
        $table->unsignedBigInteger('work_location_id')->nullable();
        $table->date('date');
        $table->dateTime('check_in_time')->nullable();
        $table->dateTime('check_out_time')->nullable();
        foreach (['worked_hours', 'overtime_hours', 'ot1_hours', 'ot2_hours'] as $name) {
            $table->decimal($name, 12, 2)->default(0);
        }
        $table->string('status')->default('absent');
        $table->boolean('is_late_checkin')->default(false);
        $table->integer('minutes_late')->default(0);
        $table->boolean('is_early_checkout')->default(false);
        $table->integer('minutes_early')->default(0);
        $table->timestamps();
    });
    Schema::create('leaves', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        $table->unsignedBigInteger('employee_id');
        $table->unsignedBigInteger('department_id')->nullable();
        $table->string('leave_type')->nullable();
        $table->string('status');
        $table->date('start_date')->nullable();
        $table->date('end_date')->nullable();
        $table->decimal('num_of_days', 12, 2)->nullable();
        $table->timestamps();
    });
    Schema::create('leave_days', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('leave_id');
        $table->date('date');
        $table->decimal('hours', 8, 2)->default(0);
        $table->string('day_part')->nullable();
        $table->boolean('is_holiday')->default(false);
        $table->timestamps();
    });
    (require database_path('migrations/2026_12_08_090000_create_warehouse_connections.php'))->up();
    (require database_path('migrations/2026_12_09_090000_create_warehouse_sync_tables.php'))->up();
    (require database_path('migrations/2026_12_10_090000_add_report_recipients_to_warehouse_sync_runs.php'))->up();
    DB::table('users')->insert(['id' => 1]);
    foreach ([1, 2] as $org) {
        DB::table('organizations')->insert([
            'id' => $org, 'name' => 'Organisation '.$org, 'email' => "org{$org}@example.test",
            'zkbio_base_url' => 'https://devices.example.test', 'zkbio_access_token' => 'test-only-device-token',
            'zkbio_device_sn' => 'DEV'.$org,
        ]);
        DB::table('departments')->insert(['id' => $org, 'organization_id' => $org, 'name' => 'Department '.$org]);
        DB::table('shifts')->insert(['id' => $org, 'organization_id' => $org, 'name' => 'Day', 'start_time' => '08:00:00', 'end_time' => '17:00:00']);
        DB::table('work_locations')->insert(['id' => $org, 'organization_id' => $org, 'name' => 'Site '.$org]);
    }
    DB::table('departments')->insert(['id' => 3, 'organization_id' => 1, 'name' => 'Second department']);
    foreach ([1 => 1, 2 => 2, 3 => 1, 4 => 1, 5 => 1, 6 => 1] as $id => $org) {
        DB::table('employees')->insert([
            'id' => $id, 'organization_id' => $org, 'name' => 'Employee '.$id, 'zkbio_pin' => sprintf('%03d', $id),
            'department_id' => $org, 'shift_id' => $org, 'active' => $id !== 6,
            'deleted_at' => $id === 4 ? now() : null, 'is_system_user' => $id === 5,
        ]);
        DB::table('attendances')->insert([
            'id' => $id, 'employee_id' => $id, 'date' => '2001-01-01',
            'check_in_time' => '2001-01-01 08:00:00', 'check_out_time' => '2001-01-01 17:00:00',
            'status' => 'clocked_out', 'worked_hours' => 8, 'is_late_checkin' => $id === 3, 'minutes_late' => $id === 3 ? 15 : 0,
        ]);
        DB::table('employee_shifts')->insert(['employee_id' => $id, 'shift_id' => $org]);
    }
    DB::table('attendances')->where('id', 6)->update(['status' => 'absent', 'check_in_time' => null, 'check_out_time' => null]);
    DB::table('attendances')->insert(['id' => 7, 'employee_id' => 1, 'date' => '2001-01-02', 'status' => 'on_leave']);
    DB::table('employee_shifts')->insert(['employee_id' => 1, 'shift_id' => 2]);
    DB::table('employee_assignments')->insert([
        ['employee_id' => 1, 'work_location_id' => 1], ['employee_id' => 1, 'work_location_id' => 2],
    ]);
    foreach ([1 => 'pending', 2 => 'approved', 3 => 'cancelled', 4 => 'rejected'] as $id => $status) {
        DB::table('leaves')->insert(['id' => $id, 'employee_id' => $id === 2 ? 2 : 1, 'organization_id' => $id === 2 ? 2 : 1, 'status' => $status]);
        DB::table('leave_days')->insert(['leave_id' => $id, 'date' => '2001-01-01', 'hours' => 4, 'day_part' => 'half_day']);
    }
    $this->writer = new RecordingWarehouseWriter;
    $this->app->instance(WarehouseWriter::class, $this->writer);
});

function warehouseSyncConnection(array $settings = []): WarehouseConnection
{
    $form = array_replace(app(WarehouseConfiguration::class)->form(), [
        'driver' => 'mysql_mock', 'host' => '127.0.0.1', 'port' => 3306,
        'database' => 'soja_warehouse_mock_testing', 'username' => 'svc_warehouse',
        'alert_email' => 'integration@example.test', 'batch_size' => 2, 'retry_attempts' => 1, 'retry_wait_minutes' => 1,
    ], $settings);
    $connection = app(WarehouseConfiguration::class)->save(1, $form, 'test-only-password');
    $connection->preflightRuns()->create([
        'configuration_version' => $connection->configuration_version, 'created_by' => 1,
        'is_mock' => true, 'status' => 'passed', 'checks' => [], 'started_at' => now(), 'finished_at' => now(),
    ]);

    return $connection;
}

function finishWarehouseRun(WarehouseSyncRun $run): WarehouseSyncRun
{
    $sync = app(WarehouseSync::class);
    for ($tick = 0; $tick < 250; $tick++) {
        if ($run->fresh()->status !== 'running') {
            return $run->fresh();
        }
        if (! $sync->tick($run->warehouse_connection_id)) {
            throw new RuntimeException('Unexpected waiting retry or lock while finishing test run.');
        }
    }
    throw new RuntimeException('Warehouse run did not terminate within its test bound.');
}

function warehouseSyncUser(string $role = 'super-admin', int $organizationId = 1): User
{
    $user = new User(['name' => 'Warehouse test user']);
    $user->id = 1;
    $user->setRelation('roles', new Collection([new Role(['name' => $role, 'guard_name' => 'web'])]));
    $user->setRelation('employee', new Employee(['organization_id' => $organizationId]));

    return $user;
}

test('historical feeds follow dependency order, cursor through old records and never leak tenants', function () {
    Http::fake();
    DB::table('organizations')->where('id', 1)->update([
        'zkbio_enabled' => false, 'zkbio_base_url' => null, 'zkbio_access_token' => null, 'zkbio_device_sn' => null,
    ]);
    $connection = warehouseSyncConnection();
    $run = finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));

    expect($run->status)->toBe('succeeded')
        ->and($connection->fresh()->historicalComplete())->toBeTrue()
        ->and($connection->fresh()->enabled)->toBeFalse()
        ->and(array_keys($this->writer->rows['employees']))->toBe(['1:1', '1:3', '1:6'])
        ->and(array_keys($this->writer->rows['timesheets']))->toBe(['1:1', '1:3', '1:6', '1:7'])
        ->and(array_keys($this->writer->rows['exceptions']))->toBe(['1:3', '1:6'])
        ->and(count($this->writer->rows['organization']))->toBe(1)
        ->and(count($this->writer->rows['rosters']))->toBe(3)
        ->and(count($this->writer->rows['assignments']))->toBe(1)
        ->and(count($this->writer->rows['leaves']))->toBe(2)
        ->and(count($this->writer->rows['leave_days']))->toBe(2)
        ->and(array_keys($this->writer->rows['punches']))->toBe(['1:1', '1:2', '1:5', '1:6'])
        ->and($this->writer->rows['punches']['1:1']['direction'])->toBe('in')
        ->and($this->writer->rows['punches']['1:2']['direction'])->toBe('out')
        ->and($this->writer->rows['punches']['1:1']['vendor_log_id'])->toBeNull();
    $uploads = array_values(array_filter($this->writer->calls, fn ($call) => $call['operation'] === 'upload' && $call['ids'] !== []));
    expect(array_values(array_unique(array_column($uploads, 'dataset'))))->toBe([
        'organization', 'departments', 'locations', 'shifts', 'employees', 'rosters', 'assignments', 'punches', 'timesheets', 'leaves', 'leave_days', 'exceptions',
    ]);
    foreach ($uploads as $upload) {
        expect(count($upload['ids']))->toBeLessThanOrEqual(2);
    }
    expect($run->batches()->where('dataset', 'employees')->where('operation', 'export')->pluck('cursor_from')->all())->toBe([0, 3])
        ->and($this->writer->rows['timesheets']['1:1']['date'])->toBe('2001-01-01')
        ->and($this->writer->rows['employees']['1:6']['active'])->toBe(0);
    expect($run->stages)->not->toContain('raw_import');
    Http::assertNothingSent();
});

test('punch cursors split attendance pairs and reconcile edited and removed timestamps', function () {
    Http::fake();
    $connection = warehouseSyncConnection(['batch_size' => 1]);
    $sync = app(WarehouseSync::class);
    $run = finishWarehouseRun($sync->start($connection->id, 'historical', 1));
    expect($run->batches()->where('dataset', 'punches')->where('operation', 'export')->pluck('cursor_from')->all())
        ->toBe([0, 1, 2, 5]);
    DB::table('attendances')->where('id', 1)->update([
        'check_in_time' => '2001-01-01 09:00:00', 'check_out_time' => null,
    ]);
    $run = finishWarehouseRun($sync->start($connection->id, 'daily', 1));
    expect($run->status)->toBe('succeeded')
        ->and($this->writer->rows['punches']['1:1']['event_time'])->toBe('2001-01-01 09:00:00')
        ->and($this->writer->rows['punches'])->not->toHaveKey('1:2')
        ->and($this->writer->rows['punches'])->toHaveKeys(['1:5', '1:6']);
    Http::assertNothingSent();
});

test('a legacy run waiting for device discovery resumes from saved attendance without device requests', function () {
    Http::fake();
    $connection = warehouseSyncConnection();
    $sync = app(WarehouseSync::class);
    $run = $sync->start($connection->id, 'historical', 1);
    $stages = $run->stages;
    $punchStage = array_search('punches', $stages, true);
    array_splice($stages, $punchStage, 0, 'raw_import');
    $run->update(['stages' => $stages, 'stage_index' => $punchStage]);
    $batch = $run->batches()->create([
        'stage_index' => $punchStage, 'dataset' => 'raw_import', 'operation' => 'discover',
        'status' => 'retry', 'available_at' => now()->addHour(), 'last_error' => 'Missing device connection.',
    ]);
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')
        ->and($batch->fresh()->status)->toBe('skipped')
        ->and($this->writer->rows['punches'])->toHaveKeys(['1:1', '1:2', '1:5', '1:6']);
    Http::assertNothingSent();
});

test('a legacy run already past punches rescans and reconciles old punch identities', function () {
    Http::fake();
    $connection = warehouseSyncConnection();
    $sync = app(WarehouseSync::class);
    $run = $sync->start($connection->id, 'historical', 1);
    $stages = $run->stages;
    $punchStage = array_search('punches', $stages, true);
    array_splice($stages, $punchStage, 0, 'raw_import');
    $run->update([
        'stages' => $stages, 'stage_index' => $punchStage + 2,
        'progress' => ['punches' => ['cursor' => 999], 'delete:punches' => ['cursor' => 999]],
    ]);
    DB::table('warehouse_sync_records')->insert([
        'warehouse_connection_id' => $connection->id, 'dataset' => 'punches',
        'source_id' => 99, 'last_seen_run_id' => $run->id,
    ]);
    $this->writer->rows['punches']['1:99'] = ['source_id' => 99];
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')
        ->and($this->writer->rows['punches'])->toHaveKeys(['1:1', '1:2', '1:5', '1:6'])
        ->and($this->writer->rows['punches'])->not->toHaveKey('1:99');
    Http::assertNothingSent();
});

test('retrying a legacy partial run skips obsolete device failures and rescans punches', function () {
    Http::fake();
    $connection = warehouseSyncConnection();
    $sync = app(WarehouseSync::class);
    $run = $sync->start($connection->id, 'historical', 1);
    $stages = $run->stages;
    $punchStage = array_search('punches', $stages, true);
    array_splice($stages, $punchStage, 0, 'raw_import');
    $run->update(['stages' => $stages, 'stage_index' => count($stages), 'status' => 'partial']);
    $batch = $run->batches()->create([
        'stage_index' => $punchStage, 'dataset' => 'raw_import', 'operation' => 'discover',
        'status' => 'failed', 'last_error' => 'Missing device connection.',
    ]);
    $sync->retry($connection->id, $run->id);
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')
        ->and($batch->fresh()->status)->toBe('skipped')
        ->and($this->writer->rows['punches'])->toHaveKeys(['1:1', '1:2', '1:5', '1:6']);
    Http::assertNothingSent();
});

test('retries wait, log every reason, continue past exhausted ranges and block daily sync until replay succeeds', function () {
    $connection = warehouseSyncConnection();
    $sync = app(WarehouseSync::class);
    $this->writer->failures['employees:1'] = 2;
    $run = $sync->start($connection->id, 'historical', 1);
    for ($i = 0; $i < 20; $i++) {
        $sync->tick($connection->id);
        if ($run->batches()->where('status', 'retry')->exists()) {
            break;
        }
    }
    $calls = count($this->writer->calls);
    expect($sync->tick($connection->id))->toBeFalse()->and(count($this->writer->calls))->toBe($calls);
    $this->travel(61)->seconds();
    $run = finishWarehouseRun($run);
    $failed = $run->batches()->where('status', 'failed')->sole();
    expect($run->status)->toBe('partial')->and($connection->fresh()->historicalComplete())->toBeFalse()
        ->and($failed->cursor_from)->toBe(0)->and($failed->cursor_to)->toBe(3)
        ->and($failed->attempts()->where('status', 'failed')->count())->toBe(2)
        ->and($failed->attempts()->pluck('failure_reason')->unique()->all())->toBe(['Injected target constraint rejection.'])
        ->and($failed->getRawOriginal('payload'))->not->toContain('Employee 1')
        ->and($failed->toArray())->not->toHaveKey('payload')
        ->and($this->writer->rows['employees'])->toHaveKey('1:6')
        ->and($this->writer->rows['employees'])->not->toHaveKey('1:1')
        ->and(fn () => $sync->start($connection->id, 'daily', 1))->toThrow(WarehouseCheckFailed::class, 'every historical batch')
        ->and(fn () => $sync->activate($connection->id, true))->toThrow(WarehouseCheckFailed::class, 'Historical loading');
    $sync->retry($connection->id, $run->id);
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')->and($connection->fresh()->historicalComplete())->toBeTrue()
        ->and($failed->fresh()->attempts)->toBe(3)
        ->and($failed->fresh()->payload)->toBeNull()
        ->and(count($this->writer->rows['employees']))->toBe(3);
});

test('daily reconciliation applies old edits, inserts new identities and removes only managed deleted or cancelled rows', function () {
    $connection = warehouseSyncConnection();
    $sync = app(WarehouseSync::class);
    finishWarehouseRun($sync->start($connection->id, 'historical', 1));
    $sync->activate($connection->id, true);
    $this->writer->rows['employees']['1:999'] = ['name' => 'Unmanaged target row'];
    $this->writer->rows['employees']['2:1'] = ['name' => 'Other tenant'];
    DB::table('employees')->where('id', 1)->update(['name' => 'Edited employee']);
    DB::table('employees')->where('id', 3)->delete();
    DB::table('employees')->insert(['id' => 20, 'organization_id' => 1, 'name' => 'New employee', 'zkbio_pin' => '003']);
    DB::table('attendances')->where('id', 1)->update(['worked_hours' => 9.5]);
    DB::table('attendances')->where('id', 7)->delete();
    DB::table('leaves')->where('id', 1)->update(['status' => 'cancelled']);
    DB::table('employee_shifts')->where('id', 1)->delete();

    $run = finishWarehouseRun($sync->start($connection->id, 'daily', 1));
    expect($run->status)->toBe('succeeded')
        ->and($this->writer->rows['employees']['1:1']['name'])->toBe('Edited employee')
        ->and($this->writer->rows['employees'])->toHaveKey('1:20')->not->toHaveKey('1:3')
        ->and($this->writer->rows['employees']['1:999']['name'])->toBe('Unmanaged target row')
        ->and($this->writer->rows['employees']['2:1']['name'])->toBe('Other tenant')
        ->and($this->writer->rows['timesheets']['1:1']['worked_hours'])->toBe('9.50')
        ->and($this->writer->rows['timesheets'])->not->toHaveKeys(['1:3', '1:7'])
        ->and($this->writer->rows['leaves'])->not->toHaveKey('1:1')
        ->and($this->writer->rows['leave_days'])->not->toHaveKey('1:1')
        ->and($run->summary['employees']['deleted'])->toBe(1)
        ->and(count($this->writer->rows['punches']))->toBe(2)
        ->and($run->summary['locations']['written'])->toBe(0)
        ->and($run->summary['locations']['unchanged'])->toBe(1);
});

test('a failed source page is not mistaken for completion and its remaining cursor ranges are recovered', function () {
    DB::table('departments')->insert([
        ['id' => 5, 'organization_id' => 1, 'name' => 'Third'], ['id' => 7, 'organization_id' => 1, 'name' => 'Fourth'],
    ]);
    $real = new WarehouseSource;
    $fail = true;
    $source = Mockery::mock(WarehouseSource::class)->makePartial();
    $source->shouldReceive('read')->andReturnUsing(function (...$arguments) use ($real, &$fail) {
        if ($fail && $arguments[1] === 'departments') {
            throw new PDOException('Do not leak SQL or test-secret-password');
        }

        return $real->read(...$arguments);
    });
    $this->app->instance(WarehouseSource::class, $source);
    $connection = warehouseSyncConnection(['retry_attempts' => 0]);
    $sync = app(WarehouseSync::class);
    $run = finishWarehouseRun($sync->start($connection->id, 'historical', 1));
    expect($run->status)->toBe('partial')
        ->and($run->batches()->where('status', 'failed')->sole()->last_error)->not->toContain('test-secret-password');
    $fail = false;
    $sync->retry($connection->id, $run->id);
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')->and(count($this->writer->rows['departments']))->toBe(4);
});

test('an interrupted worker records the lost acknowledgement and safely replays an already committed identity', function () {
    $connection = warehouseSyncConnection();
    $sync = app(WarehouseSync::class);
    $run = $sync->start($connection->id, 'historical', 1);
    $rows = app(WarehouseSource::class)->read(1, 'organization', 0, 1, 2);
    $this->writer->upload($connection, 'organization', $rows);
    $batch = $run->batches()->create([
        'stage_index' => 0, 'dataset' => 'organization', 'operation' => 'export',
        'status' => 'running', 'attempts' => 1, 'payload' => $rows, 'cursor_to' => 1,
        'context' => ['upper_id' => 1, 'exhausted' => true],
    ]);
    $batch->attempts()->create(['attempt_number' => 1, 'status' => 'running', 'started_at' => now()]);
    $sync->tick($connection->id);
    expect($batch->fresh()->status)->toBe('retry')
        ->and($batch->attempts()->first()->failure_reason)->toContain('before recording a local acknowledgement');
    $this->travel(61)->seconds();
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')->and(count($this->writer->rows['organization']))->toBe(1)
        ->and($run->summary['organization']['unchanged'])->toBe(1);
});

test('cursor export defaults to 100, caps at 500 and binds cursors to both tenant and dataset', function () {
    for ($id = 10; $id < 525; $id++) {
        DB::table('employees')->insert(['id' => $id, 'organization_id' => 1, 'name' => 'Employee '.$id]);
    }
    Sanctum::actingAs(warehouseSyncUser('admin'), ['warehouse:read']);
    $first = $this->getJson('/api/warehouse/export/employees')->assertOk()->assertJsonCount(100, 'data')
        ->assertJsonPath('batch_size', 100);
    $cursor = $first->json('next_cursor');
    expect($cursor)->not->toBeNull();
    $next = $this->getJson('/api/warehouse/export/employees?'.http_build_query(['cursor' => $cursor, 'limit' => 500]))
        ->assertOk()->assertJsonPath('next_cursor', null);
    expect($next->json('data.0.source_id'))->toBeGreaterThan($first->json('data.99.source_id'));
    $this->getJson('/api/warehouse/export/employees?limit=501')->assertUnprocessable();
    $this->getJson('/api/warehouse/export/employees?limit=0')->assertUnprocessable();
    $this->getJson('/api/warehouse/export/timesheets?'.http_build_query(['cursor' => $cursor]))->assertUnprocessable();
    Sanctum::actingAs(warehouseSyncUser('admin', 2), ['warehouse:read']);
    $this->getJson('/api/warehouse/export/employees?'.http_build_query(['cursor' => $cursor]))->assertUnprocessable();
    Sanctum::actingAs(warehouseSyncUser('employee'), ['warehouse:read']);
    $this->getJson('/api/warehouse/export/employees')->assertForbidden();
    Sanctum::actingAs(warehouseSyncUser('admin'), ['attendance:read']);
    $this->getJson('/api/warehouse/export/employees')->assertForbidden();
});

test('batch settings reject invalid bounds and active runs cannot be reconfigured or overlapped', function () {
    $connection = warehouseSyncConnection();
    $form = app(WarehouseConfiguration::class)->form($connection);
    expect(app(WarehouseConfiguration::class)->form()['batch_size'])->toBe(100);
    foreach ([0, 501] as $size) {
        expect(fn () => app(WarehouseConfiguration::class)->save(1, array_replace($form, ['batch_size' => $size]), ''))
            ->toThrow(ValidationException::class);
    }
    app(WarehouseSync::class)->start($connection->id, 'historical', 1);
    expect(fn () => app(WarehouseConfiguration::class)->save(1, $form, ''))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(WarehouseSync::class)->start($connection->id, 'historical', 1))
        ->toThrow(WarehouseCheckFailed::class, 'already active');
});

test('role-scoped controls cannot start another tenant run and expose real monitoring without payloads', function () {
    $connection = warehouseSyncConnection();
    $this->actingAs(warehouseSyncUser('admin'));
    Volt::test('admin.account-settings.integrations.index')->call('startHistorical')->assertForbidden();
    Volt::test('admin.account-settings.integrations.index')->call('setActivation', true)->assertForbidden();
    Volt::test('admin.account-settings.integrations.index')->call('runSyncNow')->assertHasErrors(['operation']);
    $run = finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));
    Volt::test('admin.account-settings.integrations.index')->call('viewRun', $run->id)
        ->assertSee('batch and retry log')->assertSee('succeeded')
        ->assertDontSee('test-only-password')->assertDontSee('test-only-device-token')
        ->call('downloadDictionary')->assertFileDownloaded('soja-warehouse-data-dictionary.txt');
    $this->actingAs(warehouseSyncUser('admin', 2));
    Volt::test('admin.account-settings.integrations.index')->call('viewRun', $run->id)->assertNotFound();
});

test('summary PDF mail uses saved counters without rereading attendance', function () {
    Mail::fake();
    $connection = warehouseSyncConnection(['alert_email' => 'integration@example.test, copy@example.test']);
    $run = finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));
    $businessReads = [];
    DB::listen(function ($query) use (&$businessReads) {
        if (preg_match('/\\b(attendances|employees|leaves)\\b/i', $query->sql)) {
            $businessReads[] = $query->sql;
        }
    });
    app(WarehouseReports::class)->sendPending();
    expect($businessReads)->toBe([])->and($run->fresh()->report_status)->toBe('sent');
    Mail::assertSent(WarehouseRunReportMail::class, function ($mail) {
        $mail->build();

        return $mail->hasTo('integration@example.test') && $mail->hasCc('copy@example.test')
            && str_starts_with($mail->rawAttachments[0]['data'], '%PDF');
    });
    app(WarehouseReports::class)->sendPending();
    Mail::assertSentCount(1);
});

test('failed PDF delivery is retried and exposed without leaking transport details', function () {
    $connection = warehouseSyncConnection();
    $run = finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));
    Mail::shouldReceive('to')->twice()->with('integration@example.test')
        ->andThrow(new TransportException('SMTP test-private-password must not leak'));
    $reports = app(WarehouseReports::class);
    $reports->sendPending();
    expect($run->fresh()->report_status)->toBe('pending')->and($run->fresh()->report_attempts)->toBe(1)
        ->and($run->fresh()->report_error)->not->toContain('test-private-password');
    $reports->sendPending();
    expect($run->fresh()->report_attempts)->toBe(1);
    $this->travel(61)->seconds();
    $reports->sendPending();
    expect($run->fresh()->report_status)->toBe('failed')->and($run->fresh()->report_attempts)->toBe(2);
    $this->actingAs(warehouseSyncUser('admin'));
    Volt::test('admin.account-settings.integrations.index')->assertSee('Retry PDF email')
        ->call('retryReport', $run->id)->assertHasNoErrors();
    expect($run->fresh()->report_status)->toBe('pending');
});

test('non-delivering mailers cannot produce a falsely sent PDF status', function (string $mailer) {
    Mail::fake();
    config(['mail.default' => $mailer]);
    $connection = warehouseSyncConnection(['retry_attempts' => 0]);
    $run = finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));
    app(WarehouseReports::class)->sendPending();
    expect($run->fresh()->report_status)->toBe('failed')
        ->and($run->fresh()->report_error)->toContain('cannot deliver the PDF');
    Mail::assertNothingSent();
})->with(['log', 'failover']);

test('partial daily runs do not delete records, and retry uploads use current source values rather than stale snapshots', function () {
    $connection = warehouseSyncConnection(['retry_attempts' => 0]);
    $sync = app(WarehouseSync::class);
    finishWarehouseRun($sync->start($connection->id, 'historical', 1));
    DB::table('employees')->where('id', 3)->delete();
    $this->writer->failures['employees:1'] = 1;
    $run = finishWarehouseRun($sync->start($connection->id, 'daily', 1));
    expect($run->status)->toBe('partial')->and($this->writer->rows['employees'])->toHaveKey('1:3');
    DB::table('employees')->where('id', 1)->update(['name' => 'Edited while awaiting retry']);
    $sync->retry($connection->id, $run->id);
    $run = finishWarehouseRun($run);
    expect($run->status)->toBe('succeeded')->and($this->writer->rows['employees'])->not->toHaveKey('1:3')
        ->and($this->writer->rows['employees']['1:1']['name'])->toBe('Edited while awaiting retry');
});

test('SQL Server uploads split a 500-row batch below its 2100-parameter ceiling within one transaction', function () {
    $connection = warehouseSyncConnection();
    $connection->driver = 'sqlsrv';
    $connection->schema_name = 'client_dw';
    $sourceRow = app(WarehouseSource::class)->read(1, 'timesheets', 0, 1, 1)[0];
    $rows = [];
    for ($id = 1; $id <= 500; $id++) {
        $rows[] = array_replace($sourceRow, ['source_id' => $id]);
    }
    $read = Mockery::mock(PDOStatement::class);
    $read->shouldReceive('execute')->once()->withArgs(fn ($bindings) => count($bindings) === 501)->andReturn(true);
    $read->shouldReceive('fetchAll')->once()->with(PDO::FETCH_KEY_PAIR)->andReturn([]);
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
    $pdo->shouldReceive('prepare')->withArgs(fn ($sql) => str_starts_with($sql, 'SELECT source_id'))->once()->andReturn($read);
    $statement = Mockery::mock(PDOStatement::class);
    $uploaded = 0;
    $statement->shouldReceive('execute')->andReturnUsing(function ($bindings) use (&$uploaded, $sourceRow) {
        expect(count($bindings))->toBeLessThanOrEqual(2000);
        $uploaded += intdiv(count($bindings), count($sourceRow));

        return true;
    });
    $pdo->shouldReceive('prepare')->withArgs(fn ($sql) => str_contains($sql, 'MERGE [client_dw].[dw_timesheets] WITH (HOLDLOCK)'))->andReturn($statement);
    $pdo->shouldReceive('commit')->once()->andReturn(true);
    $pdo->shouldReceive('inTransaction')->once()->andReturn(false);
    $target = Mockery::mock(WarehouseTarget::class)->makePartial();
    $target->shouldReceive('connect')->once()->andReturn($pdo);
    $writer = new WarehouseWriter($target, app(WarehouseSchema::class));
    expect($writer->upload($connection, 'timesheets', $rows)['written'])->toBe(500)
        ->and($uploaded)->toBe(500);
});

test('nightly command requires historical completion and activation and creates only one scheduled run per EAT date', function () {
    $connection = warehouseSyncConnection();
    $this->artisan('warehouse:sync')->assertSuccessful();
    expect(WarehouseSyncRun::count())->toBe(0);
    finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));
    $this->artisan('warehouse:sync')->assertSuccessful();
    expect(WarehouseSyncRun::count())->toBe(1);
    app(WarehouseSync::class)->activate($connection->id, true);
    $this->artisan('warehouse:sync')->assertSuccessful();
    $this->artisan('warehouse:sync')->assertSuccessful();
    expect(WarehouseSyncRun::count())->toBe(2)
        ->and(WarehouseSyncRun::latest('id')->first()->scheduled_for)->toBe(now('Africa/Nairobi')->toDateString());
});

test('processing command resumes durable work and sends one outcome report without changing the record cap', function () {
    Mail::fake();
    $connection = warehouseSyncConnection();
    $run = app(WarehouseSync::class)->start($connection->id, 'historical', 1);
    $this->artisan('warehouse:process', ['--batches' => 1])->assertSuccessful();
    expect($run->fresh()->status)->toBe('running');
    $this->artisan('warehouse:process', ['--batches' => 1000])->assertSuccessful();
    expect($run->fresh()->status)->toBe('succeeded')->and($run->fresh()->report_status)->toBe('sent')
        ->and($run->batches()->max('row_count'))->toBeLessThanOrEqual(2);
    Mail::assertSentCount(1);
    $this->artisan('warehouse:process', ['--batches' => 1001])->assertExitCode(2);
});

test('reconciliation rechecks a restored employee before removing its managed target identity', function () {
    $connection = warehouseSyncConnection();
    finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'historical', 1));
    DB::table('employees')->where('id', 3)->update(['deleted_at' => now()]);
    $real = new WarehouseSource;
    $source = Mockery::mock(WarehouseSource::class)->makePartial();
    $source->shouldReceive('find')->andReturnUsing(function ($organizationId, $dataset, $ids) use ($real) {
        if ($dataset === 'employees' && in_array(3, $ids, true)) {
            DB::table('employees')->where('id', 3)->update(['deleted_at' => null]);
        }

        return $real->find($organizationId, $dataset, $ids);
    });
    $this->app->instance(WarehouseSource::class, $source);
    $run = finishWarehouseRun(app(WarehouseSync::class)->start($connection->id, 'daily', 1));
    expect($run->status)->toBe('succeeded')->and($this->writer->rows['employees'])->toHaveKey('1:3')
        ->and(DB::table('warehouse_sync_records')->where('dataset', 'employees')->where('source_id', 3)->value('last_seen_run_id'))->toBe($run->id);
});

test('real MySQL warehouse loads 500-row batches and reconciles older edits and hard deletions without duplicates', function () {
    if (env('WAREHOUSE_MYSQL_SMOKE') !== true) {
        $this->markTestSkipped('Opt in with WAREHOUSE_MYSQL_SMOKE=true on the local MySQL instance.');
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
    $created = false;
    try {
        $admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
        $created = true;
        $connection = warehouseSyncConnection(['batch_size' => 500]);
        $connection->update(['database' => $database, 'username' => $username, 'port' => $mysql['port']]);
        $admin->exec(str_replace('<set a strong password>', 'test-only-password', app(WarehouseDbaScript::class)->generate($connection)));
        app(WarehouseTarget::class)->checkPermissions(app(WarehouseTarget::class)->connect($connection), $connection);
        for ($id = 100; $id < 603; $id++) {
            DB::table('employees')->insert(['id' => $id, 'organization_id' => 1, 'name' => 'Employee '.$id]);
        }
        $this->app->forgetInstance(WarehouseWriter::class);
        $sync = app(WarehouseSync::class);
        $run = finishWarehouseRun($sync->start($connection->id, 'historical', 1));
        expect($run->status)->toBe('succeeded')
            ->and((int) $admin->query("SELECT COUNT(*) FROM `{$database}`.dw_employees")->fetchColumn())->toBe(506)
            ->and($run->batches()->where('dataset', 'employees')->where('operation', 'export')->pluck('row_count')->all())->toBe([500, 6]);
        DB::table('employees')->where('id', 1)->update(['name' => 'Historical correction']);
        DB::table('attendances')->where('id', 1)->update(['worked_hours' => 9.25]);
        DB::table('employees')->where('id', 3)->delete();
        DB::table('leaves')->where('id', 1)->update(['status' => 'cancelled']);
        $daily = finishWarehouseRun($sync->start($connection->id, 'daily', 1));
        expect($daily->status)->toBe('succeeded')
            ->and($admin->query("SELECT name FROM `{$database}`.dw_employees WHERE source_id=1")->fetchColumn())->toBe('Historical correction')
            ->and((float) $admin->query("SELECT worked_hours FROM `{$database}`.dw_timesheets WHERE source_id=1")->fetchColumn())->toBe(9.25)
            ->and((int) $admin->query("SELECT COUNT(*) FROM `{$database}`.dw_employees")->fetchColumn())->toBe(505)
            ->and((int) $admin->query("SELECT COUNT(*) FROM `{$database}`.dw_leaves")->fetchColumn())->toBe(1)
            ->and($daily->summary['employees']['written'])->toBe(1)
            ->and($daily->summary['employees']['unchanged'])->toBe(504);

        config(['database.connections.warehouse_migration_test' => array_replace($mysql, ['database' => $database])]);
        DB::setDefaultConnection('warehouse_migration_test');
        try {
            Schema::create('organizations', fn (Blueprint $table) => $table->id());
            Schema::create('users', fn (Blueprint $table) => $table->id());
            (require database_path('migrations/2026_12_08_090000_create_warehouse_connections.php'))->up();
            (require database_path('migrations/2026_12_09_090000_create_warehouse_sync_tables.php'))->up();
            expect(Schema::hasTable('warehouse_sync_attempts'))->toBeTrue()
                ->and(Schema::hasTable('warehouse_raw_punches'))->toBeTrue();
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('warehouse_migration_test');
        }
    } finally {
        if ($created) {
            $admin->exec("DROP USER IF EXISTS '{$username}'@'127.0.0.1'");
            $admin->exec("DROP DATABASE `{$database}`");
        }
    }
});
