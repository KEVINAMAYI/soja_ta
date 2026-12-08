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
        'timesheets' => 'Approved Timesheets',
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
        ];
    }

    public function preflightRuns(): HasMany
    {
        return $this->hasMany(WarehousePreflightRun::class);
    }

    public static function allowsMysqlMock(): bool
    {
        return app()->environment(['local', 'development', 'testing'])
            && config('warehouse.allow_mysql_mock') === true;
    }
}
