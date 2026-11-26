<?php

use App\Http\Controllers\APIs\AttendanceController;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\User;
use App\Services\AttendanceSeeder;
use App\Services\ZKPunchClassifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    $this->travelTo(now()->setDate(2026, 11, 17)->setTime(8, 0));

    // Isolate attendance behavior from historical MySQL-only migrations.
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
    Schema::create('employees', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('id_number');
        $table->unsignedBigInteger('organization_id');
        $table->unsignedBigInteger('shift_id');
        $table->string('shift_status');
        $table->boolean('active')->default(true);
        $table->boolean('is_system_user')->default(false);
        $table->softDeletes();
    });
    Schema::create('shifts', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->decimal('duration_hours', 8, 2)->default(8);
        $table->string('pattern_type');
        $table->json('pattern_days');
        $table->string('shift_type');
        $table->time('start_time');
        $table->time('end_time');
        $table->boolean('track_late_checkin')->default(false);
    });
    Schema::create('leaves', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->string('status');
        $table->date('start_date');
        $table->date('end_date');
        $table->decimal('num_of_days', 8, 2)->nullable();
        $table->json('leave_days')->nullable();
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
    Schema::create('work_locations', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->decimal('latitude', 10, 7);
        $table->decimal('longitude', 10, 7);
    });
    Schema::create('employee_assignments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->unsignedBigInteger('work_location_id');
        $table->boolean('is_current');
    });
    Schema::create('attendances', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->date('date');
        $table->string('status');
        foreach (['check_in_time', 'check_out_time'] as $column) {
            $table->dateTime($column)->nullable();
        }
        foreach (['expected_check_in_time', 'expected_check_out_time', 'grace_period_end_time', 'early_checkout_threshold_time'] as $column) {
            $table->time($column)->nullable();
        }
        foreach (['latitude', 'longitude', 'worked_hours', 'overtime_hours', 'late_checkout_hours'] as $column) {
            $table->decimal($column, 10, 4)->nullable();
        }
        foreach (['is_late_checkin', 'within_grace_period', 'is_early_checkout', 'is_late_checkout', 'is_break_checkout'] as $column) {
            $table->boolean($column)->default(false);
        }
        foreach (['device_id', 'work_location_id', 'minutes_late', 'minutes_early', 'total_break_minutes', 'paid_break_minutes', 'excess_break_minutes', 'break_count'] as $column) {
            $table->integer($column)->nullable();
        }
        $table->timestamps();
    });

    DB::table('shifts')->insert([
        'id' => 1, 'name' => 'Day', 'pattern_type' => 'daily', 'shift_type' => 'day',
        'pattern_days' => json_encode(['Mon', 'Tue', 'Wed', 'Thu', 'Fri']),
        'start_time' => '08:00:00', 'end_time' => '17:00:00',
    ]);
    DB::table('users')->insert(['id' => 1, 'name' => 'Test Employee', 'email' => 'employee@example.test']);
    DB::table('employees')->insert([
        'id' => 1, 'user_id' => 1, 'id_number' => 'TEST-1', 'organization_id' => 1,
        'shift_id' => 1, 'shift_status' => 'on_leave',
    ]);
    DB::table('work_locations')->insert(['id' => 1, 'name' => 'Office', 'latitude' => 0, 'longitude' => 0]);
    DB::table('employee_assignments')->insert([
        'employee_id' => 1, 'work_location_id' => 1, 'is_current' => true,
    ]);

    $this->employee = Employee::findOrFail(1);
    $this->employee->setRelation('shifts', collect([$this->employee->shift]));
    $user = new User;
    $user->setRelation('employee', $this->employee);
    $this->actingAs($user);

    $this->checkIn = fn () => app(AttendanceController::class)->checkIn(Request::create('/api/attendance/checkin', 'POST', [
        'identifier_type' => 'id_number', 'identifier_value' => 'TEST-1',
        'latitude' => 0, 'longitude' => 0, 'work_location_id' => 1,
    ]));
    $this->seedAttendance = fn () => (new ReflectionMethod(AttendanceSeeder::class, 'seedStaffRecord'))
        ->invoke(app(AttendanceSeeder::class), $this->employee, now(), '2026-11-17');
});

