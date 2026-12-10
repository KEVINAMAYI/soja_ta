<?php

use App\Models\WarehouseConnection;
use App\Services\Warehouse\WarehouseConfiguration;
use App\Services\Warehouse\WarehouseCheckFailed;
use App\Services\Warehouse\WarehouseDbaScript;
use App\Services\Warehouse\WarehousePreflight;
use App\Services\Warehouse\WarehouseSchema;
use App\Services\Warehouse\WarehouseSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Locked]
    public ?int $organizationId = null;

    public array $form = [];

    public bool $configurationSaved = false;

    #[Locked]
    public ?int $viewingRunId = null;

    public function mount(): void
    {
        $this->organizationId = $this->authorizedOrganization();
        $connection = auth()->user()->hasRole('super-admin')
            ? WarehouseConnection::where('organization_id', $this->organizationId)->first()
            : null;
        $this->form = app(WarehouseConfiguration::class)->form($connection);
    }

    protected function authorizedOrganization(bool $configure = false): int
    {
        $user = auth()->user();
        abort_unless($user?->hasAnyRole($configure ? ['super-admin'] : ['admin', 'super-admin']), 403);
        $organizationId = $user->employee?->organization_id;
        abort_unless($organizationId, 403, 'No organization found for this user.');
        abort_if($this->organizationId !== null && $this->organizationId !== (int) $organizationId, 403);

        return (int) $organizationId;
    }

    public function saveConfiguration(#[\SensitiveParameter] string $password = ''): void
    {
        $organizationId = $this->authorizedOrganization(true);
        $this->configurationSaved = false;
        $this->resetErrorBag();
        $lock = Cache::lock('warehouse-setup:'.$organizationId, 180);
        if (! $lock->get()) {
            $this->addError('operation', 'Another save or pre-flight check is in progress. Try again shortly.');

            return;
        }
        try {
            $service = app(WarehouseConfiguration::class);
            $connection = $service->save($organizationId, $this->form, $password);
            $this->form = $service->form($connection);
            $this->configurationSaved = true;
        } finally {
            $lock->release();
        }
    }

    public function runPreflight(): void
    {
        $organizationId = $this->authorizedOrganization(true);
        $this->configurationSaved = false;
        $this->resetErrorBag();
        $rateKey = 'warehouse-preflight:'.$organizationId;
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            throw ValidationException::withMessages(['operation' => 'Pre-flight checks are limited to five attempts per minute. Try again shortly.']);
        }
        $lock = Cache::lock('warehouse-setup:'.$organizationId, 180);
        if (! $lock->get()) {
            $this->addError('operation', 'Another save or pre-flight check is in progress. Try again shortly.');

            return;
        }
        try {
            $connection = WarehouseConnection::where('organization_id', $organizationId)->first();
            if (! $connection || $this->form != app(WarehouseConfiguration::class)->form($connection)) {
                throw ValidationException::withMessages(['operation' => 'Save the configuration and any pending changes before running pre-flight checks.']);
            }
            RateLimiter::hit($rateKey, 60);
            app(WarehousePreflight::class)->run($connection, (int) auth()->id());
        } finally {
            $lock->release();
        }
    }

    protected function syncOperation(bool $configure, callable $operation): void
    {
        $organizationId = $this->authorizedOrganization($configure);
        $this->resetErrorBag();
        $connection = WarehouseConnection::where('organization_id', $organizationId)->first();
        if (! $connection) {
            $this->addError('operation', 'Save and test a warehouse connection first.');

            return;
        }
        if ($configure && $this->form != app(WarehouseConfiguration::class)->form($connection)) {
            $this->addError('operation', 'Save pending configuration changes and re-run pre-flight before continuing.');

            return;
        }
        try {
            $operation($connection);
        } catch (WarehouseCheckFailed $exception) {
            $this->addError('operation', $exception->getMessage());
        }
    }

    public function startHistorical(): void
    {
        $this->syncOperation(true, function (WarehouseConnection $connection) {
            $run = app(WarehouseSync::class)->start($connection->id, 'historical', (int) auth()->id());
            $this->viewingRunId = $run->id;
        });
    }

    public function runSyncNow(): void
    {
        $this->syncOperation(false, function (WarehouseConnection $connection) {
            $run = app(WarehouseSync::class)->start($connection->id, 'daily', (int) auth()->id());
            $this->viewingRunId = $run->id;
        });
    }

    public function retryRun(int $runId): void
    {
        $this->syncOperation(false, function (WarehouseConnection $connection) use ($runId) {
            app(WarehouseSync::class)->retry($connection->id, $runId);
            $this->viewingRunId = $runId;
        });
    }

    public function setActivation(bool $enabled): void
    {
        $this->syncOperation(true, fn (WarehouseConnection $connection) => app(WarehouseSync::class)->activate($connection->id, $enabled));
    }

    public function viewRun(int $runId): void
    {
        $organizationId = $this->authorizedOrganization();
        abort_unless(\App\Models\WarehouseSyncRun::whereKey($runId)->whereHas('connection',
            fn ($query) => $query->where('organization_id', $organizationId))->exists(), 404);
        $this->viewingRunId = $runId;
        $this->resetPage('batchesPage');
    }

    public function retryReport(int $runId): void
    {
        $this->syncOperation(false, function (WarehouseConnection $connection) use ($runId) {
            $lock = Cache::lock('warehouse-setup:'.$connection->organization_id, 180);
            if (! $lock->get()) {
                throw new WarehouseCheckFailed('Another warehouse operation is in progress. Try again shortly.');
            }
            try {
                $run = $connection->syncRuns()->whereKey($runId)->where('report_status', 'failed')->first();
                if (! $run || $run->status === 'running') {
                    throw new WarehouseCheckFailed('Select a finished run whose report delivery failed.');
                }
                $run->update(['report_status' => 'pending', 'report_attempts' => 0, 'report_available_at' => now(), 'report_error' => null]);
            } finally {
                $lock->release();
            }
        });
    }

    public function downloadDictionary()
    {
        $this->authorizedOrganization();

        return response()->streamDownload(function () {
            echo app(WarehouseSchema::class)->dictionary();
        }, 'soja-warehouse-data-dictionary.txt', ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function with(): array
    {
        $organizationId = $this->authorizedOrganization();
        $canConfigure = auth()->user()->hasRole('super-admin');
        if (! $canConfigure) {
            $this->form = app(WarehouseConfiguration::class)->form();
            $this->configurationSaved = false;
        }
        $connection = WarehouseConnection::where('organization_id', $organizationId)->first();
        $latestRun = $connection?->preflightRuns()
            ->where('configuration_version', $connection->configuration_version)->latest('id')->first();
        $lastSync = $connection?->syncRuns()->latest('id')->first();
        $activeSync = $connection?->syncRuns()->where('status', 'running')->latest('id')->first();
        $selectedSync = $this->viewingRunId
            ? $connection?->syncRuns()->whereKey($this->viewingRunId)->first()
            : $lastSync;
        $currentSync = $lastSync?->configuration_version === $connection?->configuration_version ? $lastSync : null;
        $status = match (true) {
            $connection === null => 'Not configured',
            $activeSync !== null => 'Running: '.$activeSync->kind,
            $currentSync?->status === 'partial' => $currentSync->kind === 'historical' ? 'Historical failures' : 'Sync failures',
            $connection->historicalComplete() => $connection->enabled ? 'Active' : 'Historical complete',
            $latestRun?->status === 'passed' => $connection->driver === 'mysql_mock' ? 'Local mock passed' : 'Pre-flight passed',
            default => 'Setup incomplete',
        };

        return [
            'canConfigure' => $canConfigure,
            'allowMysqlMock' => WarehouseConnection::allowsMysqlMock(),
            'datasets' => WarehouseConnection::DATASETS,
            'hasCredentials' => $connection !== null,
            'summary' => $connection ? [
                'is_mock' => $connection->driver === 'mysql_mock',
                'target' => $connection->host.' : '.$connection->port.' / '.$connection->database,
                'source_ips' => $connection->source_ips,
                'vpn_confirmed' => $connection->vpn_confirmed,
            ] : null,
            'latestRun' => $latestRun,
            'lastSync' => $lastSync,
            'integrationStatus' => $status,
            'activeSync' => $activeSync,
            'selectedSync' => $selectedSync,
            'historicalSync' => $connection?->syncRuns()->where('kind', 'historical')
                ->where('configuration_version', $connection->configuration_version)->latest('id')->first(),
            'historicalComplete' => $connection?->historicalComplete() ?? false,
            'integrationEnabled' => $connection?->enabled ?? false,
            'canStartSync' => $connection?->historicalComplete() && ! $activeSync && $latestRun?->status === 'passed',
            'canStartHistorical' => $connection && ! $activeSync && $latestRun?->status === 'passed'
                && ! $connection->syncRuns()->where('configuration_version', $connection->configuration_version)
                    ->where('kind', 'historical')->whereIn('status', ['partial', 'succeeded'])->exists(),
            'canRetrySync' => $lastSync?->status === 'partial' && ! $activeSync && $lastSync?->configuration_version === $connection?->configuration_version,
            'lastSuccessfulSync' => $connection?->syncRuns()->where('status', 'succeeded')->latest('id')->first(),
            'syncHistory' => $connection?->syncRuns()->latest('id')->simplePaginate(10, ['*'], 'runsPage'),
            'batchHistory' => $selectedSync?->batches()->with(['attempts' => fn ($query) => $query->latest('id')->limit(12)])
                ->latest('id')->simplePaginate(20, ['id', 'warehouse_sync_run_id', 'dataset', 'operation', 'status', 'cursor_from', 'cursor_to', 'attempts', 'last_error', 'context', 'row_count'], 'batchesPage'),
            'warehouseTables' => WarehouseSchema::TABLES,
            'sampleQueries' => app(WarehouseSchema::class)->sampleQueries($organizationId),
            'preflightHistory' => $connection?->preflightRuns()->latest('id')->limit(5)->get() ?? collect(),
            'checkLabels' => WarehousePreflight::CHECKS,
            'dbaScript' => $canConfigure && $connection ? app(WarehouseDbaScript::class)->generate($connection) : null,
        ];
    }
}; ?>

<div class="dw-integration" @if ($activeSync || $lastSync?->report_status === 'pending') wire:poll.10s.visible @endif
     x-data="{ section: 'monitoring', monitoring: 'overview', step: 0 }">
    @include('livewire.admin.account-settings.integrations.styles')

    <header class="dw-heading">
        <div>
            <h2>Data Warehouse Integration</h2>
            <p>Send SOJA T&amp;A data to your company's SQL Server every night.</p>
        </div>
        <button type="button" class="dw-button dw-primary" wire:click="runSyncNow" wire:loading.attr="disabled" @disabled(!$canStartSync) aria-describedby="dw-pending">
            <i class="ti ti-refresh" aria-hidden="true"></i> Run sync now
        </button>
    </header>

    <p class="dw-notice" id="dw-pending" role="status">
        <i class="ti ti-info-circle" aria-hidden="true"></i>
        Historical batches run automatically after Start load. Daily sync is blocked until every historical batch succeeds.
        Activate nightly runs only after historical loading completes. Timesheets are exported as recorded, without an approval claim.
    </p>
    @if ($errors->any())
        <div class="dw-notice dw-failure" role="alert"><ul class="mb-0">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul></div>
    @endif

    <div class="dw-segments" role="group" aria-label="Integration views">
        <button type="button" class="dw-segment" :class="{ 'is-active': section === 'monitoring' }"
                :aria-pressed="section === 'monitoring'" @click="section = 'monitoring'">
            Monitoring
        </button>
        @if ($canConfigure)
            <button type="button" class="dw-segment" :class="{ 'is-active': section === 'configuration' }"
                    :aria-pressed="section === 'configuration'" @click="section = 'configuration'">
                Configuration <span class="dw-badge dw-info">Super admin</span>
            </button>
        @endif
    </div>

    <section x-show="section === 'monitoring'" aria-label="Monitoring">
        <div class="dw-pills" role="group" aria-label="Monitoring views">
            @foreach (['overview' => 'Overview', 'history' => 'Run History', 'connection' => 'Connection', 'documentation' => 'Documentation'] as $key => $label)
                <button type="button" class="dw-pill" :class="{ 'is-active': monitoring === '{{ $key }}' }"
                        :aria-pressed="monitoring === '{{ $key }}'" @click="monitoring = '{{ $key }}'">
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div x-show="monitoring === 'overview'">
            <div class="dw-stats">
                <div class="dw-stat">
                    <small>Status</small>
                    <strong>{{ $integrationStatus }}</strong>
                    <span>{{ $integrationEnabled ? 'Nightly sync activated' : 'Nightly sync not activated' }}{{ ($summary['is_mock'] ?? false) ? ' / LOCAL MOCK ONLY' : '' }}</span>
                </div>
                <div class="dw-stat">
                    <small>Last successful run</small><strong>{{ $lastSuccessfulSync?->finished_at?->timezone('Africa/Nairobi')->format('d M H:i') ?? 'Not yet run' }}</strong><span>{{ $lastSuccessfulSync ? 'EAT / '.$lastSuccessfulSync->kind : 'No successful sync recorded' }}</span>
                </div>
                <div class="dw-stat">
                    <small>Next run</small><strong>{{ $integrationEnabled && $historicalComplete ? now('Africa/Nairobi')->addDay()->startOfDay()->format('d M H:i') : 'Not scheduled' }}</strong><span>12:00 AM EAT / Africa/Nairobi</span>
                </div>
                <div class="dw-stat">
                    <small>Rows acknowledged last run</small><strong>{{ $lastSync ? number_format(array_sum(array_column($lastSync->summary, 'acknowledged'))) : 'Not available' }}</strong><span>{{ $lastSync ? $lastSync->status.' / PDF: '.$lastSync->report_status : 'No load recorded' }}</span>
                </div>
            </div>
            <div class="dw-card">
                <h3>Last run feed acknowledgements{{ $lastSync && $lastSync->configuration_version !== $latestRun?->configuration_version ? ' (previous or untested configuration)' : '' }}</h3>
                <div class="dw-table-wrap">
                    <table>
                        <thead><tr><th scope="col">Data set</th><th scope="col" class="dw-number">Acknowledged</th><th scope="col" class="dw-number">Inserted / updated</th><th scope="col" class="dw-number">Removed</th></tr></thead>
                        <tbody>
                            @foreach ($warehouseTables as $key => $columns)
                                @php($totals = $lastSync?->summary[$key] ?? null)
                                <tr>
                                    <th scope="row">{{ $key }}</th>
                                    <td class="dw-number">{{ $totals['acknowledged'] ?? 'Not measured' }}</td>
                                    <td class="dw-number">{{ $totals['written'] ?? 'Not measured' }}</td>
                                    <td class="dw-number">{{ $totals['deleted'] ?? 'Not measured' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="dw-muted">Saved batch totals, not expensive whole-source counts. Unchanged payloads are not rewritten. Device events without a matching employee in this organisation are not exported.</p>
            </div>
        </div>

        <div x-show="monitoring === 'history'" x-cloak>
            <div class="dw-card">
                <div class="dw-card-heading">
                    <h3>Run history</h3>
                    <button type="button" class="dw-button" wire:click="retryRun({{ $lastSync?->id ?? 0 }})" wire:loading.attr="disabled" @disabled(!$canRetrySync) aria-describedby="dw-pending">Retry failed run</button>
                </div>
                <div class="dw-table-wrap">
                    <table>
                        <thead><tr><th scope="col">Run</th><th scope="col">Started (EAT)</th><th scope="col">Feed / stage</th><th scope="col" class="dw-number">Rows acknowledged</th><th scope="col">Status / PDF</th></tr></thead>
                        <tbody>
                        @forelse ($syncHistory ?? [] as $sync)
                            <tr>
                                <th scope="row"><button type="button" class="dw-button" wire:click="viewRun({{ $sync->id }})">#{{ $sync->id }} {{ $sync->kind }}{{ $sync->is_mock ? ' / Mock' : '' }}</button></th>
                                <td>{{ $sync->started_at->timezone('Africa/Nairobi')->format('d M Y H:i:s') }}</td>
                                <td>{{ $sync->status === 'running' ? ($sync->replaying ? 'Replaying failures' : ($sync->stages[$sync->stage_index] ?? 'Finishing')) : 'Finished' }}</td>
                                <td class="dw-number">{{ array_sum(array_column($sync->summary, 'acknowledged')) }}</td>
                                <td>{{ $sync->status }} / PDF {{ $sync->report_status }}
                                    @if ($sync->report_error)<small class="d-block">{{ $sync->report_error }}</small>@endif
                                    @if ($sync->report_status === 'failed')
                                        <button type="button" class="dw-button" wire:click="retryReport({{ $sync->id }})" wire:loading.attr="disabled">Retry PDF email</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="dw-empty">No sync runs yet. Start historical loading after provisioning and passing pre-flight.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($syncHistory){{ $syncHistory->links() }}@endif
                @if ($selectedSync)
                    <h3 class="dw-spaced">Run #{{ $selectedSync->id }} batch and retry log</h3>
                    <p class="dw-muted">Cursor ranges are retained for failed batches. Each batch shows its latest 12 attempts; all attempts remain stored. A successful target commit must be acknowledged before another upload is sent.</p>
                    <div class="dw-table-wrap">
                        <table>
                            <thead><tr><th>Batch / feed</th><th>Operation / cursor</th><th>Rows / attempts</th><th>Status / retry reasons</th></tr></thead>
                            <tbody>
                            @foreach ($batchHistory as $batch)
                                <tr>
                                    <th scope="row">#{{ $batch->id }} / {{ $batch->dataset }}</th>
                                    <td>{{ $batch->operation }} / {{ $batch->cursor_from }} &gt; {{ $batch->cursor_to }}
                                        @if ($batch->operation === 'import')<small class="d-block">Device {{ $batch->context['device'] }} / vendor page {{ $batch->context['page'] }}</small>@endif
                                    </td>
                                    <td>{{ $batch->row_count }} / {{ $batch->attempts }}</td>
                                    <td>
                                        <span class="dw-badge {{ $batch->status === 'failed' ? 'dw-failure' : ($batch->status === 'succeeded' ? 'dw-success' : '') }}">{{ $batch->status }}</span>
                                        @foreach ($batch->getRelation('attempts') as $attempt)
                                            <small class="d-block">Attempt {{ $attempt->attempt_number }}: {{ $attempt->status }}{{ $attempt->failure_reason ? ' - '.$attempt->failure_reason : '' }}</small>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    {{ $batchHistory->links() }}
                @endif
            </div>
        </div>

        <div x-show="monitoring === 'connection'" x-cloak>
            <div class="dw-columns">
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Connection</h3><span class="dw-badge">{{ $summary ? ($integrationEnabled ? 'Activated' : 'Configured, not activated') : 'Not configured' }}</span></div>
                    <div class="dw-row"><div>Secure tunnel (VPN)<small>{{ ($summary['is_mock'] ?? false) ? 'Not tested by the local mock' : (($summary['vpn_confirmed'] ?? false) ? 'Provisioning confirmed by super-admin; independently verify with the network team' : 'Provisioning not confirmed') }}</small></div><span class="dw-badge">Not independently verified</span></div>
                    <div class="dw-row"><div>{{ ($summary['is_mock'] ?? false) ? 'Local MySQL mock (not SQL Server)' : 'SQL Server' }}<small>{{ $summary['target'] ?? 'No target configured' }}</small></div><span class="dw-badge">{{ $latestRun?->checks['login']['status'] ?? 'Not tested' }}</span></div>
                    <div class="dw-row"><div>Firewall-allowlisted source IPs (declared)<small>{{ implode(', ', $summary['source_ips'] ?? []) ?: 'To be confirmed during network setup' }}</small></div></div>
                    @if ($latestRun)
                        <div class="dw-row"><div>Last pre-flight result<small>{{ $latestRun->finished_at?->timezone('Africa/Nairobi')->format('d M Y H:i:s') ?? 'In progress' }} EAT</small></div><span class="dw-badge">{{ $latestRun->is_mock ? 'Local mock: ' : '' }}{{ $latestRun->status }}</span></div>
                    @endif
                </div>
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Database setup script</h3></div>
                    <div class="dw-code">Super-admins can copy the saved connection's provisioning script from Configuration &gt; Schema. The DBA provisions the probe and business tables; the runtime account receives only table-level DML grants.</div>
                    <p class="dw-muted">No database credentials are displayed in monitoring.</p>
                </div>
            </div>
        </div>

        <div x-show="monitoring === 'documentation'" x-cloak>
            <div class="dw-columns">
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Data dictionary</h3><button type="button" class="dw-button" wire:click="downloadDictionary">Download</button></div>
                    <p class="dw-muted">All tables use (organization_id, source_id) as their primary key, preserving source identity on retries and updates. Locations include sites; rosters are employee-shift assignments. Timesheets are not labelled approved.</p>
                    <div class="dw-table-wrap">
                        <table class="dw-compact-table">
                            <thead><tr><th scope="col">Data set</th><th scope="col">Definition</th></tr></thead>
                            <tbody>
                                @foreach ($warehouseTables as $key => $columns)
                                    <tr><th scope="row">dw_{{ $key }}</th><td>{{ implode(', ', array_keys($columns)) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Sample queries (SQL Server)</h3></div>
                    <pre class="dw-code">{{ $sampleQueries }}</pre>
                    <p class="dw-muted">Replace [soja_ta] with the provisioned schema if different. No credentials are included.</p>
                </div>
            </div>
        </div>
    </section>

    @if ($canConfigure)
        @include('livewire.admin.account-settings.integrations.configuration')
    @endif
</div>
