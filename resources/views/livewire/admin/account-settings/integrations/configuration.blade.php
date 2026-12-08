<section x-show="section === 'configuration'" x-cloak aria-label="Configuration">
    <div class="dw-steps" role="group" aria-label="Configuration steps">
        @foreach (['Connection', 'Schema', 'Sync settings', 'Test & go live'] as $index => $label)
            <button type="button" :class="{ 'is-active': step === {{ $index }} }"
                    :aria-current="step === {{ $index }} ? 'step' : false" @click="step = {{ $index }}">
                {{ $index + 1 }} {{ $label }}
            </button>
        @endforeach
    </div>
    <p class="dw-muted">Configuration preview: changes stay in this page only and are discarded when you leave or reload. Do not enter production credentials.</p>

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
                <div class="dw-field"><label for="dw-host">Host</label><input id="dw-host" type="text" placeholder="SQL Server private IP or hostname" autocomplete="off"></div>
                <div class="dw-field"><label for="dw-port">Port</label><input id="dw-port" type="number" value="1433" min="1" max="65535"></div>
                <div class="dw-field"><label for="dw-database">Database</label><input id="dw-database" type="text" placeholder="Warehouse database name" autocomplete="off"></div>
                <div class="dw-field"><label for="dw-service-account">Service account</label><input id="dw-service-account" type="text" placeholder="Dedicated SQL Server service account" autocomplete="off"></div>
                <div class="dw-field">
                    <label for="dw-password">Password</label>
                    <input id="dw-password" type="password" disabled autocomplete="new-password" placeholder="Available after encrypted storage is implemented" aria-describedby="dw-password-help">
                    <small id="dw-password-help">Credential entry is disabled in this UI-only phase.</small>
                </div>
            </div>
        </div>
    </div>

    <div x-show="step === 1" x-cloak>
        <div class="dw-columns">
            <div class="dw-card">
                <h3>Target schema</h3>
                <div class="dw-field"><label for="dw-schema">Schema name (proposed)</label><input id="dw-schema" type="text" value="soja_ta" autocomplete="off"></div>
                <div class="dw-row"><div>Deletion handling<small>Deleted or cancelled records must be removed from the target. Final policy will be agreed with the schema.</small></div><span class="dw-badge">Pending</span></div>
                <h3 class="dw-spaced">Planned tables</h3>
                <ul class="dw-list">
                    @foreach ($datasets as $dataset)
                        <li>{{ $dataset }}</li>
                    @endforeach
                </ul>
            </div>
            <div class="dw-card">
                <div class="dw-card-heading"><h3>DBA script</h3><button type="button" class="dw-button" disabled>Copy script</button></div>
                <div class="dw-code">Pending target schema and service-account permission design. No SQL has been generated or executed.</div>
                <p class="dw-muted">The delivered script will separate DBA provisioning from the runtime account's least-privilege data access.</p>
            </div>
        </div>
    </div>

    <div x-show="step === 2" x-cloak>
        <div class="dw-columns">
            <div class="dw-card">
                <h3>Data sets</h3>
                @foreach ($datasets as $index => $dataset)
                    <div class="dw-row">
                        @if ($index < 3)
                            <span>{{ $dataset }}</span>
                            <span class="dw-badge dw-info">Required</span>
                        @else
                            <label for="dw-dataset-{{ $index }}">{{ $dataset }}</label>
                            <input id="dw-dataset-{{ $index }}" class="dw-switch" type="checkbox" role="switch" checked>
                        @endif
                    </div>
                @endforeach
                <p class="dw-muted">All requested data sets are included by default. These draft selections do not change any sync.</p>
            </div>
            <div>
                <div class="dw-card">
                    <h3>Sync policy</h3>
                    <div class="dw-row"><div>Deleted records<small>Required behaviour: remove deleted or cancelled records from the warehouse.</small></div><span class="dw-badge">Pending implementation</span></div>
                    <div class="dw-field">
                        <label for="dw-lookback">Lookback window (proposed)</label>
                        <select id="dw-lookback"><option value="3">3 days</option><option value="1">1 day</option><option value="7">7 days</option></select>
                        <small>Change tracking must also capture older edits and after-the-fact approvals beyond this window.</small>
                    </div>
                </div>
                <div class="dw-card">
                    <h3>Schedule &amp; alerts</h3>
                    <div class="dw-field"><label for="dw-schedule">Nightly run time (EAT / Africa/Nairobi)</label><input id="dw-schedule" type="time" value="00:00" readonly><small>Required schedule: 12:00 AM EAT. Not scheduled yet.</small></div>
                    <div class="dw-inline-fields">
                        <div class="dw-field"><label for="dw-attempts">Retry attempts (proposed)</label><input id="dw-attempts" type="number" min="0" max="10" value="3"></div>
                        <div class="dw-field"><label for="dw-retry-wait">Wait (minutes)</label><input id="dw-retry-wait" type="number" min="1" value="15"></div>
                    </div>
                    <div class="dw-field"><label for="dw-alert-email">Alert email</label><input id="dw-alert-email" type="email" placeholder="IT team email address" autocomplete="off"><small>Alert delivery will be implemented with the agent.</small></div>
                </div>
            </div>
        </div>
    </div>

    <div x-show="step === 3" x-cloak>
        <div class="dw-columns">
            <div class="dw-card">
                <div class="dw-card-heading"><h3>Pre-flight tests</h3><button type="button" class="dw-button dw-primary" disabled aria-describedby="dw-pending">Run tests</button></div>
                @foreach (['Network path reachable', 'Sign in with service account', 'Write limited to schema', 'Extract sample from SOJA T&A', 'Load and roll back a test batch'] as $test)
                    <div class="dw-row"><span>{{ $test }}</span><span class="dw-badge">Not run</span></div>
                @endforeach
                <p class="dw-muted">Tests require saved configuration, secure connectivity and the integration agent.</p>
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
</section>
