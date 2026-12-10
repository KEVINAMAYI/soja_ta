<?php

namespace App\Console\Commands;

use App\Models\WarehouseConnection;
use App\Services\Warehouse\WarehouseCheckFailed;
use App\Services\Warehouse\WarehouseSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ScheduleWarehouseSync extends Command
{
    protected $signature = 'warehouse:sync';

    protected $description = 'Start nightly warehouse syncs only for activated, historically complete integrations';

    public function handle(WarehouseSync $sync): int
    {
        $date = now('Africa/Nairobi')->toDateString();
        $failures = 0;
        foreach (WarehouseConnection::where('enabled', true)->whereNotNull('historical_completed_at')
            ->whereColumn('historical_configuration_version', 'configuration_version')->lazyById(100) as $connection) {
            if ($connection->syncRuns()->where('scheduled_for', $date)->exists()) {
                continue;
            }
            try {
                $sync->start($connection->id, 'daily', scheduledFor: $date);
            } catch (WarehouseCheckFailed $exception) {
                $failures++;
                Log::warning('Warehouse nightly start blocked', [
                    'organization_id' => $connection->organization_id, 'reason' => $exception->getMessage(),
                ]);
                $this->warn('Organisation #'.$connection->organization_id.': '.$exception->getMessage());
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
