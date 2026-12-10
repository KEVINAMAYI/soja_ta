<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;
use InvalidArgumentException;

class WarehouseSchema
{
    // Relationships are logical: deferred retries may temporarily leave a parent absent.
    public const TABLES = [
        'organization' => ['name' => 'string', 'address' => 'string', 'email' => 'string', 'phone_number' => 'string'],
        'departments' => ['name' => 'string', 'description' => 'text', 'unit_id' => 'id', 'default_shift_id' => 'id'],
        'locations' => ['name' => 'string', 'type' => 'string', 'address' => 'string', 'active' => 'boolean', 'latitude' => 'coordinate', 'longitude' => 'coordinate'],
        'shifts' => ['name' => 'string', 'start_time' => 'time', 'end_time' => 'time', 'duration_hours' => 'decimal', 'pattern_type' => 'string', 'pattern_days' => 'text', 'status' => 'string'],
        'employees' => ['name' => 'string', 'email' => 'string', 'phone' => 'string', 'department_id' => 'id', 'shift_id' => 'id', 'zkbio_pin' => 'string', 'active' => 'boolean'],
        'rosters' => ['employee_id' => 'id', 'shift_id' => 'id', 'is_primary' => 'boolean'],
        'assignments' => ['employee_id' => 'id', 'work_location_id' => 'id', 'start_date' => 'date', 'end_date' => 'date', 'is_current' => 'boolean'],
        'punches' => ['employee_id' => 'id', 'vendor_log_id' => 'string', 'device_sn' => 'string', 'pin' => 'string', 'event_time' => 'datetime', 'event_no' => 'integer', 'direction' => 'string', 'vendor_state' => 'text'],
        'timesheets' => ['employee_id' => 'id', 'date' => 'date', 'shift_id' => 'id', 'work_location_id' => 'id', 'check_in_time' => 'datetime', 'check_out_time' => 'datetime', 'worked_hours' => 'decimal', 'overtime_hours' => 'decimal', 'ot1_hours' => 'decimal', 'ot2_hours' => 'decimal', 'status' => 'string'],
        'leaves' => ['employee_id' => 'id', 'department_id' => 'id', 'leave_type' => 'string', 'status' => 'string', 'start_date' => 'date', 'end_date' => 'date', 'num_of_days' => 'decimal'],
        'leave_days' => ['leave_id' => 'id', 'date' => 'date', 'hours' => 'decimal', 'day_part' => 'string', 'is_holiday' => 'boolean'],
        'exceptions' => ['employee_id' => 'id', 'date' => 'date', 'is_late_checkin' => 'boolean', 'minutes_late' => 'integer', 'is_early_checkout' => 'boolean', 'minutes_early' => 'integer', 'missed_checkin' => 'boolean', 'missed_checkout' => 'boolean'],
    ];

    public function stages(WarehouseConnection $connection): array
    {
        $selected = $connection->settings['datasets'];
        $stages = ['organization', 'departments', 'locations', 'shifts', 'employees', 'rosters', 'assignments'];
        foreach (['punches', 'timesheets', 'leaves', 'exceptions'] as $dataset) {
            if (in_array($dataset, $selected, true)) {
                if ($dataset === 'punches') {
                    $stages[] = 'raw_import';
                }
                $stages[] = $dataset;
                if ($dataset === 'leaves') {
                    $stages[] = 'leave_days';
                }
            }
        }

        return $stages;
    }

    public function table(string $dataset): string
    {
        if (! isset(self::TABLES[$dataset])) {
            throw new InvalidArgumentException('Unknown warehouse dataset.');
        }

        return 'dw_'.$dataset;
    }

    public function columns(string $dataset): array
    {
        $this->table($dataset);

        return ['organization_id' => 'id', 'source_id' => 'id']
            + self::TABLES[$dataset]
            + ['source_updated_at' => 'datetime', 'payload_hash' => 'hash', 'synced_at' => 'datetime'];
    }

    public function targetTables(): array
    {
        return array_merge(['dw_connection_probe'], array_map(fn ($key) => $this->table($key), array_keys(self::TABLES)));
    }

