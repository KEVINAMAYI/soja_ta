<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;

class WarehouseDbaScript
{
    public function generate(WarehouseConnection $connection): string
    {
        app(WarehouseTarget::class)->assertIdentifiers($connection);
        $database = $connection->database;
        $username = $connection->username;
        $schema = $connection->schema_name;

        if ($connection->driver === 'mysql_mock') {
            $probe = <<<SQL
-- LOCAL MYSQL MOCK ONLY. Not a SQL Server or VPN certification.
-- Run as a local DBA. Replace the password placeholder before execution.
-- Use a NEW dedicated account; do not grant any other privileges or roles.
CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4;
CREATE TABLE IF NOT EXISTS `{$database}`.`dw_connection_probe` (
    probe_id VARCHAR(36) NOT NULL PRIMARY KEY,
    payload VARCHAR(200) NOT NULL
) ENGINE=InnoDB;
CREATE USER IF NOT EXISTS '{$username}'@'127.0.0.1' IDENTIFIED BY '<set a strong password>';
GRANT SELECT, INSERT, UPDATE, DELETE
    ON `{$database}`.`dw_connection_probe` TO '{$username}'@'127.0.0.1';
-- Keep this dedicated probe table free of triggers.
-- Enter the same service-account password in SOJA-TA.
SQL;

            return $probe."\n".app(WarehouseSchema::class)->ddl($connection);
        }

        $probe = <<<SQL
-- SQL SERVER: DBA provisioning only. Review before execution.
-- First create a NEW dedicated SQL login using your secure DBA process:
-- CREATE LOGIN [{$username}] WITH PASSWORD = '<set a strong password>', CHECK_POLICY = ON;
-- Do not use a fixed server/database role or reuse a privileged login.
USE [{$database}];
GO
IF SUSER_ID(N'{$username}') IS NULL
    THROW 50000, 'Create the dedicated SQL login before running this script.', 1;
GO
IF SCHEMA_ID(N'{$schema}') IS NULL
    EXEC(N'CREATE SCHEMA [{$schema}] AUTHORIZATION [dbo]');
GO
IF DATABASE_PRINCIPAL_ID(N'{$username}') IS NULL
    CREATE USER [{$username}] FOR LOGIN [{$username}] WITH DEFAULT_SCHEMA = [{$schema}];
GO
IF OBJECT_ID(N'[{$schema}].[dw_connection_probe]', N'U') IS NULL
    CREATE TABLE [{$schema}].[dw_connection_probe] (
        probe_id VARCHAR(36) NOT NULL PRIMARY KEY,
        payload NVARCHAR(200) NOT NULL
    );
GO
GRANT SELECT, INSERT, UPDATE, DELETE, VIEW DEFINITION
    ON OBJECT::[{$schema}].[dw_connection_probe] TO [{$username}];
GO
-- This script does not grant table creation, alteration or schema provisioning.
-- Keep the dedicated probe table free of triggers.
-- DBA must independently audit access to other objects, other databases and inherited roles.
SQL;

        return $probe."\n".app(WarehouseSchema::class)->ddl($connection);
    }
}
