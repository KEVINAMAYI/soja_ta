# ⏱️ Soja Time & Attendance System

A modern **Laravel-based** employee time & attendance management system with **location tracking**, **QR code check-in
**, and **overtime calculation**.

---

## ✨ Features

- 📋 **Employee Management** – Add, edit, and manage employee records.
- 🕒 **Check-In & Check-Out** – Track working hours, overtime, and attendance status.
- 📍 **GPS Location Tracking** – Record latitude & longitude for every check-in/out.
- 📅 **Daily, Weekly & Monthly Reports** – Get attendance analytics at a glance.
- 📷 **Multiple Identification Methods**:
    - ID Number
    - QR Code
    - Face Recognition *(optional integration)*
- 📊 **Overtime Tracking** – Automatically calculate extra hours worked.

---

## 📦 Requirements

Before you begin, make sure your system meets these requirements:

- **PHP**: >= 8.4 and < 9.0
- **Composer**
- **MySQL** / **MariaDB**
- **Node.js** & **NPM** / **Yarn** (for frontend assets)
- **Git**

Upgrade existing deployments from PHP 8.2 in a staging environment before
switching production. Install PHP 8.4 and the extensions used by the existing
deployment, including `pdo_mysql`; keep the existing MySQL database and PHP 8.2
installation intact for rollback. Run `php8.4 /path/to/composer
check-platform-reqs`, run the application tests, and verify MySQL access under
PHP 8.4. Configure the web server's PHP runtime, scheduler, and long-running
workers to use PHP 8.4 only after testing. Plan for a brief interruption when
switching the web runtime and retain the previous configuration for rollback.
For SQL Server warehouse integration, also install `pdo_sqlsrv` for PHP 8.4
and Microsoft ODBC Driver 18, then run the integration pre-flight checks.

---

## 🚀 Installation

### 1️⃣ Clone the Repository

```bash
  git clone https://github.com/your-username/soja-time-attendance.git
  cd soja-time-attendance
```

###  Install PHP Dependencies

``` bash
    composer install
```

#### Install JavaScript Dependencies

```bash
   npm install && npm run build
   (Or use yarn install && yarn build if you prefer Yarn)
```

#### Configure Environment
Copy .env.example to .env:

```
cp .env.example .env


APP_NAME="Soja Time & Attendance"
APP_URL=http://localhost

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=soja_attendance
DB_USERNAME=root
DB_PASSWORD=secret

```

#### Generate Application Key

```bash
  php artisan key:generate
```

#### Run Migrations

```bash
   php artisan migrate
   (Optional) Seed default data:
```

```bash
   php artisan db:seed
```

### 🏃 Running the Application

##### Start Laravel's development server:

```bash
  php artisan serve
```

##### The application will be available at:

http://127.0.0.1:8000

### Company integrations: warehouse agent

Account Settings > **Integrations** contains the data warehouse integration UI.
Users with the `admin` or `super-admin` role and an organisation can access
**Monitoring** (Overview, Run History, Connection and Documentation).
Only `super-admin` users see **Configuration**, with four steps: Connection,
Schema, Sync settings, and Test & go live. Access is determined by the signed-in
user's roles; there is no role-preview selector.

Configuration is saved per organisation. The SQL service-account password is
encrypted using Laravel's application key, excluded from model serialization,
and never loaded back into the browser. Enter it only in the password field.
Leaving it blank on subsequent saves retains the stored password; the field
clears after every save attempt. Back up `APP_KEY` securely and do not regenerate
it on an existing installation. Use HTTPS and disable application debugging and
request-body capture in production.

#### Setup

1. Run `php artisan migrate` on deployment. The warehouse migration adds
   connection/pre-flight tables plus durable sync runs, batches, attempt logs,
   reconciliation identities to SOJA-TA's existing database. The legacy raw-punch
   table is retained for existing installations but is no longer populated by
   warehouse sync. The source database can remain MySQL. For an existing pre-flight-only
   installation, apply `2026_12_09_090000_create_warehouse_sync_tables.php`.
2. Open **Configuration > Connection** as a `super-admin`. Enter a dedicated SQL
   login, target database, private IPv4 address and TCP port. Database, login and
   schema names must start with a letter and contain only letters, digits and
   underscores, up to 64 characters. Do not use `sa`, `root` or system schemas.
