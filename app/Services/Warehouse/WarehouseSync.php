<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;
use App\Models\WarehouseSyncBatch;
use App\Models\WarehouseSyncRun;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use PDOException;

class WarehouseSync
{
    public function __construct(
        protected WarehouseSchema $schema,
        protected WarehouseSource $source,
        protected WarehouseWriter $writer,
    ) {}

    public function start(int $connectionId, string $kind, ?int $userId = null, ?string $scheduledFor = null): WarehouseSyncRun
    {
        return $this->locked($connectionId, function (WarehouseConnection $connection) use ($kind, $userId, $scheduledFor) {
            $this->assertReady($connection);
            if (! in_array($kind, ['historical', 'daily'], true)) {
                throw new WarehouseCheckFailed('Unknown warehouse run type.');
            }
            if ($connection->syncRuns()->where('status', 'running')->exists()) {
                throw new WarehouseCheckFailed('A warehouse run is already active. Batches are processed serially.');
            }
            if ($kind === 'daily' && ! $connection->historicalComplete()) {
                throw new WarehouseCheckFailed('Complete every historical batch before starting daily or manual sync.');
            }
            if ($scheduledFor !== null && (! $connection->enabled || $kind !== 'daily')) {
                throw new WarehouseCheckFailed('Scheduled synchronisation is not activated.');
            }
            if ($kind === 'historical' && $connection->syncRuns()->where('configuration_version', $connection->configuration_version)
                ->whereIn('status', ['partial', 'succeeded'])->exists()) {
                throw new WarehouseCheckFailed('This configuration already has a historical load. Retry its failed batches instead.');
            }
            $stages = $this->schema->stages($connection);
            $cleanup = array_map(fn ($stage) => 'delete:'.$stage, array_reverse($stages));
            $reportRecipients = $this->reportRecipients($connection);

            return $connection->syncRuns()->create([
                'created_by' => $userId, 'configuration_version' => $connection->configuration_version,
                'kind' => $kind, 'is_mock' => $connection->driver === 'mysql_mock',
                'batch_size' => (int) ($connection->settings['batch_size'] ?? 100),
                'stages' => array_merge($stages, $cleanup), 'progress' => [], 'summary' => [],
                'scheduled_for' => $scheduledFor, 'report_email' => $reportRecipients[0],
                'report_recipients' => $reportRecipients,
                'started_at' => now(),
            ]);
        });
    }

    public function activate(int $connectionId, bool $enabled): void
    {
        $this->locked($connectionId, function (WarehouseConnection $connection) use ($enabled) {
            if ($enabled) {
                $this->assertReady($connection);
                if (! $connection->historicalComplete()) {
                    throw new WarehouseCheckFailed('Historical loading must be complete before activating daily sync.');
                }
            }
            $connection->update(['enabled' => $enabled]);
        });
    }

    public function retry(int $connectionId, int $runId): void
    {
        $this->locked($connectionId, function (WarehouseConnection $connection) use ($runId) {
            $this->assertReady($connection);
            $run = $connection->syncRuns()->whereKey($runId)->first();
            if (! $run || $run->status !== 'partial' || $run->configuration_version !== $connection->configuration_version
                || $connection->syncRuns()->where('id', '>', $runId)->exists()) {
                throw new WarehouseCheckFailed('Only the latest partial run for the current configuration can be retried.');
            }
            if ($connection->syncRuns()->where('status', 'running')->exists()) {
                throw new WarehouseCheckFailed('Wait for the active warehouse run before retrying.');
            }
            DB::transaction(function () use ($run) {
                $this->upgradeLegacyRun($run);
                $run->batches()->where('status', 'failed')->update([
                    'status' => 'pending', 'retry_count' => 0, 'available_at' => null,
                ]);
                $run->update([
                    'status' => 'running', 'replaying' => true, 'finished_at' => null,
                    'report_status' => 'waiting', 'report_attempts' => 0, 'report_error' => null,
                ]);
            });
        });
    }

    public function assertReady(WarehouseConnection $connection): void
    {
        app(WarehouseTarget::class)->assertAllowed($connection);
        $preflight = $connection->preflightRuns()->where('configuration_version', $connection->configuration_version)->latest('id')->first();
        if ($preflight?->status !== 'passed') {
            throw new WarehouseCheckFailed('Pass pre-flight tests for the saved configuration before loading or syncing data.');
        }
        $settings = $connection->settings;
        $settings['alert_emails'] = $this->reportRecipients($connection);
        $validator = Validator::make($settings, [
            'batch_size' => ['sometimes', 'integer', 'between:1,500'],
            'alert_emails' => ['required', 'array', 'min:1', 'max:20'],
            'alert_emails.*' => ['required', 'email:rfc', 'max:254', 'distinct'],
        ]);
        if ($validator->fails()) {
            throw new WarehouseCheckFailed('Set one or more valid Alert email addresses and a batch size between 1 and 500, save, then re-run pre-flight tests.');
        }
    }

