<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WarehouseConfiguration
{
    public function form(?WarehouseConnection $connection = null): array
    {
        return [
            'driver' => $connection?->driver ?? 'sqlsrv',
            'host' => $connection?->host ?? '',
            'port' => $connection?->port ?? 1433,
            'database' => $connection?->database ?? '',
            'username' => $connection?->username ?? '',
            'schema_name' => $connection?->schema_name ?? 'soja_ta',
            'tls_server_name' => $connection?->tls_server_name ?? '',
            'trust_server_certificate' => $connection?->trustsServerCertificate() ?? false,
            'source_ips' => implode(', ', $connection?->source_ips ?? []),
            'vpn_confirmed' => $connection?->vpn_confirmed ?? false,
            'datasets' => $connection?->settings['datasets'] ?? array_keys(WarehouseConnection::DATASETS),
            'lookback_days' => $connection?->settings['lookback_days'] ?? 3,
            'retry_attempts' => $connection?->settings['retry_attempts'] ?? 3,
            'retry_wait_minutes' => $connection?->settings['retry_wait_minutes'] ?? 15,
            'alert_email' => implode(', ', $connection?->settings['alert_emails']
                ?? array_filter([$connection?->settings['alert_email'] ?? ''])),
            'batch_size' => $connection?->settings['batch_size'] ?? 100,
        ];
    }

    public function save(int $organizationId, array $form, #[\SensitiveParameter] string $password): WarehouseConnection
    {
        Validator::make($form, ['source_ips' => ['present', 'string', 'max:2048']])->validate();
        $form['source_ips'] = preg_split('/[\s,;]+/', $form['source_ips'], -1, PREG_SPLIT_NO_EMPTY);
        $form['alert_emails'] = preg_split('/[\s,;]+/', (string) ($form['alert_email'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $data = Validator::make($form, [
            'driver' => ['required', Rule::in(WarehouseConnection::allowsMysqlMock() ? ['sqlsrv', 'mysql_mock'] : ['sqlsrv'])],
            'host' => ['required', 'ipv4'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'database' => ['required', 'regex:/^[A-Za-z][A-Za-z0-9_]{0,63}$/D'],
            'username' => ['required', 'regex:/^[A-Za-z][A-Za-z0-9_]{0,63}$/D'],
            'schema_name' => ['required', 'regex:/^[A-Za-z][A-Za-z0-9_]{0,63}$/D'],
            'tls_server_name' => ['nullable', 'string', 'max:253', 'regex:/^[A-Za-z0-9]+(?:[.-][A-Za-z0-9]+)*$/D'],
            'trust_server_certificate' => ['required', 'boolean'],
            'source_ips' => ['required_if:driver,sqlsrv', 'array', 'max:20'],
            'source_ips.*' => ['ip'],
            'vpn_confirmed' => ['required', 'boolean', 'accepted_if:driver,sqlsrv'],
            'datasets' => ['required', 'array', 'min:3', 'max:7'],
            'datasets.*' => ['required', 'distinct', Rule::in(array_keys(WarehouseConnection::DATASETS))],
            'lookback_days' => ['required', 'integer', Rule::in([1, 3, 7])],
            'retry_attempts' => ['required', 'integer', 'between:0,10'],
            'retry_wait_minutes' => ['required', 'integer', 'between:1,1440'],
            'alert_emails' => ['nullable', 'array', 'max:20'],
            'alert_emails.*' => ['required', 'email:rfc', 'max:254', 'distinct'],
            'batch_size' => ['required', 'integer', 'between:1,500'],
        ])->validate();

        if (array_diff(['employees', 'organisation', 'shifts'], $data['datasets']) !== []) {
            throw ValidationException::withMessages(['datasets' => 'Employees, organisation and shifts are required data sets.']);
        }

        return DB::transaction(function () use ($organizationId, $data, $password) {
            $connection = WarehouseConnection::where('organization_id', $organizationId)->lockForUpdate()->first()
                ?? new WarehouseConnection(['organization_id' => $organizationId]);
            if ($connection->exists && $connection->syncRuns()->where('status', 'running')->exists()) {
                throw ValidationException::withMessages(['operation' => 'Wait for the active warehouse run to finish before changing its configuration.']);
            }
            Validator::make(['password' => $password], [
                'password' => [$connection->exists ? 'nullable' : 'required', 'string', 'max:1024'],
            ])->validate();
            $connection->fill([
                'configuration_version' => (string) Str::uuid(),
                'driver' => $data['driver'],
                'host' => $data['host'],
                'port' => $data['port'],
                'database' => $data['database'],
                'username' => $data['username'],
                'schema_name' => $data['schema_name'],
                'tls_server_name' => ($data['tls_server_name'] ?? '') ?: null,
                'source_ips' => array_values(array_unique($data['source_ips'])),
                'vpn_confirmed' => $data['vpn_confirmed'],
                'enabled' => false,
                'settings' => [
                    'trust_server_certificate' => (bool) $data['trust_server_certificate'],
                    'datasets' => $data['datasets'],
                    'lookback_days' => (int) $data['lookback_days'],
                    'retry_attempts' => (int) $data['retry_attempts'],
                    'retry_wait_minutes' => (int) $data['retry_wait_minutes'],
                    'alert_email' => $data['alert_emails'][0] ?? null,
                    'alert_emails' => array_values($data['alert_emails'] ?? []),
                    'batch_size' => (int) $data['batch_size'],
                    'schedule' => '00:00',
                    'timezone' => 'Africa/Nairobi',
                    'deletion_policy' => 'remove',
                ],
            ]);
            try {
                app(WarehouseTarget::class)->assertAllowed($connection);
            } catch (WarehouseCheckFailed $exception) {
                throw ValidationException::withMessages(['host' => $exception->getMessage()]);
            }
            if ($password !== '') {
                $connection->password = $password;
            }
            $connection->save();

            return $connection;
        });
    }
}
