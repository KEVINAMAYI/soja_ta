<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\Leave;
use App\Models\LeaveDay;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One-time backfill: creates/updates attendance rows for already-saved approved
 * leaves whose days were never marked (e.g. leaves synced before attendance
 * tracking of leave days existed).
 *
 * Rules (mirrors App\Services\AttendanceSeeder::seedStaffRecord):
 *  - Full leave day  -> status 'on_leave'
 *  - Half leave day  -> status 'half_day_leave'
 *  - Rows that already show presence (checked in/out) are left untouched,
 *    even if the leave covered that whole day.
 *  - Weekends are never seeded (Sat/Sun are voluntary OT days).
 *  - Only past/current dates are backfilled; future leave days are left to
 *    the daily AttendanceSeeder.
 *
 * For leaves without per-day data (no day entries / leave_days), num_of_days
 * is allocated across the weekdays in range: full days first, and a fractional
 * remainder (e.g. the .5 in 1.5 or the .4 in 3.4) becomes a trailing half day.
 *
 * Run once with:
 *   php artisan db:seed --class=LeaveAttendanceBackfillSeeder
 *
 * Dry run (reports each proposed change and counts, writes nothing):
 *   DRY_RUN=1 php artisan db:seed --class=LeaveAttendanceBackfillSeeder
 *
 * Create missing attendance rows only (never updates existing rows):
 *   CREATE_ONLY=1 php artisan db:seed --class=LeaveAttendanceBackfillSeeder
 *
 * Dry run of create-only mode:
 *   DRY_RUN=1 CREATE_ONLY=1 php artisan db:seed --class=LeaveAttendanceBackfillSeeder
 */
class LeaveAttendanceBackfillSeeder extends Seeder
{
    private const PRESENCE_STATUSES = [
        'clocked_in', 'clocked_out', 'on_break', 'signed_out', 'boarding_in', 'on_trip', 'with_parent',
    ];

    private int $created = 0;

    private int $updated = 0;

    private int $skipped = 0;

    private bool $dryRun = false;

    private bool $createOnly = false;

    public function run(): void
    {
        $this->dryRun = filter_var(env('DRY_RUN', false), FILTER_VALIDATE_BOOL);
        $this->createOnly = filter_var(env('CREATE_ONLY', false), FILTER_VALIDATE_BOOL);

        if ($this->dryRun) {
            $this->command?->warn('DRY RUN: no attendance records will be written.');
        }

        if ($this->createOnly) {
            $this->command?->warn('CREATE ONLY: existing attendance records will not be updated.');
        }

        $today = now()->toDateString();

        Leave::with(['employee.shift', 'dayEntries'])
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $today)
            ->chunkById(100, function ($leaves) use ($today) {
                foreach ($leaves as $leave) {
                    try {
                        $this->backfillLeave($leave, $today);
                    } catch (Throwable $e) {
                        Log::error('Leave attendance backfill failed for leave.', [
                            'leave_id' => $leave->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $label = $this->dryRun ? 'Leave attendance backfill DRY RUN' : 'Leave attendance backfill complete';
        $verb = $this->dryRun ? 'would be ' : '';

        $this->command?->info(
            "{$label}: {$this->created} {$verb}created, {$this->updated} {$verb}updated, {$this->skipped} left as-is."
        );
    }

    private function backfillLeave(Leave $leave, string $today): void
    {
        if (! $leave->employee) {
            return;
        }

        $end = $leave->end_date->toDateString();
        $end = min($end, $today);

        foreach ($this->dayPartMap($leave, $end) as $date => $part) {
            if ($part === null) {
                continue;
            }

            $dow = Carbon::parse($date)->dayOfWeek;
            if ($dow === Carbon::SATURDAY || $dow === Carbon::SUNDAY) {
                continue;
            }

            $attendance = Attendance::firstOrNew([
                'employee_id' => $leave->employee_id,
                'date' => $date,
            ]);

            if ($this->createOnly && $attendance->exists) {
                $this->skipped++;
                continue;
            }

            // Already marked present that day — leave it as is, even for a full leave day.
            if ($attendance->exists && $this->showsPresence($attendance)) {
                $this->skipped++;
                continue;
            }

            $isNew = ! $attendance->exists;

            $attendance->fill([
                'status' => $part === LeaveDay::FULL_DAY ? 'on_leave' : 'half_day_leave',
                'check_in_time' => null,
                'check_out_time' => null,
                'worked_hours' => 0,
                'overtime_hours' => 0,
            ]);

            if ($attendance->isDirty()) {
                if ($this->dryRun) {
                    $this->logDryRunChange($leave, $attendance, $isNew);
                }

                if (! $this->dryRun) {
                    $attendance->save();
                }
                $isNew ? $this->created++ : $this->updated++;
            }
        }
    }

    private function logDryRunChange(Leave $leave, Attendance $attendance, bool $isNew): void
    {
        $dirty = $attendance->getDirty();
        $details = [
            'leave_id' => $leave->id,
            'employee_id' => $leave->employee_id,
            'date' => $attendance->date,
            'action' => $isNew ? 'create' : 'update',
        ];

        if ($isNew) {
            $details['attendance_values'] = $dirty;
        } else {
            $details['attendance_id'] = $attendance->id;
            $details['changes'] = [];

            foreach ($dirty as $field => $value) {
                $details['changes'][$field] = [
                    'from' => $attendance->getOriginal($field),
                    'to' => $value,
                ];
            }
        }

        $this->command?->line('DRY RUN: '.json_encode($details, JSON_UNESCAPED_SLASHES));
    }

    private function showsPresence(Attendance $attendance): bool
    {
        return $attendance->check_in_time !== null
            || $attendance->check_out_time !== null
            || in_array($attendance->status, self::PRESENCE_STATUSES, true);
    }

    /**
     * Map of date => LeaveDay::FULL_DAY|LeaveDay::HALF_DAY|null for every
     * backfillable date of the leave (start_date .. $end inclusive).
     *
     * @return array<string, string|null>
     */
    private function dayPartMap(Leave $leave, string $end): array
    {
        $map = [];
        $date = $leave->start_date->copy();
        $endDate = Carbon::parse($end);

        // Per-day data from ElevateHR (day entries or raw leave_days snapshot).
        if ($leave->dayEntries->isNotEmpty() || $leave->leave_days !== null) {
            while ($date->lte($endDate)) {
                $map[$date->toDateString()] = $leave->dayPartOn($date);
                $date->addDay();
            }

            return $map;
        }

        // No per-day data: allocate num_of_days across weekdays in range —
        // full days first, fractional remainder (1.5, 3.4, ...) as a half day.
        $remaining = (float) ($leave->num_of_days ?? 0);

        while ($date->lte($endDate)) {
            $dateString = $date->toDateString();

            if ($date->isWeekend()) {
                $map[$dateString] = null;
            } elseif ($leave->num_of_days === null) {
                // Legacy leaves without a day count: whole range is full-day leave.
                $map[$dateString] = LeaveDay::FULL_DAY;
            } else {
                $amount = $remaining >= 1 ? 1 : max(0, $remaining);
                $map[$dateString] = $amount >= 1
                    ? LeaveDay::FULL_DAY
                    : ($amount > 0 ? LeaveDay::HALF_DAY : null);
                $remaining -= $amount;
            }

            $date->addDay();
        }

        return $map;
    }
}