    protected function reportRecipients(WarehouseConnection $connection): array
    {
        $recipients = $connection->settings['alert_emails'] ?? [];
        if ($recipients === [] && ! empty($connection->settings['alert_email'])) {
            $recipients = [$connection->settings['alert_email']];
        }

        return array_values(array_unique($recipients));
    }

    public function tick(int $connectionId): bool
    {
        $lock = Cache::lock('warehouse-setup:'.$this->organizationId($connectionId), 180);
        if (! $lock->get()) {
            return false;
        }
        try {
            $connection = WarehouseConnection::findOrFail($connectionId);
            $run = $connection->syncRuns()->where('status', 'running')->oldest('id')->first();
            if (! $run) {
                return false;
            }
            if ($run->configuration_version !== $connection->configuration_version) {
                throw new WarehouseCheckFailed('An active run has an obsolete configuration. Operator intervention is required.');
            }
            $this->upgradeLegacyRun($run);
            $batch = $run->batches()->whereIn('status', ['pending', 'retry', 'running'])
                ->orderBy('stage_index')->orderBy('id')->first();
            if ($batch?->status === 'running') {
                $this->fail($connection, $run, $batch, new WarehouseCheckFailed(
                    'The worker ended before recording a local acknowledgement. The batch will be replayed idempotently.'
                ));

                return true;
            }
            if ($batch && $batch->available_at?->isFuture()) {
                return false;
            }
            if (! $batch) {
                $batch = $this->prepare($connection, $run);
                if (! $batch) {
                    return true;
                }
            }
            $this->execute($connection, $run, $batch);

            return true;
        } finally {
            $lock->release();
        }
    }

    protected function upgradeLegacyRun(WarehouseSyncRun $run): void
    {
        $stages = $run->stages;
        $legacy = array_search('raw_import', $stages, true);
        if ($legacy === false) {
            return;
        }
        DB::transaction(function () use ($run, $stages, $legacy) {
            $affected = $run->batches()->whereIn('status', ['pending', 'retry', 'running', 'failed'])
                ->where(fn ($query) => $query->whereIn('dataset', ['raw_import', 'punches'])->orWhere('operation', 'delete'));
            $ids = $affected->pluck('id');
            DB::table('warehouse_sync_attempts')->whereIn('warehouse_sync_batch_id', $ids)->where('status', 'running')
                ->update(['status' => 'failed', 'failure_reason' => 'Superseded by attendance-based punch export.', 'finished_at' => now()]);
            $affected->update(['status' => 'skipped', 'available_at' => null, 'payload' => null]);
            $stages[$legacy] = 'legacy_skipped';
            $punchStage = array_search('punches', $stages, true);
            $progress = $run->progress;
            $summary = $run->summary;
            unset($progress['punches'], $summary['punches']);
            foreach (array_keys($progress) as $stage) {
                if (str_starts_with($stage, 'delete:')) {
                    unset($progress[$stage]);
                }
            }
            DB::table('warehouse_sync_records')->where('warehouse_connection_id', $run->warehouse_connection_id)
                ->where('dataset', 'punches')->where('last_seen_run_id', $run->id)
                ->update(['last_seen_run_id' => 0]);
            $run->update([
                'stages' => $stages, 'progress' => $progress, 'summary' => $summary,
                'stage_index' => $punchStage === false ? $run->stage_index : min($run->stage_index, $punchStage),
            ]);
        });
    }

    protected function prepare(WarehouseConnection $connection, WarehouseSyncRun $run): ?WarehouseSyncBatch
    {
        if ($run->replaying) {
            if ($run->batches()->where('status', 'failed')->exists()) {
                $this->finish($connection, $run, false);

                return null;
            }
            // A recovered device page may have added or corrected raw records below the old cursor.
            $punchStage = array_search('punches', $run->stages, true);
            $progress = $run->progress;
            $summary = $run->summary;
            if ($punchStage !== false) {
                unset($progress['punches'], $summary['punches']);
            }
            $firstCleanup = array_search(true, array_map(fn ($stage) => str_starts_with($stage, 'delete:'), $run->stages), true);
            $run->update([
                'replaying' => false, 'stage_index' => $punchStage === false ? $firstCleanup : $punchStage,
                'progress' => $progress, 'summary' => $summary,
            ]);
        }
        if ($run->stage_index >= count($run->stages)) {
            $this->finish($connection, $run, ! $run->batches()->where('status', 'failed')->exists());

            return null;
        }
        $stage = $run->stages[$run->stage_index];
        if (str_starts_with($stage, 'delete:') && $run->batches()->where('status', 'failed')->exists()) {
            $this->finish($connection, $run, false);

            return null;
        }
        if ($stage === 'legacy_skipped') {
            $run->increment('stage_index');

            return null;
        }
        $deleting = str_starts_with($stage, 'delete:');
        $dataset = $deleting ? substr($stage, 7) : $stage;
        $progress = $run->progress[$stage] ?? ['cursor' => 0];

        return $run->batches()->create([
            'stage_index' => $run->stage_index, 'dataset' => $dataset,
            'operation' => $deleting ? 'delete' : 'export', 'cursor_from' => $progress['cursor'],
            'context' => ['upper_id' => $progress['upper_id'] ?? null],
        ]);
    }