    public function dictionary(): string
    {
        $text = "SOJA-TA SQL Server warehouse data dictionary\n\n";
        $text .= "Every table has organization_id (BIGINT), source_id (BIGINT), source_updated_at (DATETIME2, nullable), payload_hash (CHAR(64)) and synced_at (DATETIME2, last actual write rather than unchanged verification).\n";
        $text .= "Primary key: (organization_id, source_id). IDs preserve primary-source identity; retries update rather than duplicate rows.\n";
        $text .= "All business fields are nullable. Logical relationships use organization_id plus the referenced source ID. There are deliberately no physical foreign keys, so a failed parent batch does not prevent subsequent independent batches.\n";
        $text .= "Timestamps without an offset are Africa/Nairobi (EAT); date and time fields retain source business dates/times. Decimal hours use DECIMAL(12,2); coordinates use DECIMAL(10,7).\n\n";
        $text .= "Type key: id=BIGINT; string=NVARCHAR(255); text=NVARCHAR(MAX); time=VARCHAR(8); datetime=DATETIME2; date=DATE; decimal=DECIMAL(12,2); coordinate=DECIMAL(10,7); boolean=BIT; integer=INT.\n\n";
        foreach (self::TABLES as $dataset => $columns) {
            $text .= $this->table($dataset)."\n";
            foreach ($columns as $name => $type) {
                $text .= "  {$name}: {$type}\n";
            }
            $text .= "\n";
        }
        $text .= "Source mapping:\n";
        $text .= "- organization: this organisation's minimal name, address and contacts only. No configuration secrets or biometrics are exported.\n";
        $text .= "- departments: source department IDs; unit_id is a source hierarchy reference, not a separately delivered units dimension.\n";
        $text .= "- locations: work_locations; branches/client/remote/adhoc locations represent available sites. Assignments link employees to these locations.\n";
        $text .= "- shifts: recurring shift times and pattern_days as source JSON; rosters: employee_shifts, not a fabricated dated roster.\n";
        $text .= "- punches: durable captured ZKTeko responses; vendor_log_id plus device_sn identifies the vendor event. source_id is the local raw-store ID. Captured employee identity is not reassigned when the same PIN is reused. direction stays NULL unless explicitly provided; vendor_state preserves supplied inOutState/attState/verifyMode without guessing semantics.\n";
        $text .= "- timesheets: individual source attendance rows, as recorded, with no approval claim or approval filter. Null punches and all attendance statuses are preserved.\n";
        $text .= "- leaves: source records in every status except cancelled. leave_days supplies fractional/holiday day detail. Leave reasons and emergency contacts are not exported.\n";
        $text .= "- exceptions: one row per exceptional attendance ID; late/early flags come from source; missed punches apply to clocked_in/clocked_out/unchecked_in/absent statuses, not leave/off-shift records.\n\n";
        $text .= "Reconciliation:\nDaily runs sweep all eligible source IDs using keyset cursors to detect older edits and hard deletions, without full-data counts or offset pagination. Target hashes suppress unchanged writes. Removals run in reverse feed order only after all source/export batches succeed; only records previously managed by this integration are removed.\n";
        $text .= "Deleted employees (including soft-deleted/system users) and their dependent exported rows are excluded. Deactivation alone is an active=false update, not deletion. Unselected optional datasets are not purged automatically.\n";
        $text .= "Raw capture reads all history available from configured ZKTeko devices with fixed run end time and vendor pageNo/pageSize. Device retention/absence is not a deletion signal: captured raw history is retained. Source employee deletion removes its managed target punches on the next successful reconciliation. Missing upstream raw-event deletion APIs cannot provide tombstones.\n";
        $text .= "Reports use persisted acknowledgements and retry logs. Counts are not independently measured whole-table source/target totals. An interrupted commit replay may count an already-applied write as unchanged.\n";

        return $text;
    }

    public function sampleQueries(int $organizationId): string
    {
        return <<<SQL
DECLARE @organization_id BIGINT = {$organizationId};

-- Employee directory with departments.
SELECT e.source_id, e.name, d.name AS department
FROM [soja_ta].[dw_employees] e
LEFT JOIN [soja_ta].[dw_departments] d
  ON d.organization_id = e.organization_id
 AND d.source_id = e.department_id
WHERE e.organization_id = @organization_id;

-- Late arrival, early leave and missed punches.
SELECT employee_id, [date], minutes_late, minutes_early,
       missed_checkin, missed_checkout
FROM [soja_ta].[dw_exceptions]
WHERE organization_id = @organization_id
ORDER BY [date] DESC;

-- Recorded daily hours, not approval-certified.
SELECT employee_id, [date], worked_hours, overtime_hours,
       ot1_hours, ot2_hours, [status]
FROM [soja_ta].[dw_timesheets]
WHERE organization_id = @organization_id
  AND [date] >= DATEADD(day, -7, CAST(GETDATE() AS date));
SQL;
    }

    public function ddl(WarehouseConnection $connection): string
    {
        $mysql = $connection->driver === 'mysql_mock';
        $types = $mysql ? [
            'id' => 'BIGINT', 'string' => 'VARCHAR(255)', 'text' => 'LONGTEXT', 'time' => 'VARCHAR(8)',
            'datetime' => 'DATETIME', 'date' => 'DATE', 'decimal' => 'DECIMAL(12,2)',
            'coordinate' => 'DECIMAL(10,7)', 'boolean' => 'TINYINT', 'integer' => 'INT', 'hash' => 'CHAR(64)',
        ] : [
            'id' => 'BIGINT', 'string' => 'NVARCHAR(255)', 'text' => 'NVARCHAR(MAX)', 'time' => 'VARCHAR(8)',
            'datetime' => 'DATETIME2', 'date' => 'DATE', 'decimal' => 'DECIMAL(12,2)',
            'coordinate' => 'DECIMAL(10,7)', 'boolean' => 'BIT', 'integer' => 'INT', 'hash' => 'CHAR(64)',
        ];
        $sql = [];
        foreach (self::TABLES as $dataset => $fields) {
            $table = $this->table($dataset);
            $qualified = $mysql ? "`{$connection->database}`.`{$table}`" : "[{$connection->schema_name}].[{$table}]";
            $columns = [];
            foreach ($this->columns($dataset) as $column => $type) {
                $quoted = $mysql ? "`{$column}`" : "[{$column}]";
                $required = in_array($column, ['organization_id', 'source_id', 'payload_hash', 'synced_at'], true);
                $columns[] = '    '.$quoted.' '.$types[$type].($required ? ' NOT NULL' : ' NULL');
            }
            $columns[] = '    PRIMARY KEY (organization_id, source_id)';
            $definition = implode(",\n", $columns);
            $sql[] = $mysql
                ? "CREATE TABLE IF NOT EXISTS {$qualified} (\n{$definition}\n) ENGINE=InnoDB;"
                : "IF OBJECT_ID(N'{$qualified}', N'U') IS NULL\n    CREATE TABLE {$qualified} (\n{$definition}\n);\nGO";
            $sql[] = $mysql
                ? "GRANT SELECT, INSERT, UPDATE, DELETE ON {$qualified} TO '{$connection->username}'@'127.0.0.1';"
                : "GRANT SELECT, INSERT, UPDATE, DELETE, VIEW DEFINITION ON OBJECT::{$qualified} TO [{$connection->username}];\nGO";
        }

        return implode("\n", $sql);
    }
}
