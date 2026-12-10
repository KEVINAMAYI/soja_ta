<?php

namespace App\Console\Commands;

use App\Models\WarehouseConnection;
use App\Services\Warehouse\WarehouseReports;
use App\Services\Warehouse\WarehouseSync;
use Illuminate\Console\Command;

class ProcessWarehouseSync extends Command
{
    protected $signature = 'warehouse:process {--batches=100 : Maximum batch/state transitions during this invocation}';

    protected $description = 'Process acknowledged warehouse batches and pending summary PDF emails';

    public function handle(WarehouseSync $sync, WarehouseReports $reports): int
    {
        $limit = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('--batches must be between 1 and 1000.');

            return self::INVALID;
        }
        $deadline = microtime(true) + 45;
        $processed = 0;
        do {
            $progress = false;
            foreach (WarehouseConnection::whereHas('syncRuns', fn ($query) => $query->where('status', 'running'))->lazyById(100) as $connection) {
                if ($sync->tick($connection->id)) {
                    $progress = true;
                    $processed++;
                }
                if ($processed >= $limit || microtime(true) >= $deadline) {
                    break;
                }
            }
        } while ($progress && $processed < $limit && microtime(true) < $deadline);
        $reports->sendPending();
        $this->info("Processed {$processed} warehouse batch/state transitions.");

        return self::SUCCESS;
    }
}
