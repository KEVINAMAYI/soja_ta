<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Leave extends Model
{
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'department_id',
        'organization_id',
        'leave_type',
        'status',
        'start_date',
        'end_date',
        'reason',
        'contact_during_leave',
        'emergency_contact',
        'handover_to',
        'expected_resumption',
        'num_of_days',
        'leave_days',
        'elevatehr_reference',
        'elevatehr_event_id',
        'elevatehr_sequence',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'expected_resumption' => 'date',
        'num_of_days' => 'decimal:2',
        'leave_days' => 'array',
        'elevatehr_sequence' => 'integer',
    ];

    public function isShorterThanOneDay(): bool
    {
        return $this->num_of_days !== null && (float) $this->num_of_days < 1;
    }

    public function daysInRange(string|DateTimeInterface $start, string|DateTimeInterface $end): float
    {
        $start = Carbon::parse($start)->toDateString();
        $end = Carbon::parse($end)->toDateString();

        if ($this->dayEntries()->exists()) {
            return (float) $this->dayEntries()
                ->whereBetween('date', [$start, $end])
                ->get()
                ->sum(fn (LeaveDay $day) => $day->is_holiday ? 0 : match ($day->day_part) {
                    LeaveDay::FULL_DAY => 1,
                    LeaveDay::HALF_DAY => 0.5,
                    default => 0,
                });
        }

        if ($this->leave_days !== null) {
            $shiftHours = (float) ($this->employee?->shift?->duration_hours ?? 8);

            return (float) collect($this->leave_days)
                ->filter(fn ($day) => $day['date'] >= $start && $day['date'] <= $end)
                ->sum(fn ($day) => match (LeaveDay::classify($day, $shiftHours)) {
                    LeaveDay::FULL_DAY => 1,
                    LeaveDay::HALF_DAY => 0.5,
                    default => 0,
                });
        }

        $from = $this->start_date->max($start);
        $to = $this->end_date->min($end);

        return $from->gt($to) ? 0 : $from->diffInDays($to) + 1;
    }

    public function dayPartOn(string|DateTimeInterface $date): ?string
    {
        $date = Carbon::parse($date)->toDateString();
        $entry = $this->dayEntries()->whereDate('date', $date)->first();

        if ($entry) {
            return $entry->day_part;
        }

        if ($this->leave_days !== null) {
            $day = collect($this->leave_days)->first(fn ($day) => $day['date'] === $date);
            $shiftHours = (float) ($this->employee?->shift?->duration_hours ?? 8);

            return $day ? LeaveDay::classify($day, $shiftHours) : null;
        }

        return $date >= $this->start_date->toDateString() && $date <= $this->end_date->toDateString()
            ? LeaveDay::FULL_DAY
            : null;
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function dayEntries()
    {
        return $this->hasMany(LeaveDay::class)->orderBy('date');
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }
}
