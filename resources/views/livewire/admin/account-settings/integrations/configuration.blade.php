<section x-show="section === 'configuration'" x-cloak aria-label="Configuration">
    <form novalidate x-data="{
        password: '', saving: false, copyMessage: '',
        async save() {
            this.saving = true;
            try { await this.$wire.saveConfiguration(this.password) }
            finally { this.password = ''; this.saving = false }
        },
        async copyScript() {
            try {
                await navigator.clipboard.writeText(this.$refs.dbaScript.textContent);
                this.copyMessage = 'Script copied.';
            } catch {
                this.copyMessage = 'Copy failed. Select the script and copy it manually.';
            }
        }
    }" @submit.prevent="save">
    <div class="dw-card-heading">
        <p class="dw-muted">Save your settings before running tests. A blank password keeps the existing credential.</p>
        <button type="submit" class="dw-button dw-primary" :disabled="saving" wire:loading.attr="disabled">Save configuration</button>
    </div>
    @if ($configurationSaved)
        <p class="dw-notice dw-success" role="status">Configuration saved. Re-run pre-flight checks after every save.</p>
    @endif
    @if ($errors->any())
        <div class="dw-notice dw-failure" role="alert">
            <div><strong>Unable to complete the operation</strong><ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul></div>
        </div>
    @endif
    <p class="dw-muted" wire:dirty>Unsaved changes. Save before testing.</p>
    <div wire:loading wire:target="runPreflight" role="status">
        <p class="dw-notice">Running pre-flight checks. Please wait; no initial load or business-data sync will be performed.</p>
    </div>
    <fieldset class="dw-form-fields" wire:loading.attr="disabled">
    <legend class="dw-sr-only">Warehouse configuration</legend>
    <div class="dw-steps" role="group" aria-label="Configuration steps">
        @foreach (['Connection', 'Schema', 'Sync settings', 'Test & go live'] as $index => $label)
            <button type="button" :class="{ 'is-active': step === {{ $index }} }"
                    :aria-current="step === {{ $index }} ? 'step' : false" @click="step = {{ $index }}">
                {{ $index + 1 }} {{ $label }}
            </button>
        @endforeach
    </div>

    <div x-show="step === 0">
        <div class="dw-columns">
            <div class="dw-card">
                <h3>Connection mode</h3>
                <fieldset class="dw-modes">
                    <legend class="dw-sr-only">Connection mode</legend>
                    <label class="dw-option is-selected">
                        <span><input type="radio" name="dw-connection-mode" value="vpn" checked> <strong>Site-to-Site VPN</strong><small>Cloud pushes into your network</small></span>
                        <span class="dw-badge dw-info">Selected</span>
                    </label>
                    <label class="dw-option is-disabled">
                        <span><input type="radio" name="dw-connection-mode" value="pull" disabled> <strong>Client-hosted agent</strong><small>Outbound only, no inbound ports</small></span>
                        <span class="dw-badge">Out of scope</span>
                    </label>
                    <label class="dw-option is-disabled">
                        <span><input type="radio" name="dw-connection-mode" value="allowlist" disabled> <strong>IP allowlist + TLS</strong><small>Public endpoint, restricted IPs</small></span>
                        <span class="dw-badge">Out of scope</span>
                    </label>
                </fieldset>
                <p class="dw-muted">The VPN tunnel, source IP allowlisting and least-privilege service account require coordination with the client's network and database teams.</p>
            </div>
            <div class="dw-card">
                <h3>SQL Server</h3>
                <div class="dw-field">
                    <label for="dw-driver">Target engine</label>
                    <select id="dw-driver" wire:model="form.driver">
                        <option value="sqlsrv">SQL Server over VPN (production path)</option>
                        @if ($allowMysqlMock || $form['driver'] === 'mysql_mock')
                            <option value="mysql_mock" @disabled(!$allowMysqlMock)>Local MySQL mock - NOT SQL Server</option>
                        @endif
                    </select>
                    <small>Changing the engine does not change the port automatically. SQL Server normally uses 1433; the local MySQL mock normally uses 3306.</small>
                </div>
                @if ($allowMysqlMock)
                    <p class="dw-notice">Local mocks are limited to 127.0.0.1 and separate soja_warehouse_mock_* databases. Passing a mock is not proof of SQL Server, TLS or VPN readiness.</p>
                @endif
                <div class="dw-field"><label for="dw-host">Host (IPv4 address)</label><input id="dw-host" wire:model="form.host" type="text" placeholder="Private SQL Server IP; 127.0.0.1 for local mock" autocomplete="off"></div>
                <div class="dw-field"><label for="dw-port">Port</label><input id="dw-port" wire:model.number="form.port" type="number" min="1" max="65535"></div>
                <div class="dw-field"><label for="dw-database">Database</label><input id="dw-database" wire:model="form.database" type="text" placeholder="WarehouseDB or soja_warehouse_mock_local" autocomplete="off"></div>
                <div class="dw-field"><label for="dw-service-account">Service account (dedicated SQL login)</label><input id="dw-service-account" wire:model="form.username" type="text" placeholder="svc_soja_ta_dw" autocomplete="off"></div>
                <div class="dw-field">
                    <label for="dw-password">Password {{ $hasCredentials ? '(stored credential present)' : '' }}</label>
                    <input id="dw-password" type="password" x-model="password" autocomplete="new-password" placeholder="{{ $hasCredentials ? 'Leave blank to keep stored password' : 'Enter the service-account password' }}" aria-describedby="dw-password-help">
                    <small id="dw-password-help">Encrypted at rest; never loaded back into this page. The input clears after each save attempt.</small>
                </div>
                <div class="dw-field"><label for="dw-tls-name">TLS certificate server name (SQL Server only)</label><input id="dw-tls-name" wire:model="form.tls_server_name" type="text" placeholder="sqlserver.client.internal" autocomplete="off"><small>Optional if the certificate covers the IP address. SQL Server encryption and certificate verification cannot be disabled.</small></div>
                <div class="dw-field"><label for="dw-source-ips">Firewall-allowlisted SOJA source IPs</label><input id="dw-source-ips" wire:model="form.source_ips" type="text" placeholder="Comma-separated public egress IPs"><small>A record of the client's firewall configuration, not a rule applied by this application. Required for SQL Server; optional for a local mock.</small></div>
                <label class="dw-check"><input type="checkbox" wire:model="form.vpn_confirmed"><span>The network team has provisioned the VPN and source-IP allowlisting (required for SQL Server).</span></label>
            </div>
        </div>
    </div>

    <div x-show="step === 1" x-cloak>
        <div class="dw-columns">
            <div class="dw-card">
                <h3>Target schema</h3>
                <div class="dw-field"><label for="dw-schema">Schema name</label><input id="dw-schema" wire:model="form.schema_name" type="text" autocomplete="off"><small>SQL Server only. The MySQL mock uses its separate database instead of a SQL Server schema.</small></div>
                <div class="dw-row"><div>Deletion handling<small>Deleted or cancelled records must be removed from the target. Final policy will be agreed with the schema.</small></div><span class="dw-badge">Pending</span></div>
                <h3 class="dw-spaced">Planned tables</h3>
                <ul class="dw-list">
                    @foreach ($datasets as $dataset)
                        <li>{{ $dataset }}</li>
                    @endforeach
                </ul>
            </div>
            <div class="dw-card">
                <div class="dw-card-heading">
                    <h3>DBA script</h3>
                    <button type="button" class="dw-button" @disabled(!$dbaScript) @click="copyScript">Copy script</button>
                </div>
                <pre class="dw-code" x-ref="dbaScript">{{ $dbaScript ?? 'Save the connection details to generate a provisioning script. No target SQL is executed automatically.' }}</pre>
                <p class="dw-muted" x-text="copyMessage" role="status"></p>
                <p class="dw-muted">Generated from the saved configuration, not unsaved edits. Ask the DBA to review and run it using a separate privileged account, then enter the service-account password in step 1. Only a dedicated probe table is created; business-data schema delivery is deferred.</p>
            </div>
        </div>
    </div>

    <div x-show="step === 2" x-cloak>
        <div class="dw-columns">
            <div class="dw-card">
                <h3>Data sets</h3>
                @foreach ($datasets as $key => $dataset)
                    <div class="dw-row">
                        @if (in_array($key, ['employees', 'organisation', 'shifts'], true))
                            <span>{{ $dataset }}</span>
                            <span class="dw-badge dw-info">Required</span>
                        @else
                            <label for="dw-dataset-{{ $key }}">{{ $dataset }}</label>
                            <input id="dw-dataset-{{ $key }}" wire:model="form.datasets" value="{{ $key }}" class="dw-switch" type="checkbox" role="switch">
                        @endif
                    </div>
                @endforeach
                <p class="dw-muted">Selections are saved for the next implementation stage. No sync runs yet.</p>
            </div>
            <div>
                <div class="dw-card">
                    <h3>Sync policy</h3>
                    <div class="dw-row"><div>Deleted records<small>Required behaviour: remove deleted or cancelled records from the warehouse.</small></div><span class="dw-badge">Pending implementation</span></div>
                    <div class="dw-field">
                        <label for="dw-lookback">Lookback window</label>
                        <select id="dw-lookback" wire:model.number="form.lookback_days"><option value="3">3 days</option><option value="1">1 day</option><option value="7">7 days</option></select>
                        <small>Change tracking must also capture older edits and after-the-fact approvals beyond this window.</small>
                    </div>
                </div>
                <div class="dw-card">
                    <h3>Schedule &amp; alerts</h3>
                    <div class="dw-field"><label for="dw-schedule">Nightly run time (EAT / Africa/Nairobi)</label><input id="dw-schedule" type="time" value="00:00" readonly><small>Required schedule: 12:00 AM EAT. Not scheduled yet.</small></div>
                    <div class="dw-inline-fields">
                        <div class="dw-field"><label for="dw-attempts">Retry attempts</label><input id="dw-attempts" wire:model.number="form.retry_attempts" type="number" min="0" max="10"></div>
                        <div class="dw-field"><label for="dw-retry-wait">Wait (minutes)</label><input id="dw-retry-wait" wire:model.number="form.retry_wait_minutes" type="number" min="1" max="1440"></div>
                    </div>
                    <div class="dw-field"><label for="dw-alert-email">Alert email</label><input id="dw-alert-email" wire:model="form.alert_email" type="email" placeholder="IT team email address" autocomplete="off"><small>Saved now; alert delivery will be implemented with the agent.</small></div>
                </div>
            </div>
        </div>
    </div>

    <div x-show="step === 3" x-cloak>
        <div class="dw-columns">
            <div class="dw-card">
                <div class="dw-card-heading"><h3>Pre-flight tests</h3><button type="button" class="dw-button dw-primary" wire:click="runPreflight" wire:loading.attr="disabled" :disabled="@js(!$hasCredentials) || saving || password !== ''" @disabled(!$hasCredentials)>Run tests</button></div>
                @if ($summary['is_mock'] ?? false)
                    <p class="dw-notice">LOCAL MYSQL MOCK: results do not certify SQL Server, TLS, VPN or production firewall readiness. Re-test on the real deployment.</p>
                @endif
                @foreach ($checkLabels as $key => $test)
                    @php($check = $latestRun?->checks[$key] ?? null)
                    <div class="dw-row">
                        <div>{{ $test }}<small>{{ $check['message'] ?? 'No check recorded for the saved configuration.' }}</small></div>
                        <span class="dw-badge {{ ($check['status'] ?? '') === 'passed' ? 'dw-success' : (($check['status'] ?? '') === 'failed' ? 'dw-failure' : '') }}">{{ ucfirst($check['status'] ?? 'Not run') }}</span>
                    </div>
                @endforeach
                <p class="dw-muted">Save all edits and clear any unsaved password before testing. Only synthetic probe rows are written, inside a transaction that must be rolled back. Source sampling is a bounded organisation-scoped read; API export comes with the sync stage.</p>
                @if ($latestRun)
                    <p class="dw-muted">Current configuration: {{ $latestRun->is_mock ? 'local mock' : 'SQL Server' }} / {{ $latestRun->status }}. Started {{ $latestRun->started_at->timezone('Africa/Nairobi')->format('d M Y H:i:s') }} EAT.</p>
                @endif
                @if ($preflightHistory->isNotEmpty())
                    <details>
                        <summary>Recent pre-flight attempts</summary>
                        <ul class="dw-list">
                            @foreach ($preflightHistory as $run)
                                <li>#{{ $run->id }} / {{ $run->is_mock ? 'local mock' : 'SQL Server' }} / {{ $run->status }} / {{ $run->started_at->timezone('Africa/Nairobi')->format('d M H:i:s') }} EAT{{ $latestRun && $latestRun->configuration_version === $run->configuration_version ? '' : ' / previous configuration' }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </div>
            <div class="dw-card">
                <div class="dw-card-heading"><h3>Initial load</h3><button type="button" class="dw-button dw-primary" disabled aria-describedby="dw-pending">Start load</button></div>
                @foreach ($datasets as $dataset)
                    <div class="dw-load-row">
                        <div><span>{{ $dataset }}</span><small>Not started</small></div>
                        <div class="dw-progress" role="progressbar" aria-label="{{ $dataset }} initial load" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-valuetext="Not started"></div>
                    </div>
                @endforeach
                <p class="dw-muted">No existing data has been loaded. Counts will be measured by the agent.</p>
            </div>
        </div>
    </div>

    <div class="dw-footer">
        <button type="button" class="dw-button" @click="step = Math.max(0, step - 1)" :disabled="step === 0">Back</button>
        <button type="button" class="dw-button dw-primary" x-show="step < 3" @click="step = Math.min(3, step + 1)">Next</button>
        <button type="button" class="dw-button dw-primary" x-show="step === 3" x-cloak disabled aria-describedby="dw-pending">Activate</button>
    </div>
    </fieldset>
    </form>
</section>
