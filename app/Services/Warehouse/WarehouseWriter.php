<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseConnection;
use PDO;

class WarehouseWriter
{
    public function __construct(protected WarehouseTarget $target, protected WarehouseSchema $schema) {}

    protected function table(WarehouseConnection $connection, string $dataset): string
    {
        $this->target->assertIdentifiers($connection);
        $table = $this->schema->table($dataset);

        return $connection->driver === 'mysql_mock' ? "`{$table}`" : "[{$connection->schema_name}].[{$table}]";
    }

    public function upload(WarehouseConnection $connection, string $dataset, array $rows): array
    {
        $this->assertBatch($rows);
        if ($rows === []) {
            return ['acknowledged' => 0, 'written' => 0, 'unchanged' => 0, 'deleted' => 0];
        }
        foreach ($rows as $row) {
            if ((int) $row['organization_id'] !== (int) $connection->organization_id
                || array_keys($row) !== array_keys($this->schema->columns($dataset))) {
                throw new WarehouseCheckFailed('The warehouse payload does not match the organisation or delivered schema.');
            }
        }
        $pdo = $this->target->connect($connection);
        $table = $this->table($connection, $dataset);
        $pdo->beginTransaction();
        try {
            $ids = array_column($rows, 'source_id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $read = $pdo->prepare("SELECT source_id, payload_hash FROM {$table} WHERE organization_id = ? AND source_id IN ({$placeholders})");
            $read->execute([$connection->organization_id, ...$ids]);
            $hashes = $read->fetchAll(PDO::FETCH_KEY_PAIR);
            $changed = array_values(array_filter($rows, fn ($row) => ($hashes[$row['source_id']] ?? null) !== $row['payload_hash']));
            // SQL Server allows at most 2,100 parameters, regardless of the user's batch size.
            foreach (array_chunk($changed, max(1, intdiv(2000, count($rows[0])))) as $chunk) {
                [$sql, $bindings] = $this->upsertSql($connection, $dataset, $chunk);
                $pdo->prepare($sql)->execute($bindings);
            }
            if (! $pdo->commit()) {
                throw new WarehouseCheckFailed('The target did not acknowledge the batch commit.');
            }

            return ['acknowledged' => count($rows), 'written' => count($changed), 'unchanged' => count($rows) - count($changed), 'deleted' => 0];
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function upsertSql(WarehouseConnection $connection, string $dataset, array $rows): array
    {
        $table = $this->table($connection, $dataset);
        $columns = array_keys($this->schema->columns($dataset));
        $quote = fn ($column) => $connection->driver === 'mysql_mock' ? "`{$column}`" : "[{$column}]";
        $names = implode(', ', array_map($quote, $columns));
        $values = implode(', ', array_fill(0, count($rows), '('.implode(',', array_fill(0, count($columns), '?')).')'));
        $updates = array_diff($columns, ['organization_id', 'source_id']);
        if ($connection->driver === 'mysql_mock') {
            $set = implode(', ', array_map(fn ($column) => $quote($column).' = VALUES('.$quote($column).')', $updates));
            $sql = "INSERT INTO {$table} ({$names}) VALUES {$values} ON DUPLICATE KEY UPDATE {$set}";
        } else {
            $set = implode(', ', array_map(fn ($column) => 't.'.$quote($column).' = s.'.$quote($column), $updates));
            $source = implode(', ', array_map(fn ($column) => 's.'.$quote($column), $columns));
            $sql = "MERGE {$table} WITH (HOLDLOCK) AS t USING (VALUES {$values}) AS s ({$names})
                ON t.organization_id = s.organization_id AND t.source_id = s.source_id
                WHEN MATCHED THEN UPDATE SET {$set}
                WHEN NOT MATCHED THEN INSERT ({$names}) VALUES ({$source});";
        }

        return [$sql, array_merge(...array_map('array_values', $rows))];
    }

    public function delete(WarehouseConnection $connection, string $dataset, array $ids): array
    {
        $this->assertBatch($ids);
        if ($ids !== []) {
            $pdo = $this->target->connect($connection);
            $table = $this->table($connection, $dataset);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM {$table} WHERE organization_id = ? AND source_id IN ({$placeholders})")
                    ->execute([$connection->organization_id, ...$ids]);
                if (! $pdo->commit()) {
                    throw new WarehouseCheckFailed('The target did not acknowledge the removal batch commit.');
                }
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }

        return ['acknowledged' => 0, 'written' => 0, 'unchanged' => 0, 'deleted' => count($ids)];
    }

    protected function assertBatch(array $rows): void
    {
        if (count($rows) > 500) {
            throw new WarehouseCheckFailed('A warehouse upload may not exceed 500 records.');
        }
    }
}
