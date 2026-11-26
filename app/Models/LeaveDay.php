<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveDay extends Model
{
    public const FULL_DAY = 'full_day';

    public const HALF_DAY = 'half_day';

    protected $fillable = [
        'leave_id',
        'date',
        'hours',
        'day_part',
        'is_holiday',
    ];

    protected $casts = [
        'date' => 'date',
        'hours' => 'decimal:2',
        'is_holiday' => 'boolean',
    ];

    public static function classify(array $day, float $shiftHours): ?string
    {
        if ($day['is_holiday'] ?? false) {
            return null;
        }

        $hours = (float) ($day['hours'] ?? 0);
        $dayPart = $day['day_part'] ?? null;

        if ($dayPart === 'FULL_DAY' || ($shiftHours > 0 && $hours >= $shiftHours)) {
            return self::FULL_DAY;
        }

        if ((is_string($dayPart) && str_starts_with($dayPart, 'HALF_DAY')) || $hours > 0) {
            return self::HALF_DAY;
        }

        return null;
    }

    public function leave()
    {
        return $this->belongsTo(Leave::class);
    }
}
