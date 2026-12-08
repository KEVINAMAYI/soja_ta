<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WarehousePreflightRun extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'checks' => 'array',
            'is_mock' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
