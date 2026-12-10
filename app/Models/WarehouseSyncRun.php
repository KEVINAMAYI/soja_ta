<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseSyncRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'stages' => 'array',
            'progress' => 'array',
            'summary' => 'array',
            'batch_size' => 'integer',
            'stage_index' => 'integer',
            'replaying' => 'boolean',
            'is_mock' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'report_available_at' => 'datetime',
            'report_recipients' => 'array',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(WarehouseConnection::class, 'warehouse_connection_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(WarehouseSyncBatch::class);
    }
}
