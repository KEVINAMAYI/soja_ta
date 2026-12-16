<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;
use App\Models\WarehousePreflightRun;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;

class WarehousePreflight
{
    public const CHECKS = [
        'network' => 'Network path reachable',
        'login' => 'Sign in with service account',
        'permissions' => 'Write limited to schema',
        'source' => 'Extract sample from SOJA T&A',
        'rollback' => 'Load and roll back a test batch',
    ];

    public function __construct(protected WarehouseTarget $target) {}

    public function run(WarehouseConnection $connection, int $userId): WarehousePreflightRun
    {
        $checks = [];
        foreach (self::CHECKS as $key => $label) {
            $checks[$key] = ['label' => $label, 'status' => 'pending', 'message' => 'Not run.'];
        }
        $run = $connection->preflightRuns()->create([
            'configuration_version' => $connection->configuration_version,
            'created_by' => $userId,
            'is_mock' => $connection->driver === 'mysql_mock',
            'status' => 'running',
            'checks' => $checks,
            'started_at' => now(),
        ]);
        $pdo = null;
        $failed = false;
        try {
            foreach (self::CHECKS as $key => $label) {
                if ($failed) {
                    $checks[$key] = ['label' => $label, 'status' => 'skipped', 'message' => 'A prerequisite check failed.'];

                    continue;
                }
                try {
                    switch ($key) {
                        case 'network':
                            $message = $this->network($connection);
                            break;
                        case 'login':
                            $pdo = $this->target->connect($connection);
                            $message = match (true) {
                                $connection->driver === 'mysql_mock' => 'Local MySQL mock sign-in succeeded. SQL Server TLS is not tested.',
                                $connection->trustsServerCertificate() => 'SQL Server sign-in succeeded with encryption, but server certificate verification is disabled.',
                                default => 'SQL Server sign-in succeeded with encryption and certificate verification enabled.',
                            };
                            break;
                        case 'permissions':
                            $this->target->checkPermissions($pdo, $connection);
                            $message = 'Delivered warehouse-table DML permissions checked; no excess access detected by the configured-database checks. DBA audit is still required.';
                            break;
                        case 'source':
                            $message = $this->sourceSample($connection);
                            break;
                        case 'rollback':
                            $this->target->testRollback($pdo, $connection, (string) Str::uuid());
                            $message = 'Synthetic insert/read/update/delete verified. Rollback verified: no probe row remains.';
                            break;
                    }
                    $checks[$key] = ['label' => $label, 'status' => 'passed', 'message' => $message];
                } catch (WarehouseCheckFailed|PDOException|DecryptException $exception) {
                    $failed = true;
                    $checks[$key] = [
                        'label' => $label,
                        'status' => 'failed',
                        'message' => $exception instanceof WarehouseCheckFailed
                            ? $exception->getMessage()
                            : ($exception instanceof DecryptException
                                ? 'Stored credentials could not be decrypted. Re-enter the password and check the application encryption key.'
                                : match ($key) {
                                    'login' => 'Database sign-in failed. Check the service credentials, certificate trust and server availability.',
                                    'permissions' => 'Permission inspection failed. Ask the DBA to provision all delivered tables and check their grants and metadata visibility.',
                                    'source' => 'The SOJA source read failed. Check the source database connection and employee schema.',
                                    default => 'The probe write or rollback failed. Ask the DBA to inspect the dedicated probe table before retrying.',
                                }),
                    ];
                    Log::warning('Warehouse pre-flight check failed', [
                        'organization_id' => $connection->organization_id,
                        'run_id' => $run->id,
                        'check' => $key,
                        'exception_type' => $exception::class,
                    ]);
                }
                $run->update(['checks' => $checks]);
            }
            $run->update(['status' => $failed ? 'failed' : 'passed', 'checks' => $checks, 'finished_at' => now()]);
        } finally {
            $pdo = null;
            if ($run->finished_at === null) {
                $run->update(['status' => 'failed', 'finished_at' => now()]);
            }
        }

        return $run;
    }

    protected function network(WarehouseConnection $connection): string
    {
        $this->target->checkNetwork($connection);

        return $connection->driver === 'mysql_mock'
            ? 'Local MySQL TCP port reached. VPN and production firewall are not tested.'
            : 'SQL Server TCP port reached. This does not independently verify the VPN tunnel or firewall rules.';
    }

    protected function sourceSample(WarehouseConnection $connection): string
    {
        $sample = DB::table('employees')->where('organization_id', $connection->organization_id)
            ->whereNull('deleted_at')->where('is_system_user', false)->select('id')->limit(1)->get();

        return 'Organisation-scoped source read succeeded ('.$sample->count().' sample record). No employee data is sent to the probe table.';
    }
}