3. For SQL Server, the deployment operator must set
   `WAREHOUSE_ALLOWED_TARGET_CIDRS` to narrow approved private target ranges
   (prefer individual `/32` addresses). An empty list denies all SQL Server
   targets. Configure the Site-to-Site VPN and client firewall separately, enter
   the allowlisted SOJA egress IPs, and confirm provisioning. The application
   records this declaration; it cannot provision or independently certify the
   VPN or firewall.
4. Install `pdo_sqlsrv` and **Microsoft ODBC Driver 18 for SQL Server** on the
   PHP runtime that serves SOJA-TA. The connection explicitly requests ODBC 18,
   encryption and, by default, certificate validation. Install the client's CA in the
   runtime trust store. Supply the certificate DNS name in **TLS certificate
   server name** when connecting by IP. After security approval, a super-admin can
   opt in to **Trust SQL Server certificate without verification** for a specific
   connection. Encryption remains enabled, but the server's identity is not verified;
   the VPN does not replace verification. Saving requires a new pre-flight and
   historical load. See Microsoft's [encryption and certificate guidance](https://learn.microsoft.com/en-us/sql/connect/php/encryption-certificate-validation).
5. Save the settings, then open **Schema** and copy the DBA script. It is
   generated from the **saved** configuration and contains no stored password.
   The client's DBA must create a dedicated login, review/run the script and
   independently audit role inheritance and cross-database access. The script
   creates the target schema, a trigger-free `dw_connection_probe`
   and the delivered `dw_*` business tables. Re-run the updated script on a
   probe-only installation. The script grants table-level DML and SQL Server
   metadata inspection; it does not grant `CREATE TABLE`, `ALTER` or database-owner
   privileges. Business tables use logical relationships,
   not physical foreign keys: a failed parent batch must not prevent subsequent
   independent batches from being attempted. The DBA must not add triggers.
6. Save data-set, batch-size, retry and Alert email settings. Batches default to
   **100**, accept **1-500**, and never upload more than 500 records. Alert email
   is required before starting a load; it receives historical/daily PDF summaries.
   The lookback preference is retained, but is not used to exclude older edits.
7. Open **Test & go live > Run tests**. Tests use saved settings only and run
   synchronously on the SOJA-TA server. Allow sufficient HTTP/proxy request time
   (120 seconds recommended). Use a shared lock-capable cache in a multi-node
   deployment. Save/test/load controls and batch execution share an organisation
   lock. Configuration changes are rejected while a run is active. Tests are
   limited to five attempts per organisation per minute.

The five checks cover TCP reachability, authenticated sign-in, effective
permissions on every delivered table in the configured database, a bounded organisation-scoped source
read, and synthetic probe insert/read/update/delete followed by rollback.
No employee data is written to the target. Source sampling currently reads the
local SOJA database through the in-process export service.
The source check reports whether zero or one sample is available. Permission
checks do not inspect access to unrelated objects in the target database or to
other databases. The DBA must independently audit effective permissions and
ensure delivered tables have no enabled triggers or external side effects.

Results and sanitized failures are retained per configuration version. A failed
check skips dependent checks. Every save invalidates the displayed current
result and requires a new pre-flight. The last five attempts are visible in
configuration; monitoring exposes connection status without credentials.
Passing pre-flight does **not** activate the integration or start historical loading.
Every configuration save disables activation and requires new pre-flight and
historical completion for that configuration version.

#### Historical load, retries and daily sync

1. Select the desired datasets. Punches use saved attendance check-in and
   check-out times and do not require a device connection during warehouse sync.
2. Select **Test & go live > Start load** after pre-flight passes. This records a
   durable run; the scheduler/command processes it independently of the browser.
3. Feeds run in this order: minimal organisation row, departments, locations/sites,
   shifts, employees, employee-shift rosters, location assignments, punches,
   timesheets, leave records/day detail, exceptions. Optional
   feeds follow saved selections. The first seven dependency feeds are required.
4. Source reads use ID keyset cursors (`id > last_id`), a fixed upper ID per feed,
   and bounded projections; no offset pagination or full attendance counts.
   This is an ID horizon, not a transaction snapshot of live source edits.
   Each target transaction must commit and its local acknowledgement must be
   saved before another batch/request is sent.
