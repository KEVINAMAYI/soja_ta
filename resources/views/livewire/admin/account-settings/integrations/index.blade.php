<?php

use App\Models\WarehouseConnection;
use App\Services\Warehouse\WarehouseConfiguration;
use App\Services\Warehouse\WarehouseDbaScript;
use App\Services\Warehouse\WarehousePreflight;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component {
    #[Locked]
    public ?int $organizationId = null;

    public array $form = [];

    public bool $configurationSaved = false;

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
            'preflightHistory' => $connection?->preflightRuns()->latest('id')->limit(5)->get() ?? collect(),
            'checkLabels' => WarehousePreflight::CHECKS,
            'dbaScript' => $canConfigure && $connection ? app(WarehouseDbaScript::class)->generate($connection) : null,
        ];
    }
}; ?>

<div class="dw-integration"
     x-data="{ section: 'monitoring', monitoring: 'overview', step: 0 }">
    @include('livewire.admin.account-settings.integrations.styles')

    <header class="dw-heading">
        <div>
            <h2>Data Warehouse Integration</h2>
            <p>Send SOJA T&amp;A data to your company's SQL Server every night.</p>
        </div>
        <button type="button" class="dw-button dw-primary" disabled aria-describedby="dw-pending">
            <i class="ti ti-refresh" aria-hidden="true"></i> Run sync now
        </button>
    </header>

    <p class="dw-notice" id="dw-pending" role="status">
        <i class="ti ti-info-circle" aria-hidden="true"></i>
        Connection setup and pre-flight checks are available to super-admins.
        Initial loading, sync, retries and activation are not implemented yet.
    </p>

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
                    <strong>{{ !$summary ? 'Not configured' : ($latestRun?->status === 'passed' ? ($summary['is_mock'] ? 'Local mock passed' : 'Pre-flight passed') : 'Setup incomplete') }}</strong>
                    <span>{{ $summary ? 'Not activated; no sync is scheduled' : 'Awaiting integration setup' }}</span>
                </div>
                <div class="dw-stat">
                    <small>Last successful run</small><strong>Not yet run</strong><span>No successful sync recorded</span>
                </div>
                <div class="dw-stat">
                    <small>Next run</small><strong>Not scheduled</strong><span>Planned: 12:00 AM EAT after activation</span>
                </div>
                <div class="dw-stat">
                    <small>Rows loaded last run</small><strong>Not available</strong><span>No load recorded</span>
                </div>
            </div>
            <div class="dw-card">
                <h3>Last run reconciliation</h3>
                <div class="dw-table-wrap">
                    <table>
                        <thead><tr><th scope="col">Data set</th><th scope="col" class="dw-number">SOJA T&amp;A</th><th scope="col" class="dw-number">Warehouse</th><th scope="col">Match</th></tr></thead>
                        <tbody>
                            @foreach ($datasets as $dataset)
                                <tr>
                                    <th scope="row">{{ $dataset }}</th>
                                    <td class="dw-number">Not measured</td><td class="dw-number">Not measured</td>
                                    <td><span class="dw-badge">Pending</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div x-show="monitoring === 'history'" x-cloak>
            <div class="dw-card">
                <div class="dw-card-heading">
                    <h3>Run history</h3>
                    <button type="button" class="dw-button" disabled aria-describedby="dw-pending">Retry failed run</button>
                </div>
                <div class="dw-table-wrap">
                    <table>
                        <thead><tr><th scope="col">Run</th><th scope="col">Started (EAT)</th><th scope="col">Duration</th><th scope="col" class="dw-number">Rows</th><th scope="col">Status</th></tr></thead>
                        <tbody><tr><td colspan="5" class="dw-empty">No sync runs yet. Run details, logs and retries will appear here once the agent is connected.</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div x-show="monitoring === 'connection'" x-cloak>
            <div class="dw-columns">
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Connection</h3><span class="dw-badge">{{ $summary ? 'Configured, not activated' : 'Not configured' }}</span></div>
                    <div class="dw-row"><div>Secure tunnel (VPN)<small>{{ ($summary['is_mock'] ?? false) ? 'Not tested by the local mock' : (($summary['vpn_confirmed'] ?? false) ? 'Provisioning confirmed by super-admin; independently verify with the network team' : 'Provisioning not confirmed') }}</small></div><span class="dw-badge">Not independently verified</span></div>
                    <div class="dw-row"><div>{{ ($summary['is_mock'] ?? false) ? 'Local MySQL mock (not SQL Server)' : 'SQL Server' }}<small>{{ $summary['target'] ?? 'No target configured' }}</small></div><span class="dw-badge">{{ $latestRun?->checks['login']['status'] ?? 'Not tested' }}</span></div>
                    <div class="dw-row"><div>Firewall-allowlisted source IPs (declared)<small>{{ implode(', ', $summary['source_ips'] ?? []) ?: 'To be confirmed during network setup' }}</small></div></div>
                    @if ($latestRun)
                        <div class="dw-row"><div>Last pre-flight result<small>{{ $latestRun->finished_at?->timezone('Africa/Nairobi')->format('d M Y H:i:s') ?? 'In progress' }} EAT</small></div><span class="dw-badge">{{ $latestRun->is_mock ? 'Local mock: ' : '' }}{{ $latestRun->status }}</span></div>
                    @endif
                </div>
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Database setup script</h3></div>
                    <div class="dw-code">Super-admins can copy the saved connection's provisioning script from Configuration &gt; Schema. Only the dedicated probe table is provisioned at this stage.</div>
                    <p class="dw-muted">No database credentials are displayed in monitoring.</p>
                </div>
            </div>
        </div>

        <div x-show="monitoring === 'documentation'" x-cloak>
            <div class="dw-columns">
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Data dictionary</h3><button type="button" class="dw-button" disabled>Download</button></div>
                    <p class="dw-muted">Planned data coverage. Table names and column definitions are pending schema delivery.</p>
                    <div class="dw-table-wrap">
                        <table class="dw-compact-table">
                            <thead><tr><th scope="col">Data set</th><th scope="col">Definition</th></tr></thead>
                            <tbody>
                                @foreach ($datasets as $dataset)
                                    <tr><th scope="row">{{ $dataset }}</th><td>Pending</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Sample queries</h3><button type="button" class="dw-button" disabled>Copy</button></div>
                    <div class="dw-code">Sample SQL queries will accompany the delivered schema and data dictionary.</div>
                    <p class="dw-muted">Coverage will include late arrivals, early leave and missed punches.</p>
                </div>
            </div>
        </div>
    </section>

    @if ($canConfigure)
        @include('livewire.admin.account-settings.integrations.configuration')
    @endif
</div>
