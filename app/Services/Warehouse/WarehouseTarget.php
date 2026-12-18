<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;
use PDO;
use Symfony\Component\HttpFoundation\IpUtils;

class WarehouseTarget
{
    public function assertIdentifiers(WarehouseConnection $connection): void
    {
        foreach (['database', 'username', 'schema_name'] as $field) {
            if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $connection->$field)) {
                throw new WarehouseCheckFailed('Database, SQL login and schema must be simple identifiers of up to 64 characters.');
            }
        }
        if (in_array(strtolower($connection->username), ['sa', 'root', 'dbo', 'guest'], true)
            || in_array(strtolower($connection->schema_name), ['dbo', 'sys', 'guest', 'information_schema'], true)) {
            throw new WarehouseCheckFailed('Use a dedicated service account and a non-system schema.');
        }
        if ($connection->port < 1 || $connection->port > 65535) {
            throw new WarehouseCheckFailed('The database port must be between 1 and 65535.');
        }
        if ($connection->tls_server_name !== null && $connection->tls_server_name !== ''
            && ! preg_match('/^(?=.{1,253}$)[A-Za-z0-9]+(?:[.-][A-Za-z0-9]+)*$/D', $connection->tls_server_name)) {
            throw new WarehouseCheckFailed('The TLS certificate server name must be a hostname without connection-string options.');
        }
    }

    public function assertAllowed(WarehouseConnection $connection): void
    {
        $this->assertIdentifiers($connection);
        if ($connection->driver === 'mysql_mock') {
            if (! WarehouseConnection::allowsMysqlMock() || $connection->host !== '127.0.0.1'
                || ! preg_match('/^soja_warehouse_mock_[a-z0-9_]{1,44}$/D', $connection->database)
                || $connection->database === config('database.connections.'.config('database.default').'.database')) {
                throw new WarehouseCheckFailed('Local MySQL mocks require explicit enablement, 127.0.0.1 and a separate soja_warehouse_mock_* database.');
            }

            return;
        }
        if ($connection->driver !== 'sqlsrv'
            || ! filter_var($connection->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || ! IpUtils::checkIp($connection->host, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'])
            || ! IpUtils::checkIp($connection->host, config('warehouse.allowed_target_cidrs', []))) {

            // log the disallowed connection attempt for auditing purposes and the details rejected
            logger()->warning('Disallowed SQL Server connection attempt.', [
                'host' => $connection->host,
                'port' => $connection->port,
                'database' => $connection->database,
                'source_ips' => $connection->source_ips,
            ]);
            throw new WarehouseCheckFailed('SQL Server requires a private IPv4 address in the operator-configured WAREHOUSE_ALLOWED_TARGET_CIDRS allowlist.');
        }
        if (! $connection->vpn_confirmed || empty($connection->source_ips)) {
            throw new WarehouseCheckFailed('Confirm VPN provisioning and record the firewall-allowlisted source IPs before testing SQL Server.');
        }
        foreach ($connection->source_ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new WarehouseCheckFailed('Each allowlisted source address must be a valid IP address.');
            }
        }
    }

    public function checkNetwork(WarehouseConnection $connection): void
    {
        $this->assertAllowed($connection);
        $socket = @stream_socket_client(
            "tcp://{$connection->host}:{$connection->port}",
            $errorCode, $errorMessage, config('warehouse.connect_timeout')
        );
        if ($socket === false) {
            // log actual error for auditing purposes
            // Logger::warning('Failed SQL Server network check.', [
            //     'host' => $connection->host,
            //     'port' => $connection->port,
            //     'error_code' => $errorCode,
            //     'error_message' => $errorMessage,
            // ]);
            
            throw new WarehouseCheckFailed('The configured TCP port could not be reached. Check the address, VPN route and firewall allowlisting. '. $errorMessage);
        }
        fclose($socket);
    }

    public function connect(WarehouseConnection $connection): PDO
    {
        $this->assertAllowed($connection);
        if ($connection->driver === 'mysql_mock') {
            $pdo = new PDO(
                "mysql:host={$connection->host};port={$connection->port};dbname={$connection->database};charset=utf8mb4",
                $connection->username, $connection->password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => config('warehouse.connect_timeout')]
            );
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');

            return $pdo;
        }
        if (! in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            throw new WarehouseCheckFailed('The PHP pdo_sqlsrv extension and Microsoft ODBC Driver 18 are required on the SOJA-TA server.');
        }

        return new PDO($this->sqlServerDsn($connection), $connection->username, $connection->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLSRV_ATTR_QUERY_TIMEOUT => config('warehouse.query_timeout'),
        ]);
    }

    protected function sqlServerDsn(WarehouseConnection $connection): string
    {
        $trustCertificate = $connection->trustsServerCertificate() ? 'yes' : 'no';
        $dsn = "sqlsrv:Server={$connection->host},{$connection->port};Database={$connection->database}"
            .";Driver={ODBC Driver 18 for SQL Server};Encrypt=yes;TrustServerCertificate={$trustCertificate};ConnectRetryCount=0;ConnectionPooling=0;LoginTimeout=".config('warehouse.connect_timeout');
        if ($connection->tls_server_name && ! $connection->trustsServerCertificate()) {
            $dsn .= ';HostNameInCertificate='.$connection->tls_server_name;
        }

        return $dsn;
    }

    public function probeTable(WarehouseConnection $connection): string
    {
        $this->assertIdentifiers($connection);

        return $connection->driver === 'mysql_mock'
            ? '`dw_connection_probe`'
            : "[{$connection->schema_name}].[dw_connection_probe]";
    }

    public function checkPermissions(PDO $pdo, WarehouseConnection $connection): void
    {
        if ($connection->driver === 'mysql_mock') {
            $this->checkMysqlPermissions($pdo, $connection);

            return;
        }
        $serverPermissions = $pdo->query("SELECT permission_name FROM fn_my_permissions(NULL, 'SERVER')")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($serverPermissions, ['CONNECT SQL', 'VIEW ANY DATABASE', 'VIEW ANY COLUMN ENCRYPTION KEY DEFINITION', 'VIEW ANY COLUMN MASTER KEY DEFINITION']) !== []) {
            throw new WarehouseCheckFailed('The service account has elevated server permissions. Ask the DBA to restrict it.');
        }
        $databasePermissions = $pdo->query("SELECT permission_name FROM fn_my_permissions(NULL, 'DATABASE')")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($databasePermissions, ['CONNECT', 'VIEW ANY COLUMN ENCRYPTION KEY DEFINITION', 'VIEW ANY COLUMN MASTER KEY DEFINITION']) !== []
            || $pdo->query('SELECT USER_NAME()')->fetchColumn() === 'dbo') {
            throw new WarehouseCheckFailed('The service account has database-wide permissions or database ownership.');
        }
        $elevated = $pdo->query(
            "SELECT COUNT(*) FROM sys.schemas
             WHERE HAS_PERMS_BY_NAME(name, 'SCHEMA', 'ALTER') = 1
                OR HAS_PERMS_BY_NAME(name, 'SCHEMA', 'CONTROL') = 1
                OR HAS_PERMS_BY_NAME(name, 'SCHEMA', 'TAKE OWNERSHIP') = 1"
        )->fetchColumn();
        $grantOptions = $pdo->query(
            "SELECT COUNT(*) FROM sys.database_permissions
             WHERE grantee_principal_id IN (SELECT principal_id FROM sys.user_token)
               AND (state = 'W' OR permission_name = 'IMPERSONATE')"
        )->fetchColumn();
        if ((int) $elevated !== 0 || (int) $grantOptions !== 0) {
            throw new WarehouseCheckFailed('The service account has schema-administration, grant-option or impersonation permissions.');
        }
        $allowedTables = app(WarehouseSchema::class)->targetTables();
        $tableParameters = implode(',', array_fill(0, count($allowedTables), '?'));
        $statement = $pdo->prepare(
            "SELECT COUNT(*) FROM sys.objects o JOIN sys.schemas s ON s.schema_id = o.schema_id
             WHERE o.is_ms_shipped = 0 AND (s.name <> ? OR o.name NOT IN ({$tableParameters})) AND (
                 HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(o.name), 'OBJECT', 'SELECT') = 1 OR
                 HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(o.name), 'OBJECT', 'INSERT') = 1 OR
                 HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(o.name), 'OBJECT', 'UPDATE') = 1 OR
                 HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(o.name), 'OBJECT', 'DELETE') = 1 OR
                 HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(o.name), 'OBJECT', 'EXECUTE') = 1 OR
                 HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(o.name), 'OBJECT', 'ALTER') = 1)"
        );
        $statement->execute([$connection->schema_name, ...$allowedTables]);
        if ((int) $statement->fetchColumn() !== 0) {
            throw new WarehouseCheckFailed('Effective access was found outside the delivered warehouse tables in the target database.');
        }
        foreach ($allowedTables as $table) {
            $qualified = "[{$connection->schema_name}].[{$table}]";
            $statement = $pdo->prepare("SELECT permission_name FROM fn_my_permissions(?, 'OBJECT')");
            $statement->execute([$qualified]);
            $permissions = $statement->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff(['SELECT', 'INSERT', 'UPDATE', 'DELETE'], $permissions) !== []
                || array_diff($permissions, ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'VIEW DEFINITION']) !== []) {
                throw new WarehouseCheckFailed('Provision every delivered warehouse table with SELECT, INSERT, UPDATE and DELETE, without elevated object permissions.');
            }
            $statement = $pdo->prepare('SELECT COUNT(*) FROM sys.triggers WHERE parent_id = OBJECT_ID(?) AND is_disabled = 0');
            $statement->execute([$qualified]);
            if ((int) $statement->fetchColumn() !== 0) {
                throw new WarehouseCheckFailed('Delivered warehouse tables must not have enabled triggers.');
            }
        }
    }

    protected function checkMysqlPermissions(PDO $pdo, WarehouseConnection $connection): void
    {
        $allowedTables = app(WarehouseSchema::class)->targetTables();
        $permissions = array_fill_keys($allowedTables, []);
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            if (! preg_match('/^GRANT (.+) ON (.+) TO /i', $grant, $matches)
                || str_contains(strtoupper($grant), 'WITH GRANT OPTION')) {
                throw new WarehouseCheckFailed('The mock account must have only direct warehouse-table grants, with no roles or grant option.');
            }
            if ($matches[1] === 'USAGE' && $matches[2] === '*.*') {
                continue;
            }
            $table = array_search($matches[2], array_combine($allowedTables, array_map(
                fn ($table) => "`{$connection->database}`.`{$table}`", $allowedTables
            )), true);
            if ($table === false) {
                throw new WarehouseCheckFailed('The mock service account has access beyond the delivered warehouse tables.');
            }
            $permissions[$table] = array_merge($permissions[$table], explode(', ', $matches[1]));
        }
        foreach ($permissions as $grants) {
            if (array_diff(['SELECT', 'INSERT', 'UPDATE', 'DELETE'], $grants) !== []
                || array_diff($grants, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']) !== []) {
                throw new WarehouseCheckFailed('Grant only SELECT, INSERT, UPDATE and DELETE on every delivered mock warehouse table.');
            }
        }
        $statement = $pdo->prepare('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
        $statement->execute([$connection->database]);
        $engines = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($allowedTables as $table) {
            if (strtoupper((string) ($engines[$table] ?? '')) !== 'INNODB') {
                throw new WarehouseCheckFailed('Every delivered mock warehouse table must exist and use InnoDB so batch rollback is supported.');
            }
        }
        $placeholders = implode(',', array_fill(0, count($allowedTables), '?'));
        $statement = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND EVENT_OBJECT_TABLE IN ({$placeholders})");
        $statement->execute([$connection->database, ...$allowedTables]);
        if ((int) $statement->fetchColumn() !== 0) {
            throw new WarehouseCheckFailed('Delivered mock warehouse tables must not have triggers.');
        }
    }

    public function testRollback(PDO $pdo, WarehouseConnection $connection, string $probeId): void
    {
        $table = $this->probeTable($connection);
        $select = $pdo->prepare("SELECT payload FROM {$table} WHERE probe_id = ?");
        $select->execute([$probeId]);
        if ($select->fetchColumn() !== false) {
            throw new WarehouseCheckFailed('The generated probe identifier already exists. No rows were changed.');
        }
        if (! $pdo->beginTransaction()) {
            throw new WarehouseCheckFailed('The probe transaction could not be started. No probe rows were written.');
        }
        try {
            $insert = $pdo->prepare("INSERT INTO {$table} (probe_id, payload) VALUES (?, ?)");
            $insert->execute([$probeId, 'SOJA synthetic pre-flight probe']);
            $update = $pdo->prepare("UPDATE {$table} SET payload = ? WHERE probe_id = ?");
            $update->execute(['SOJA synthetic updated probe', $probeId]);
            $select->execute([$probeId]);
            if ($select->fetchColumn() !== 'SOJA synthetic updated probe') {
                throw new WarehouseCheckFailed('The probe insert/update/read verification failed.');
            }
            $delete = $pdo->prepare("DELETE FROM {$table} WHERE probe_id = ?");
            $delete->execute([$probeId]);
            $select->execute([$probeId]);
            if ($select->fetchColumn() !== false) {
                throw new WarehouseCheckFailed('The probe delete verification failed.');
            }
            // Leave a synthetic insert in the transaction to verify rollback, not just DELETE.
            $insert->execute([$probeId, 'SOJA synthetic rollback probe']);
            if (! $pdo->rollBack()) {
                throw new WarehouseCheckFailed('The probe transaction could not be rolled back. Ask the DBA to inspect the probe table.');
            }
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $select->execute([$probeId]);
        if ($select->fetchColumn() !== false) {
            throw new WarehouseCheckFailed('Rollback verification failed. Ask the DBA to inspect the dedicated probe table.');
        }
    }
}