5. A failed batch is retried using the configured number of **additional**
   attempts and wait in minutes. Every attempt has a persisted result and
   sanitised reason. After exhaustion, its cursor range and encrypted snapshot
   remain available; later batches continue, but the run finishes **partial**,
   never complete. Source extraction failures with unknown ranges skip the
   affected feed rather than inventing a next cursor.
6. Use **Monitoring > Run History > Retry failed run** to replay the latest
   partial run's failed batches in dependency order. Existing attempts remain.
   Upload retries re-read the identified source records so a stale snapshot does
   not overwrite a later source edit. Idempotent source-identity upserts also
   recover a target commit whose local acknowledgement was interrupted.
7. Nightly and manual daily sync remain blocked until **all** historical batches
   succeed. Super-admins can then **Activate** or **Pause nightly sync**. Normal
   admins can run manual daily sync and retry failed runs, but cannot configure,
   start historical loading, or activate the integration. A newer run prevents
   replaying an older run into a newer target state.

Target primary keys are `(organization_id, source_id)`. Existing IDs are updated,
not duplicated; only new IDs are inserted. Each daily run cursor-sweeps all
eligible source history, including old dates, to catch edits and hard deletions
without relying on incomplete model-event hooks or a short lookback. Bounded
target hash reads suppress unchanged writes. SQL Server statements are split
below its 2,100-parameter ceiling, even for a 500-record transaction.

After **every** source/export batch succeeds, reconciliation removes previously
managed rows that are no longer eligible, in reverse feed order. Any failed
source/export batch prevents the removal phase. Removal candidates are rechecked
against the live source to avoid deleting a record restored during the sweep.
Soft/hard-deleted employees and their dependent exports disappear; deactivated
employees remain with `active=false`. Cancelled leaves/day detail disappear;
other leave statuses are preserved. Unmanaged target rows and unselected
optional feeds are not automatically purged.

**Agreed source semantics**

- **Timesheets are exported as recorded attendance**, without an approval flag,
  approval claim, or approval filter. This intentionally replaces the initial
  approved-only specification; there is no timesheet approval workflow in this
  source application.
- Punches are derived from saved attendance check-in and check-out timestamps;
  they are not raw device events and may include manually recorded attendance.
  Their stable source IDs are attendance ID * 2 - 1 for check-in and * 2 for
  check-out. Device identity, vendor log ID, PIN, and vendor state are null.
  Missing timestamps produce no event. Warehouse sync never connects to devices.
  Existing managed raw-punch rows are replaced or removed during successful
  reconciliation, so downstream consumers must account for the identity change.
- Locations/sites are the source `work_locations`. Rosters are actual
  `employee_shifts` and recurring shift patterns, not fabricated dated rosters.
  Exceptions preserve source late/early flags; missed punches apply to expected
  attendance statuses, not leave/off-shift rows.

#### Scheduler and summary email deployment

Run Laravel's scheduler once per minute using the deployment's normal PHP user:

```cron
* * * * * cd /path/to/soja_ta && php artisan schedule:run >> /dev/null 2>&1
```

`warehouse:sync` creates at most one scheduled daily run per organisation/EAT date
at **00:00 Africa/Nairobi**, only when enabled and historically complete.
`warehouse:process` runs each minute, processes serial batches within a bounded
invocation, and sends pending report emails. Checkpoints survive worker exits;
restart the command to continue. No separate queue worker is required for this
agent. On multiple application nodes, use a shared lock-capable cache and a
correctly coordinated scheduler.

Manual operational commands (after using authorised UI controls to create runs):

```bash
php artisan warehouse:process
php artisan warehouse:process --batches=500
php artisan schedule:list
```

`--batches` limits batch/state transitions per invocation (1-1000), not records
per batch; the configured record cap remains 500. Long vendor/target requests
may extend an invocation beyond its soft 45-second work budget.

Configure Laravel's existing `MAIL_*` transport and verify delivery in the actual
deployment. Log/array mailers, including non-delivering failover transports,
are reported as delivery failures rather than falsely marked sent.
One summary PDF is sent to the run's saved **Alert email** when
historical loading finishes (including partial failures), then after each
daily/manual run. A replay produces an updated outcome report. PDFs read only
persisted feed counters and up to 20 recent retry failures, never the attendance
tables. Full batch/attempt history stays in the source database. Counts represent
acknowledgements, not separately recounted source/warehouse totals; an uncertain
commit replay may be counted as unchanged.

