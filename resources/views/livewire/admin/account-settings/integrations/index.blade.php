<?php

use Livewire\Volt\Component;

new class extends Component {
    public function with(): array
    {
        $user = auth()->user();
        abort_unless($user?->hasAnyRole(['admin', 'super-admin']), 403);
        abort_unless($user->employee?->organization_id, 403, 'No organization found for this user.');

        return [
            'canConfigure' => $user->hasRole('super-admin'),
            'datasets' => [
                'Employees',
                'Departments, Locations & Sites',
                'Shifts & Rosters',
                'Clock Punches',
                'Approved Timesheets',
                'Leave Records',
                'Exceptions',
            ],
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
        UI preview only. The integration agent is not connected. Settings are not saved;
        testing, sync, retries and activation are unavailable.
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
                    <small>Status</small><strong>Not configured</strong><span>Awaiting integration setup</span>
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
                    <div class="dw-card-heading"><h3>Connection</h3><span class="dw-badge">Not configured</span></div>
                    <div class="dw-row"><div>Secure tunnel (VPN)<small>No handshake recorded</small></div><span class="dw-badge">Not tested</span></div>
                    <div class="dw-row"><div>SQL Server<small>No target configured</small></div><span class="dw-badge">Not tested</span></div>
                    <div class="dw-row"><div>Allowed source IPs<small>To be confirmed during network setup</small></div></div>
                </div>
                <div class="dw-card">
                    <div class="dw-card-heading"><h3>Database setup script</h3><button type="button" class="dw-button" disabled>Copy script</button></div>
                    <div class="dw-code">The DBA setup script will be available after the target schema and least-privilege permissions are finalised.</div>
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
