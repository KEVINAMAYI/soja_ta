<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseSyncBatch extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'context' => 'array',
            'available_at' => 'datetime',
            'cursor_from' => 'integer',
            'cursor_to' => 'integer',
            'stage_index' => 'integer',
            'attempts' => 'integer',
            'retry_count' => 'integer',
        ];
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(WarehouseSyncAttempt::class);
    }
}
