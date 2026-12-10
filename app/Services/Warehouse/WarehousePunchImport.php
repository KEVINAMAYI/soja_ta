<?php

namespace App\Services\Warehouse;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class WarehousePunchImport
{
    public function devices(int $organizationId): array
    {
        $organization = DB::table('organizations')->where('id', $organizationId)
            ->first(['zkbio_enabled', 'zkbio_base_url', 'zkbio_access_token', 'zkbio_device_sn']);
        if (! $organization?->zkbio_enabled || ! $organization->zkbio_base_url || ! $organization->zkbio_access_token) {
            throw new WarehouseCheckFailed('Configure this organisation\'s ZKTeko connection before importing raw punches.');
        }
        $devices = array_values(array_unique(array_filter(array_map('trim', explode(',', $organization->zkbio_device_sn ?? '')))));
        if ($devices === [] || count($devices) > 100) {
            throw new WarehouseCheckFailed('Configure between 1 and 100 ZKTeko device serial numbers for this organisation.');
        }
        foreach ($devices as $device) {
            if (! preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $device)) {
                throw new WarehouseCheckFailed('A configured ZKTeko device serial number has an invalid format.');
            }
        }

        return $devices;
    }

    public function fetch(int $organizationId, string $device, int $page, int $limit, string $end): array
    {
        if ($page < 1 || $limit < 1 || $limit > 500 || ! in_array($device, $this->devices($organizationId), true)) {
            throw new WarehouseCheckFailed('The raw-punch request does not match the organisation or batch bounds.');
        }
        $organization = DB::table('organizations')->where('id', $organizationId)->first(['zkbio_base_url', 'zkbio_access_token']);
        $response = Http::timeout(15)->connectTimeout(5)->get(
            rtrim($organization->zkbio_base_url, '/').'/api/transaction/device/'.$device,
            ['access_token' => $organization->zkbio_access_token, 'pageNo' => $page, 'pageSize' => $limit, 'endDate' => $end]
        );
        if (! $response->successful()) {
            throw new WarehouseCheckFailed('The ZKTeko transaction request failed (HTTP '.$response->status().').');
        }
        $body = $response->json();
        if (! is_array($body) || (string) ($body['code'] ?? '') !== '0'
            || ! is_array($body['data'] ?? null) || ! array_is_list($body['data']) || count($body['data']) > $limit) {
            throw new WarehouseCheckFailed('ZKTeko returned an unsuccessful or malformed transaction page; it was not treated as an empty page.');
        }
        $transactions = $body['data'];
        $pins = [];
        foreach ($transactions as $transaction) {
            if (! is_array($transaction)) {
                throw new WarehouseCheckFailed('ZKTeko returned a malformed transaction record.');
            }
            if (isset($transaction['pin']) && is_scalar($transaction['pin'])) {
                $pins[] = (string) $transaction['pin'];
            }
        }
        $members = DB::table('employees')->where('organization_id', $organizationId)
            ->whereNull('deleted_at')->where('is_system_user', false)->whereIn('zkbio_pin', $pins)->pluck('id', 'zkbio_pin')->all();
        $rows = [];
        $unmapped = 0;
        foreach ($transactions as $transaction) {
            $logId = $transaction['logId'] ?? null;
            if ($logId !== null && ! is_string($logId) && ! is_int($logId)) {
                throw new WarehouseCheckFailed('A ZKTeko transaction has an invalid event identity.');
            }
            if ((string) $logId === '-1') {
                continue;
            }
            $eventType = $transaction['eventNo'] ?? null;
            if ((! is_int($eventType) && ! is_string($eventType)) || ! preg_match('/^-?\d+$/D', (string) $eventType)) {
                throw new WarehouseCheckFailed('A ZKTeko transaction is missing a valid event type; the page was not treated as empty.');
            }
            if ((int) $eventType !== 0) {
                continue;
            }
            $rawPin = $transaction['pin'] ?? null;
            if ($rawPin !== null && ! is_string($rawPin) && ! is_int($rawPin)) {
                throw new WarehouseCheckFailed('A ZKTeko transaction has an invalid employee PIN.');
            }
            $pin = (string) $rawPin;
            if (! array_key_exists($pin, $members)) {
                $unmapped++;

                continue;
            }
            if ((! is_string($logId) && ! is_int($logId)) || (string) $logId === '' || strlen((string) $logId) > 100
                || strlen($pin) > 64 || ! is_string($transaction['eventTime'] ?? null)
                || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})?$/D', $transaction['eventTime'])) {
                throw new WarehouseCheckFailed('A ZKTeko punch is missing a valid identity or event timestamp.');
            }
            $date = date_parse($transaction['eventTime']);
            if ($date['warning_count'] !== 0 || $date['error_count'] !== 0) {
                throw new WarehouseCheckFailed('A ZKTeko punch has an invalid event timestamp.');
            }
            try {
                $eventTime = Carbon::parse($transaction['eventTime'], 'Africa/Nairobi')->timezone('Africa/Nairobi')->format('Y-m-d H:i:s');
            } catch (InvalidFormatException $exception) {
                throw new WarehouseCheckFailed('A ZKTeko punch has an invalid event timestamp.', previous: $exception);
            }
            $state = array_intersect_key($transaction, array_flip(['inOutState', 'attState', 'verifyMode']));
            $direction = $transaction['direction'] ?? null;
            $rows[] = [
                'organization_id' => $organizationId, 'employee_id' => (int) $members[$pin],
                'device_sn' => $device, 'vendor_log_id' => (string) $logId,
                'pin' => $pin, 'event_time' => $eventTime, 'event_no' => 0,
                'direction' => in_array($direction, ['in', 'out', 'check_in', 'check_out'], true) ? $direction : null,
                'vendor_state' => $state === [] ? null : json_encode($state, JSON_THROW_ON_ERROR),
            ];
        }
        DB::transaction(function () use ($rows, $organizationId, $device) {
            $existing = DB::table('warehouse_raw_punches')->where('organization_id', $organizationId)
                ->where('device_sn', $device)->whereIn('vendor_log_id', array_column($rows, 'vendor_log_id'))
                ->get()->keyBy('vendor_log_id');
            $changed = [];
            foreach ($rows as $row) {
                $previous = $existing->get($row['vendor_log_id']);
                if ($previous && $previous->pin === $row['pin']) {
                    // Reusing a PIN must not reassign an already captured event.
                    $row['employee_id'] = (int) $previous->employee_id;
                }
                if ($previous && collect($row)->every(fn ($value, $key) => $value === $previous->$key || (string) $previous->$key === (string) $value)) {
                    continue;
                }
                $changed[] = $row + ['created_at' => now(), 'updated_at' => now()];
            }
            if ($changed !== []) {
                DB::table('warehouse_raw_punches')->upsert($changed, ['organization_id', 'device_sn', 'vendor_log_id'],
                    ['employee_id', 'pin', 'event_time', 'event_no', 'direction', 'vendor_state', 'updated_at']);
            }
        });

        return [
            'raw_imported' => count($rows), 'raw_unmapped' => $unmapped, 'more' => count($transactions) === $limit,
            'fingerprint' => hash('sha256', json_encode($transactions, JSON_THROW_ON_ERROR)),
        ];
    }
}