Mail/PDF delivery failures use the saved retry policy, are logged, and remain
visible in Monitoring; **Retry PDF email** requeues an exhausted delivery.
SMTP delivery is at-least-once if a process exits after sending but before
recording success. No business records or credentials are attached to the PDF.
Successful batch payload snapshots are cleared; failed snapshots are encrypted
with `APP_KEY` for recovery. Plan retention/backups for raw history and run logs.

#### Data dictionary, sample queries and export API

Monitoring > **Documentation** shows all delivered columns, sample SQL Server
queries, and a downloadable text data dictionary. `synced_at` is the last actual
target write, not the last unchanged verification; freshness is shown by the
last successful run. No biometric templates, credentials, leave reasons or
emergency contacts are exported.

The in-process agent and the read-only HTTP export share the same source
projection/scoping service. An external API consumer can use:

```http
GET /api/warehouse/export/employees?limit=100
Authorization: Bearer <Sanctum token>
```

Requires an organisation-scoped `admin`/`super-admin` and token ability
`warehouse:read` (or `*`); other roles/scopes are rejected. Dataset keys are
`organization`, `departments`, `locations`, `shifts`, `employees`, `rosters`,
`assignments`, `punches`, `timesheets`, `leaves`, `leave_days`, `exceptions`.
Responses contain `data`, `next_cursor`, `snapshot_upper_id`, `batch_size`;
default limit is 100, maximum 500. Pass the opaque `next_cursor` unchanged in
the next request, after acknowledging the current page; `null` means completion.
Cursors are encrypted/authenticated and bound to organisation, dataset and ID
horizon; altering or reusing one across feeds/tenants is rejected. Responses
are non-cacheable; the endpoint is throttled to 120 requests/minute.

#### Local MySQL mock (including XAMPP / `/opt/lampp`)

For development only, set `WAREHOUSE_ALLOW_MYSQL_MOCK=true` in the local
environment and clear/rebuild the configuration cache if used. This option is
rejected outside `local`, `development` and `testing` environments, even if set.
Select **Local MySQL mock** as the target engine and use:

- Host `127.0.0.1`, the local MySQL TCP port (normally `3306`).
- A **separate** database named `soja_warehouse_mock_<suffix>`, never SOJA-TA's
  application database, and a new dedicated service account.
- The generated **MySQL** DBA script, with a strong password substituted by the
  local DBA. Use the same password in the connection form. The probe table must
  be InnoDB. The SQL Server schema field does not create a MySQL schema.

Save, provision using the script, and run tests. Successful results are labelled
**Local mock passed**, never SQL Server/VPN-ready. Mock tests do not validate
SQL Server SQL syntax, TLS certificates, VPN routing or the production firewall.
Always re-test the SQL Server path from the deployment server before proceeding.
There is no automatic SQL Server-to-MySQL fallback.

Focused tests:

```bash
php artisan test --compact tests/Unit/CompanyIntegrationsViewTest.php tests/Unit/WarehouseTargetTest.php tests/Unit/WarehouseSyncTest.php
```

Opt-in smoke tests use the local MySQL credentials already configured in
SOJA-TA to create a uniquely named disposable database/account, exercises the
generated mock script and real pre-flight, verify authentication/permission
failures, rollback, 500-record loads, old edits, deletions and duplicate-free
daily upserts, then drop only those test resources. The configured
MySQL account needs local DBA provisioning privileges. Application tables are
not used as the target or modified by this test:

```bash
WAREHOUSE_MYSQL_SMOKE=true php artisan test --compact tests/Unit/CompanyIntegrationsViewTest.php tests/Unit/WarehouseTargetTest.php tests/Unit/WarehouseSyncTest.php
```

Local MySQL and HTTP fakes do not certify SQL Server SQL execution, VPN/TLS,
device history availability or real SMTP delivery. Provision and test the actual
client infrastructure before activating a production integration.

### ElevateHR leave webhook

1. Deploy the code and run `php artisan migrate`. The migration adds decimal
   `leaves.num_of_days`, backfills existing calendar-day durations, and adds
   organisation-scoped leave types and webhook reference/day-detail columns.
2. Set `APP_URL` to the public **HTTPS** address.
3. Grant `manage-elevate-callback` to the appropriate user role under Account
   Settings > Access & Security > User Roles & Permissions. The migration registers
   the permission without granting it to existing roles.
