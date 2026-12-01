<?php

use App\Exports\Sheets\MasterSheet;
use App\Models\Attendance;
use App\Services\InterpretationService;

uses(Tests\TestCase::class);

function makeMasterAttendanceRecord(string $status, array $attributes = []): Attendance
{
    $record = new Attendance();
    $record->setRawAttributes(array_merge([
        'date' => '2026-11-25',
        'status' => $status,
        'worked_hours' => 0,
        'lost_minutes' => 0,
        'ot1_hours' => 0,
        'ot2_hours' => 0,
    ], $attributes), true);
    $record->setRelation('employee', null);
    $record->setRelation('shift', null);
    $record->setRelation('breakLogs', collect());

    return $record;
}

test('master sheet places approval before lost hours and keeps hour totals formula-driven', function () {
    $leave = makeMasterAttendanceRecord('on_leave', ['leave_type' => 'Maternity Leave']);
    $gatePass = makeMasterAttendanceRecord('gate_pass', [
        'exception_note' => 'Approved for appointment',
        'lost_minutes' => 95,
    ]);

    $rows = (new MasterSheet([$leave, $gatePass], '2026-11-25', '2026-11-25'))->array();

    expect($rows[2][18])->toBe('OT 2');
    expect($rows[2][19])->toBe("Leave / Gate Pass\nApproved");
    expect($rows[2][20])->toBe("Absent /\nLost Hours");
    expect($rows[3][19])->toBe('Maternity Leave – Approved');
    expect($rows[4][19])->toBe('Gate Pass – Approved for appointment');
    expect($rows[3][16])->toBe('=Y4+W4');
    expect($rows[3][20])->toBe('=Z4+X4/24');
    expect($rows[4][16])->toBe('=Y5+W5');
    expect($rows[4][20])->toBe('=Z5+X5/24');
    expect(abs($rows[4][25] - (95 / 1440)))->toBeLessThan(0.0000001);
    expect($rows[5][16])->toBe('=SUM(Q4:Q5)');
    expect($rows[5][20])->toBe('=SUM(U4:U5)');
});

test('master sheet hides system baselines while keeping adjustment columns visible', function () {
    $record = makeMasterAttendanceRecord('clocked_out', ['worked_hours' => 8.5]);
    $master = new MasterSheet([$record], '2026-11-25', '2026-11-25');
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $worksheet = $spreadsheet->getActiveSheet();

    $master->styles($worksheet);

    expect($worksheet->getColumnDimension('W')->getVisible())->toBeTrue();
    expect($worksheet->getColumnDimension('X')->getVisible())->toBeTrue();
    expect($worksheet->getColumnDimension('Y')->getVisible())->toBeFalse();
    expect($worksheet->getColumnDimension('Z')->getVisible())->toBeFalse();
});

test('attendance interpretation includes the approved leave type when available', function () {
    $interpreter = new InterpretationService();

    expect($interpreter->interpret([
        'status' => 'on_leave',
        'leave_type' => 'Maternity Leave',
    ]))->toBe('Absent with Approved Maternity Leave');

    expect($interpreter->interpret(['status' => 'on_leave']))
        ->toBe('Absent with Approved Leave');
});