    protected function execute(WarehouseConnection $connection, WarehouseSyncRun $run, WarehouseSyncBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $batch->update(['status' => 'running', 'attempts' => $batch->attempts + 1]);
            $batch->attempts()->create([
                'attempt_number' => $batch->attempts, 'status' => 'running', 'started_at' => now(),
            ]);
        });
        try {
            $result = [];
            $rows = [];
            $restored = [];
            if (! in_array($batch->operation, ['export', 'delete'], true)) {
                throw new WarehouseCheckFailed('Unsupported warehouse batch operation.');
            } else {
                $rows = $batch->payload;
                if ($rows === null) {
                    $context = $batch->context;
                    if ($batch->operation === 'export') {
                        $context['upper_id'] ??= $this->source->upperId($connection->organization_id, $batch->dataset);
                        $batch->update(['context' => $context]);
                        $rows = $this->source->read($connection->organization_id, $batch->dataset,
                            $batch->cursor_from, $context['upper_id'], $run->batch_size);
                        $context['source_ids'] = array_column($rows, 'source_id');
                        $cursor = $rows === [] ? $context['upper_id'] : (int) end($rows)['source_id'];
                        $context['exhausted'] = count($rows) < $run->batch_size || $cursor >= $context['upper_id'];
                    } else {
                        $records = DB::table('warehouse_sync_records')->where('warehouse_connection_id', $connection->id)
                            ->where('dataset', $batch->dataset)->where('last_seen_run_id', '<>', $run->id)
                            ->where('source_id', '>', $batch->cursor_from)->orderBy('source_id')->limit($run->batch_size)->pluck('source_id');
                        $rows = $records->map(fn ($id) => (int) $id)->all();
                        $cursor = $rows === [] ? $batch->cursor_from : end($rows);
                        $context['exhausted'] = count($rows) < $run->batch_size;
                    }
                    $batch->update(['payload' => $rows, 'cursor_to' => $cursor, 'row_count' => count($rows), 'context' => $context]);
                } elseif ($batch->operation === 'export' && $batch->attempts > 1) {
                    $rows = $this->source->find($connection->organization_id, $batch->dataset,
                        $batch->context['source_ids'] ?? array_column($rows, 'source_id'));
                    $batch->update(['payload' => $rows, 'row_count' => count($rows)]);
                }
                if ($batch->operation === 'export') {
                    $result = $this->writer->upload($connection, $batch->dataset, $rows);
                } else {
                    // Recheck removal candidates: a source record may have been restored since the sweep.
                    $restored = $this->source->find($connection->organization_id, $batch->dataset, $rows);
                    $rows = array_values(array_diff($rows, array_column($restored, 'source_id')));
                    $result = $restored === [] ? [] : $this->writer->upload($connection, $batch->dataset, $restored);
                    foreach ($this->writer->delete($connection, $batch->dataset, $rows) as $counter => $value) {
                        $result[$counter] = ($result[$counter] ?? 0) + $value;
                    }
                }
            }
            DB::transaction(function () use ($connection, $run, $batch, $rows, $restored, $result) {
                $seen = $batch->operation === 'export' ? $rows : $restored;
                if ($seen !== []) {
                    DB::table('warehouse_sync_records')->upsert(array_map(fn ($row) => [
                        'warehouse_connection_id' => $connection->id, 'dataset' => $batch->dataset,
                        'source_id' => $row['source_id'], 'last_seen_run_id' => $run->id,
                    ], $seen), ['warehouse_connection_id', 'dataset', 'source_id'], ['last_seen_run_id']);
                }
                if ($batch->operation === 'delete' && $rows !== []) {
                    DB::table('warehouse_sync_records')->where('warehouse_connection_id', $connection->id)
                        ->where('dataset', $batch->dataset)->whereIn('source_id', $rows)->delete();
                }
                if ($batch->operation === 'export' && $run->replaying
                    && ($batch->context['continue_on_replay'] ?? false) && ! $batch->context['exhausted']) {
                    $run->batches()->create([
                        'stage_index' => $batch->stage_index, 'dataset' => $batch->dataset, 'operation' => 'export',
                        'cursor_from' => $batch->cursor_to,
                        'context' => ['upper_id' => $batch->context['upper_id'], 'continue_on_replay' => true],
                    ]);
                }
                $summary = $run->summary;
                foreach (['acknowledged', 'written', 'unchanged', 'deleted', 'raw_imported', 'raw_unmapped'] as $counter) {
                    $summary[$batch->dataset][$counter] = ($summary[$batch->dataset][$counter] ?? 0) + ($result[$counter] ?? 0);
                }
                $run->summary = $summary;
                $this->advance($run, $batch);
                $run->save();
                $batch->attempts()->where('status', 'running')->update(['status' => 'succeeded', 'finished_at' => now()]);
                $batch->update(['status' => 'succeeded', 'payload' => null, 'available_at' => null, 'last_error' => null]);
            });
        } catch (WarehouseCheckFailed|PDOException|ConnectionException|DecryptException $exception) {
            $this->fail($connection, $run->fresh(), $batch->fresh(), $exception);
        }
    }

    protected function advance(WarehouseSyncRun $run, WarehouseSyncBatch $batch): void
    {
        if ($run->replaying || ! in_array($batch->operation, ['export', 'delete'], true)) {
            return;
        }
        $stage = $batch->operation === 'delete' ? 'delete:'.$batch->dataset : $batch->dataset;
        $progress = $run->progress;
        $progress[$stage] = ['cursor' => $batch->cursor_to, 'upper_id' => $batch->context['upper_id'] ?? null];
        $run->progress = $progress;
        if (($batch->context['exhausted'] ?? false) || ($batch->status === 'failed' && $batch->getRawOriginal('payload') === null)) {
            $run->stage_index++;
        }
    }

    protected function fail(WarehouseConnection $connection, WarehouseSyncRun $run, WarehouseSyncBatch $batch, \Throwable $exception): void
    {
        $reason = WarehouseFailure::reason($exception);
        $retry = $batch->retry_count < (int) ($connection->settings['retry_attempts'] ?? 3);
        DB::transaction(function () use ($connection, $run, $batch, $reason, $retry) {
            $context = $batch->context ?? [];
            if ($batch->operation === 'export' && $batch->getRawOriginal('payload') === null) {
                $context['continue_on_replay'] = true;
            }
            $batch->attempts()->where('status', 'running')->update([
                'status' => 'failed', 'failure_reason' => $reason, 'finished_at' => now(),
            ]);
            $batch->update([
                'status' => $retry ? 'retry' : 'failed', 'last_error' => $reason, 'context' => $context,
                'retry_count' => $batch->retry_count + ($retry ? 1 : 0),
                'available_at' => $retry ? now()->addMinutes((int) ($connection->settings['retry_wait_minutes'] ?? 15)) : null,
            ]);
            if (! $retry) {
                $this->advance($run, $batch);
                $run->save();
            }
        });
        Log::warning('Warehouse batch attempt failed', [
            'organization_id' => $connection->organization_id, 'run_id' => $run->id, 'batch_id' => $batch->id,
            'dataset' => $batch->dataset, 'attempt' => $batch->attempts,
            'reason' => $reason, 'exception_type' => $exception::class, 'will_retry' => $retry,
        ]);
    }

    protected function finish(WarehouseConnection $connection, WarehouseSyncRun $run, bool $success): void
    {
        DB::transaction(function () use ($connection, $run, $success) {
            $run->update([
                'status' => $success ? 'succeeded' : 'partial', 'finished_at' => now(),
                'report_status' => 'pending', 'report_available_at' => now(),
            ]);
            if ($success && $run->kind === 'historical') {
                $connection->update([
                    'historical_completed_at' => now(), 'historical_configuration_version' => $run->configuration_version,
                ]);
            }
        });
    }

    protected function organizationId(int $connectionId): int
    {
        return (int) WarehouseConnection::findOrFail($connectionId)->organization_id;
    }

    protected function locked(int $connectionId, callable $callback): mixed
    {
        $lock = Cache::lock('warehouse-setup:'.$this->organizationId($connectionId), 180);
        if (! $lock->get()) {
            throw new WarehouseCheckFailed('Another warehouse operation is in progress. Try again shortly.');
        }
        try {
            return $callback(WarehouseConnection::findOrFail($connectionId));
        } finally {
            $lock->release();
        }
    }
}
