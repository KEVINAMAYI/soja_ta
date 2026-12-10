<?php

namespace App\Services\Warehouse;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use PDOException;
use Throwable;

class WarehouseFailure
{
    public static function reason(Throwable $exception): string
    {
        if ($exception instanceof WarehouseCheckFailed) {
            return $exception->getMessage();
        }
        if ($exception instanceof DecryptException) {
            return 'Stored warehouse credentials or a batch snapshot could not be decrypted. Check APP_KEY and re-enter credentials if needed.';
        }
        if ($exception instanceof ConnectionException) {
            return 'The ZKTeko request timed out or its network connection failed.';
        }
        if ($exception instanceof PDOException) {
            $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $category = match (substr($state, 0, 2)) {
                '08' => 'Database connectivity failed',
                '23' => 'A database integrity constraint rejected the batch',
                '40' => 'A database deadlock or serialization conflict interrupted the batch',
                '42' => 'Database schema, syntax or permissions rejected the operation',
                default => 'A source/target database operation failed',
            };
            $state = preg_match('/^[A-Z0-9]{5}$/D', $state) ? ' (SQLSTATE '.$state.')' : '';

            return $category.$state.'. Check connectivity, schema, constraints and service-account grants.';
        }

        return 'The report could not be generated or delivered. Check application mail/PDF configuration and server logs.';
    }
}
