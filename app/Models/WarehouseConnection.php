<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseConnection extends Model
{
    public const DATASETS = [
        'employees' => 'Employees',
        'organisation' => 'Departments, Locations & Sites',
        'shifts' => 'Shifts & Rosters',
        'punches' => 'Clock Punches',
        'timesheets' => 'Timesheets (as recorded)',
        'leaves' => 'Leave Records',
        'exceptions' => 'Exceptions',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'port' => 'integer',
            'source_ips' => 'array',
            'vpn_confirmed' => 'boolean',
            'settings' => 'array',
            'enabled' => 'boolean',
            'historical_completed_at' => 'datetime',
        ];
    }

    public function preflightRuns(): HasMany
    {
        return $this->hasMany(WarehousePreflightRun::class);
    }

    public function syncRuns(): HasMany
    {
        return $this->hasMany(WarehouseSyncRun::class);
    }

    public function historicalComplete(): bool
    {
        return $this->historical_completed_at !== null
            && $this->historical_configuration_version === $this->configuration_version;
    }

    public function trustsServerCertificate(): bool
    {
        return ($this->settings['trust_server_certificate'] ?? false) === true;
    }

    public static function allowsMysqlMock(): bool
    {
        return app()->environment(['local', 'development', 'testing'])
            && config('warehouse.allow_mysql_mock') === true;
    }
}