function checkInLeave(array $attributes = []): Leave
{
    return Leave::create(array_replace([
        'employee_id' => 1,
        'status' => 'approved',
        'start_date' => '2026-11-17',
        'end_date' => '2026-11-17',
        'num_of_days' => '0.50',
        'leave_days' => [
            ['date' => '2026-11-17', 'day_part' => 'HALF_DAY_MORNING', 'hours' => '4.00', 'is_holiday' => false],
        ],
    ], $attributes));
}

test('sub-day leave allows a persisted check-in and seeding does not erase it', function (string $days) {
    checkInLeave(['num_of_days' => $days]);

    ($this->seedAttendance)();
    // SQLite does not truncate Eloquent datetimes for MySQL DATE columns.
    DB::table('attendances')->update(['date' => '2026-11-17']);
    expect(Attendance::sole()->status)->toBe('half_day_leave');

    $response = ($this->checkIn)();
    $this->assertSame(201, $response->getStatusCode(), $response->getContent());
    expect($response->getData()->message)->toBe('Check-in successful')
        ->and(Attendance::sole()->status)->toBe('clocked_in')
        ->and(Attendance::sole()->check_in_time)->not->toBeNull();

    DB::table('attendances')->update(['date' => '2026-11-17']);
    ($this->seedAttendance)();
    expect(Attendance::sole()->status)->toBe('clocked_in')
        ->and(Attendance::sole()->check_in_time)->not->toBeNull();
})->with(['0.01', '0.50', '0.99']);

test('full-day leave entries block check-in regardless of the total leave duration', function (?string $days) {
    checkInLeave([
        'num_of_days' => $days,
        'leave_days' => [
            ['date' => '2026-11-17', 'day_part' => 'FULL_DAY', 'hours' => '8.00', 'is_holiday' => false],
        ],
    ]);
    DB::table('employees')->where('id', 1)->update(['shift_status' => 'on_shift']);

    expect(($this->checkIn)()->getStatusCode())->toBe(403)
        ->and(Attendance::count())->toBe(0);

    ($this->seedAttendance)();
    expect(Attendance::sole()->status)->toBe('on_leave');
})->with(['1.00', '1.50', '2.00', null]);

test('partial leave does not bypass off-shift or sick-off restrictions', function (string $status) {
    checkInLeave();
    DB::table('employees')->where('id', 1)->update(['shift_status' => $status]);

    expect(($this->checkIn)()->getStatusCode())->toBe(403)
        ->and(Attendance::count())->toBe(0);
})->with(['off_shift', 'sick_off']);

test('partial leave does not bypass overlapping full-day leave', function () {
    checkInLeave();
    checkInLeave([
        'num_of_days' => '1.00',
        'leave_days' => [
            ['date' => '2026-11-17', 'day_part' => 'FULL_DAY', 'hours' => '8.00', 'is_holiday' => false],
        ],
    ]);

    expect(($this->checkIn)()->getStatusCode())->toBe(403)
        ->and(Attendance::count())->toBe(0);
});

test('only approved leave covering the check-in date can bypass a manual on-leave status', function (array $attributes) {
    checkInLeave($attributes);

    expect(($this->checkIn)()->getStatusCode())->toBe(403)
        ->and(Attendance::count())->toBe(0);
})->with([
    'pending' => [['status' => 'pending']],
    'cancelled' => [['status' => 'cancelled']],
    'future' => [['start_date' => '2026-11-18', 'end_date' => '2026-11-18']],
    'recalled date gap' => [['leave_days' => []]],
    'holiday' => [['leave_days' => [
        ['date' => '2026-11-17', 'day_part' => 'HALF_DAY_MORNING', 'hours' => '4.00', 'is_holiday' => true],
    ]]],
]);

test('a manual on-leave status without a leave record still blocks check-in', function () {
    expect(($this->checkIn)()->getStatusCode())->toBe(403)
        ->and(Attendance::count())->toBe(0);
});

test('biometric punches follow the same sub-day leave rule', function (string $days, string $scenario) {
    checkInLeave(['num_of_days' => $days]);
    $shift = $this->employee->shift;
    $classifier = Mockery::mock(ZKPunchClassifier::class)->makePartial();
    $classifier->shouldReceive('resolveShift')->once()->andReturn($shift);

    $result = $classifier->classify(['2026-11-17 08:00:00'], $this->employee, '2026-11-17');

    expect($result['scenario'])->toBe($scenario)
        ->and($result['check_in']->format('H:i:s'))->toBe('08:00:00');
})->with([
    ['0.50', 'missed_clockout'],
    ['1.00', 'missed_clockout'],
]);