4. Open Account Settings > Access & Security > **ElevateHR Webhook** (next to QR
   Token Management) and choose **Generate webhook**, then **Copy URL**.
   Alternatively, run `php artisan elevatehr:leave-webhook <organisation-id>`.
   Copy the generated URL into that organisation's ElevateHR **Webhook URL**, save
   it, enable the webhook, and save again.

The endpoint is `POST /api/webhooks/elevatehr/leave/{organization}?token=...`.
Each organisation has its own randomly generated token; only its SHA-256 hash is
stored. Running the command again immediately rotates that organisation's token.
The **Replace webhook** action does the same: replacement is atomic, leaving one
active URL and permanently invalidating all older URLs. The URL is shown only
immediately after generation; it cannot be recovered after leaving/reloading the
page. If lost, generate a replacement and update ElevateHR.
The tab shows the 10 most recent generations, including their creator, generation
time, status, and replacement/revocation time; older audit records are retained.
Command-line generations are labelled accordingly. Existing tokens are imported
as legacy records with an unknown creator and the setting's last-updated time.
Missing/invalid credentials are rejected with HTTP 403. JSON validation,
a 256 KiB body limit, and a 120-request/minute/IP rate limit are also enforced.
Configure a matching body limit at the reverse proxy.

#### Webhook monitoring and failure alerts

Run `php artisan migrate` to create `failed_elevate_webhooks` and
`elevate_webhook_daily_stats`. On the same **ElevateHR Webhook** settings page:

- View today's and overall received/failed totals, daily totals for the latest
  30 days with deliveries, and the five most recent failure causes.
- Set a daily failure threshold, up to 20 notification email addresses, and
  either one email per day or repeat alerts at threshold multiples.
- Save alert settings independently of webhook generation; leaving recipients
  empty disables email alerts. The default threshold is 10 failures.

Counts are per organisation, use the application's timezone, and start when
monitoring is deployed (no historical backfill). Every delivery counts, including
successful duplicates, authentication rejections, rate-limited requests, invalid
payloads, and processing failures. Failed deliveries count only once, including
validation exceptions and rolled-back leave transactions. Daily records are
retained and summed for overall totals. Failures for nonexistent organisation
IDs are retained for operators but are not shown to other organisations.

Failure records retain source IP, HTTP status, a cause, and field validation
errors. For requests that pass token, size and JSON content-type checks, the
original request body is stored verbatim in `failed_elevate_webhooks.elevate_request_data`,
including leave days and event sequence. Bodies with invalid UTF-8 are stored
as base64, indicated by `elevate_request_data_encoding` in metadata. Previously
stored `payload` and `payload_base64` metadata are copied into the new column by
the migration. The five latest failures are visible to users with
`manage-elevate-callback` for their organisation; older records remain in the
database for reconciliation. Request URLs, query tokens and headers are not
stored. Authentication, rate-limit, size and content-type rejections do not
retain the body. Treat stored payloads as sensitive employee data and restrict
database access accordingly. Existing records cannot be backfilled. Unexpected
server errors have a generic cause; use application error logs for technical diagnostics.
Employee lookup failures also retain metadata containing the attempted
`ad_employee_id`, the supplied employee name, and matching employees' internal
IDs, names, and emails (an empty list when no employee matches). Run
`php artisan migrate` before deploying the updated webhook.
Requests rejected before Laravel's route middleware (for example by the proxy,
PHP body limits, maintenance mode, or unmatched routes) cannot be counted here.

Configure a working Laravel mail transport and run `php artisan queue:work` in
production. Alert jobs retry failed delivery three times with a 60-second
backoff; inspect/retry exhausted jobs using Laravel's failed-job tooling.
Alerts are deduplicated against each day's stored notification count; when
workers lag, a single email can summarize multiple crossed thresholds. Mail
transport failures do not change webhook outcomes. Settings changes apply to
the next failure or pending alert job; saving alone does not send an alert.

Set `ELEVATEHR_WEBHOOK_ALLOWED_IPS` to a comma-separated list of ElevateHR
source IP addresses or CIDR ranges. Requests outside the list are rejected with
HTTP 403 and logged with their source IP and organisation ID. An unset or empty
list denies all webhook requests. If the application is behind a reverse proxy,
configure Laravel to trust only that proxy so `$request->ip()` resolves the
verified client IP; do not trust arbitrary forwarded-IP headers.

