<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const STATUSES = [
        'clocked_in',
        'clocked_out',
        'unchecked_in',
        'absent',
        'on_leave',
        'off_shift',
        'sick_off',
        'on_break',
        'not_scheduled',
        'on_trip',
        'with_parent',
        'signed_out',
        'boarding_in',
        'half_day_leave',
    ];

    public function up(): void
    {
        DB::statement(
            "ALTER TABLE attendances MODIFY COLUMN status ENUM('".implode("','", self::STATUSES)."') NOT NULL DEFAULT 'absent'"
        );
    }

    public function down(): void
    {
        DB::statement("UPDATE attendances SET status = 'absent' WHERE status = 'half_day_leave'");

        $statuses = array_diff(self::STATUSES, ['half_day_leave']);
        DB::statement(
            "ALTER TABLE attendances MODIFY COLUMN status ENUM('".implode("','", $statuses)."') NOT NULL DEFAULT 'absent'"
        );
    }
};
