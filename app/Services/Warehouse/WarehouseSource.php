<?php

namespace App\Services\Warehouse;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class WarehouseSource
{
    protected function query(int $organizationId, string $dataset): Builder
    {
        $tables = [
            'organization' => 'organizations', 'departments' => 'departments', 'locations' => 'work_locations',
            'shifts' => 'shifts', 'employees' => 'employees', 'rosters' => 'employee_shifts',
            'assignments' => 'employee_assignments', 'punches' => 'warehouse_raw_punches',
            'timesheets' => 'attendances', 'leaves' => 'leaves', 'leave_days' => 'leave_days',
            'exceptions' => 'attendances',
        ];
        app(WarehouseSchema::class)->table($dataset);
        $query = DB::table($tables[$dataset].' as s');
        if ($dataset === 'organization') {
            return $query->where('s.id', $organizationId);
        }
        if (in_array($dataset, ['departments', 'locations', 'shifts', 'employees'], true)) {
            $query->where('s.organization_id', $organizationId);
            if ($dataset === 'employees') {
                $query->whereNull('s.deleted_at')->where('s.is_system_user', false);
            }

            return $query;
        }
        if ($dataset === 'leave_days') {
            $query->join('leaves as l', 'l.id', '=', 's.leave_id')
                ->where('l.organization_id', $organizationId)->where('l.status', '<>', 'cancelled');
            $employeeColumn = 'l.employee_id';
        } elseif ($dataset === 'punches') {
            $query->join('employees as e', 'e.id', '=', 's.employee_id')->where('s.organization_id', $organizationId);
            $employeeColumn = null;
        } else {
            $employeeColumn = 's.employee_id';
        }
        if ($employeeColumn !== null) {
            $query->join('employees as e', 'e.id', '=', $employeeColumn);
        }
        $query->where('e.organization_id', $organizationId)->whereNull('e.deleted_at')->where('e.is_system_user', false);
        if ($dataset === 'leaves') {
            $query->where('s.organization_id', $organizationId)->where('s.status', '<>', 'cancelled');
        }
        if ($dataset === 'rosters') {
            $query->join('shifts as sh', 'sh.id', '=', 's.shift_id')->where('sh.organization_id', $organizationId);
        }
        if ($dataset === 'assignments') {
            $query->join('work_locations as w', 'w.id', '=', 's.work_location_id')->where('w.organization_id', $organizationId);
        }
        if ($dataset === 'exceptions') {
            $query->where(function (Builder $conditions) {
                $conditions->where('s.is_late_checkin', true)->orWhere('s.is_early_checkout', true)
                    ->orWhere(function (Builder $missing) {
                        $missing->whereIn('s.status', ['clocked_in', 'clocked_out', 'unchecked_in', 'absent'])
                            ->where(function (Builder $punch) {
                                $punch->whereNull('s.check_in_time')->orWhereNull('s.check_out_time');
                            });
                    });
            });
        }

        return $query;
    }

    public function upperId(int $organizationId, string $dataset): int
    {
        return (int) ($this->query($organizationId, $dataset)->orderByDesc('s.id')->value('s.id') ?? 0);
    }

    public function find(int $organizationId, string $dataset, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->read($organizationId, $dataset, max(0, min($ids) - 1), max($ids), count($ids), $ids);
    }

    public function read(int $organizationId, string $dataset, int $after, int $upper, int $limit, ?array $ids = null): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new WarehouseCheckFailed('Warehouse batches must contain between 1 and 500 records.');
        }
        $columns = ['s.id as source_id', 's.updated_at as source_updated_at'];
        foreach (WarehouseSchema::TABLES[$dataset] as $column => $type) {
            if ($dataset === 'exceptions' && in_array($column, ['missed_checkin', 'missed_checkout'], true)) {
                continue;
            }
            $columns[] = $dataset === 'punches' && $column === 'employee_id' ? 'e.id as employee_id' : 's.'.$column;
        }
        if ($dataset === 'exceptions') {
            $columns = array_merge($columns, ['s.status', 's.check_in_time', 's.check_out_time']);
        }
        $query = $this->query($organizationId, $dataset)->where('s.id', '>', $after)->where('s.id', '<=', $upper);
        if ($ids !== null) {
            $query->whereIn('s.id', $ids);
        }
        $rows = $query->orderBy('s.id')->limit($limit)->get($columns);

        return $rows->map(function ($record) use ($organizationId, $dataset) {
            $row = (array) $record;
            if ($dataset === 'exceptions') {
                $expected = in_array($row['status'], ['clocked_in', 'clocked_out', 'unchecked_in', 'absent'], true);
                $row['missed_checkin'] = (int) ($expected && $row['check_in_time'] === null);
                $row['missed_checkout'] = (int) ($expected && $row['check_out_time'] === null);
                unset($row['status'], $row['check_in_time'], $row['check_out_time']);
            }
            $normalized = ['organization_id' => $organizationId, 'source_id' => (int) $row['source_id']];
            foreach (WarehouseSchema::TABLES[$dataset] + ['source_updated_at' => 'datetime'] as $column => $type) {
                $value = $row[$column];
                $normalized[$column] = $value === null ? null : match ($type) {
                    'id', 'integer', 'boolean' => (int) $value,
                    'decimal' => number_format((float) $value, 2, '.', ''),
                    'coordinate' => number_format((float) $value, 7, '.', ''),
                    default => (string) $value,
                };
            }
            $normalized['payload_hash'] = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
            $normalized['synced_at'] = now()->format('Y-m-d H:i:s');

            return $normalized;
        })->all();
    }
}