**Security limitation:** ElevateHR supplies no signature, authentication headers,
or published source IPs in the supplied contract. The secret URL is a bearer
credential, not proof that ElevateHR sent a request. Keep it out of access logs,
APM/error reports, screenshots, and source control; redact the `token` query
parameter at the proxy and in monitoring. Do not enable this endpoint over HTTP.
Origin/Referer headers are not trusted as sender authentication. Stronger sender
verification would require provider-supported signatures or verified source IPs.

Processing follows the existing `leaves` record format:

- `leave.employee_number` matches `employees.ad_employee_id`, **not** the internal
  employee ID or `id_number`. This is a string of up to 255 characters, supporting
  alphanumeric IDs and leading zeros. Exactly one employee must match within
  the organisation in the URL, excluding deleted employees and system users.
  Zero or multiple matches return HTTP 422 and record the reason and lookup
  metadata without creating or changing leave. `leaves.employee_id` still stores
  the matched employee's internal ID.
- `leave.approved` creates or updates an **approved** leave. Names are matched
  case-insensitively against the organisation's saved and built-in leave types;
  unknown names are created and become available in the existing UI/API lists.
- `leave.partial_recall` replaces the same leave's remaining dates/day details
  and decimal duration, keeping it approved. The supplied `days` and `total_days`
  are interpreted as the **remaining leave snapshot**, not days to subtract
  (consistent with the supplied example). Half-days and gaps are retained.
- `leave.recalled` marks the record **cancelled**, clears its remaining days and
  expected resumption, sets the duration to zero, and records `cancelled_at`.
- An organisation plus `leave_reference` identifies the same leave across events.
  A sequence no newer than the saved sequence is acknowledged without changing
  it. This makes retries and out-of-order deliveries safe. A recall arriving
  before approval creates the latest snapshot so an older approval cannot revive it.
- Successful/duplicate deliveries return HTTP 200 after the database transaction
  commits. Unknown employees/invalid data return HTTP 422; database failures
  remain errors so ElevateHR can retry. Only the three documented event types
  are accepted.

Per-day details drive leave report totals and prevent recalled gaps/holidays
from being marked as leave by the attendance seeder. Existing attendance uses a
single daily `on_leave` status; this integration does not introduce half-day
attendance statuses or rewrite historical attendance/punches. Half-day amounts
are retained in leave records and reports. Leave totaling less than one day
(`num_of_days`, supplied as `leave.total_days`, not `leave.days.*.hours`) does not
block API check-in or biometric punch processing and is not seeded as a full-day
`on_leave` absence. Full-day or longer leave and off-shift/sick-off restrictions
remain unchanged. Existing manual leave entry remains
whole-day based.

Focused tests (fixtures isolate this feature from historical migrations):

By default, the tests use an in-memory SQLite database and require PDO SQLite.
Alternatively, create a separate **empty, disposable MySQL database** whose name
ends in `_test` or `_testing`, copy `.env.testing.example` to `.env.testing`, and
fill in the `ELEVATEHR_TEST_DB_*` connection settings. Do not use the application
database: tests delete all tables in this disposable database after each test.
`ELEVATEHR_TEST_DB_RESET=true` explicitly enables this cleanup; the suite refuses
to start against a nonempty database. The test account needs schema/table
creation and deletion privileges within that database, not server-wide privileges.
Generate a test application key with `php artisan key:generate --env=testing`.
The local `.env.testing` file is gitignored. Then run the same focused command:

```bash
php artisan test tests/Unit/ElevateHrLeaveWebhookTest.php tests/Unit/ElevateHrWebhookAlertPolicyTest.php
```

Alert threshold logic can also be tested without any database:

```bash
php artisan test tests/Unit/ElevateHrWebhookAlertPolicyTest.php
```

For the related attendance regression tests (which still require PDO SQLite):

```bash
php artisan test tests/Unit/AttendanceSeederMultiShiftWindowTest.php
```

### 📜 License

This project is licensed under the MIT License – you are free to use, modify, and distribute it.

### 🤝 Contributing

Fork the project.

Create a new branch:

```bash
  git checkout -b feature/amazing-feature
  Commit your changes:
```

```bash
  git commit -m "Add amazing feature"
  git push origin feature/amazing-feature
```
