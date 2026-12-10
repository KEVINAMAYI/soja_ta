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
                        <span class="dw-badge">Disabled...</span>
                    </label>
                    <label class="dw-option is-disabled">
                        <span><input type="radio" name="dw-connection-mode" value="allowlist" disabled> <strong>IP allowlist + TLS</strong><small>Public endpoint, restricted IPs</small></span>
                        <span class="dw-badge">Disabled...</span>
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
                <div class="dw-row"><div>Deletion handling<small>Remove managed rows no longer eligible in the primary source. Reconciliation waits until every source/export batch succeeds.</small></div><span class="dw-badge">Remove</span></div>
                <h3 class="dw-spaced">Delivered tables</h3>
                <ul class="dw-list">
                    @foreach ($warehouseTables as $key => $columns)
                        <li>dw_{{ $key }}</li>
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
                <p class="dw-muted">Generated from saved configuration. The DBA must provision all probe and business tables, including on an existing probe-only installation. An existing dedicated MySQL mock account keeps its password. The runtime account cannot create tables. Review the data dictionary before provisioning.</p>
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
                <p class="dw-muted">Order: organisation, departments/locations, shifts, employees, roster/location assignments, raw-device capture, punches, timesheets, leave/day detail, exceptions. Optional feeds follow your selections.</p>
            </div>
            <div>
                <div class="dw-card">
                    <h3>Sync policy</h3>
                    <div class="dw-row"><div>Historical edits and deletions<small>All eligible IDs are swept with cursors, including older dates. Hash checks avoid rewriting unchanged rows. No expensive attendance counts are used.</small></div><span class="dw-badge">Reconcile</span></div>
                    <div class="dw-field"><label for="dw-batch-size">Records per batch</label><input id="dw-batch-size" wire:model.number="form.batch_size" type="number" min="1" max="500"><small>Default 100; maximum 500. The next batch waits for the current batch's committed response. SQL Server statements are additionally split to respect its parameter limit.</small></div>
                    <div class="dw-field">
                        <label for="dw-lookback">Lookback preference</label>
                        <select id="dw-lookback" wire:model.number="form.lookback_days"><option value="3">3 days</option><option value="1">1 day</option><option value="7">7 days</option></select>
                        <small>Retained for compatibility. Correctness is not limited to this window: the current agent cursor-scans all eligible history, including available device history.</small>
                    </div>
                </div>
                <div class="dw-card">
                    <h3>Schedule &amp; alerts</h3>
                    <div class="dw-field"><label for="dw-schedule">Nightly run time (EAT / Africa/Nairobi)</label><input id="dw-schedule" type="time" value="00:00" readonly><small>12:00 AM EAT after historical completion and activation. The deployment's Laravel scheduler must be running.</small></div>
                    <div class="dw-inline-fields">
                        <div class="dw-field"><label for="dw-attempts">Retry attempts</label><input id="dw-attempts" wire:model.number="form.retry_attempts" type="number" min="0" max="10"></div>
                        <div class="dw-field"><label for="dw-retry-wait">Wait (minutes)</label><input id="dw-retry-wait" wire:model.number="form.retry_wait_minutes" type="number" min="1" max="1440"></div>
                    </div>
                    <div class="dw-field"><label for="dw-alert-email">Alert email addresses</label><input id="dw-alert-email" wire:model="form.alert_email" type="text" placeholder="it@example.com, operations@example.com" autocomplete="off"><small>Enter up to 20 addresses separated by commas, semicolons or spaces. Required before loading. The primary address receives the summary PDF and additional addresses are copied on every completed run, including partial failures. Failed delivery is retried and visible in Monitoring.</small></div>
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
                <p class="dw-muted">Save all edits and clear any unsaved password before testing. Tests write only synthetic probe rows in a rolled-back transaction. All business tables and table-level grants must already be provisioned.</p>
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
                <div class="dw-card-heading"><h3>Initial load</h3><button type="button" class="dw-button dw-primary" wire:click="startHistorical" wire:loading.attr="disabled" :disabled="@js(!$canStartHistorical) || saving || password !== ''" @disabled(!$canStartHistorical) aria-describedby="dw-pending">Start load</button></div>
                @foreach ($warehouseTables as $key => $columns)
                    @php($acknowledged = $historicalSync?->summary[$key]['acknowledged'] ?? null)
                    <div class="dw-load-row">
                        <div><span>{{ $key }}</span><small>{{ $acknowledged === null ? 'Not started' : $acknowledged.' rows acknowledged' }}</small></div>
                    </div>
                @endforeach
                <p class="dw-muted">{{ $historicalComplete ? 'Historical loading is complete for this configuration.' : 'Daily sync remains blocked until all historical batches succeed. Retry a partial run in Monitoring > Run History.' }}</p>
                <p class="dw-muted">The scheduler processes one acknowledged request/upload at a time. Exhausted batches retain their exact range and failure reasons; later batches continue. Percentages are not guessed or computed with full-table counts. Configure ZKTeko for this organisation before including punches.</p>
                <p class="dw-muted">Saving configuration disables nightly sync and requires a new pre-flight and historical load for that version. Changes are blocked while a run is active.</p>
            </div>
        </div>
    </div>

    <div class="dw-footer">
        <button type="button" class="dw-button" @click="step = Math.max(0, step - 1)" :disabled="step === 0">Back</button>
        <button type="button" class="dw-button dw-primary" x-show="step < 3" @click="step = Math.min(3, step + 1)">Next</button>
        <button type="button" class="dw-button dw-primary" x-show="step === 3" x-cloak wire:click="setActivation({{ $integrationEnabled ? 'false' : 'true' }})" wire:loading.attr="disabled" :disabled="@js(!$integrationEnabled && (!$historicalComplete || $latestRun?->status !== 'passed')) || saving || password !== ''" @disabled(!$integrationEnabled && (!$historicalComplete || $latestRun?->status !== 'passed')) aria-describedby="dw-pending">{{ $integrationEnabled ? 'Pause nightly sync' : 'Activate' }}</button>
    </div>
    </fieldset>
    </form>
</section>
