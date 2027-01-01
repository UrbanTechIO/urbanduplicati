<?php

declare(strict_types=1);

namespace OCA\UrbanDuplicati\Migration;

use Closure;
use Doctrine\DBAL\Types\Type;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Bring tables created by early releases in line with the declared schema.
 *
 * Version010000 only creates tables that do not exist yet, so installs that
 * already had them kept their old columns. Only columns that differ are
 * altered, and no column is ever narrowed, so running this again or on a fresh
 * install is harmless.
 */
class Version010204Date20270101000000 extends SimpleMigrationStep {

    /** table => column => value for existing NULLs, for columns that become NOT NULL */
    private const NULL_FILLS = [
        'ud_tasks'       => ['finished_time' => 0],
        'ud_group_files' => ['filesize' => 0],
        // the audit log only ever records deletions
        'ud_audit'       => ['file_size' => 0, 'action' => 'deleted', 'user_id' => ''],
    ];

    /** table => column => wanted definition */
    private const COLUMNS = [
        'ud_tasks' => [
            'name'          => ['default' => null],
            'finished_time' => ['notnull' => true, 'default' => 0],
        ],
        'ud_groups' => [
            'hash' => ['length' => 256],
        ],
        'ud_group_files' => [
            'filename' => ['length' => 512],
            'filepath' => ['type' => Types::TEXT],
            'filesize' => ['notnull' => true, 'default' => 0],
        ],
        'ud_protection' => [
            'path'         => ['type' => Types::TEXT],
            'is_recursive' => ['type' => Types::SMALLINT, 'default' => 1],
        ],
        'ud_audit' => [
            'file_path' => ['type' => Types::TEXT],
            'file_size' => ['notnull' => true, 'default' => 0],
            'action'    => ['length' => 64, 'notnull' => true],
            'user_id'   => ['notnull' => true],
            'reason'    => ['type' => Types::TEXT],
        ],
    ];

    /** table => index name => columns; all are used by queries in lib/Controller */
    private const INDEXES = [
        'ud_groups' => ['idx_ud_groups_gid' => ['task_id', 'group_id']],
        'ud_audit'  => ['idx_ud_audit_action' => ['action']],
    ];

    private IDBConnection $db;

    public function __construct(IDBConnection $db) {
        $this->db = $db;
    }

    public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        foreach (self::NULL_FILLS as $table => $columns) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            foreach ($columns as $column => $value) {
                if ($schema->getTable($table)->getColumn($column)->getNotnull()) {
                    continue;
                }
                $qb = $this->db->getQueryBuilder();
                $count = $qb->update($table)
                    ->set($column, $qb->createNamedParameter($value))
                    ->where($qb->expr()->isNull($column))
                    ->executeStatement();
                if ($count > 0) {
                    $output->info("Filled $count NULL values in $table.$column");
                }
            }
        }

        // PostgreSQL cannot cast boolean to smallint without being told how
        if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES
            && $schema->hasTable('ud_protection')
            && $this->isType($schema->getTable('ud_protection')->getColumn('is_recursive')->getType(), Types::BOOLEAN)) {
            $alter = 'ALTER TABLE *PREFIX*ud_protection ALTER COLUMN is_recursive ';
            $this->db->executeStatement($alter . 'DROP DEFAULT');
            $this->db->executeStatement($alter . 'TYPE SMALLINT USING is_recursive::int');
            $this->db->executeStatement($alter . 'SET DEFAULT 1');
        }
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        foreach (self::COLUMNS as $tableName => $columns) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }
            $table = $schema->getTable($tableName);
            foreach ($columns as $name => $want) {
                // Setters work on Doctrine columns (older servers) and on
                // Nextcloud's own column wrapper (newer servers) alike
                $column = $table->getColumn($name);
                if (isset($want['type']) && !$this->isType($column->getType(), $want['type'])) {
                    $column->setType(Type::getType($want['type']));
                    $column->setLength(null);
                    if (array_key_exists('default', $want)) {
                        $column->setDefault($want['default']);
                    }
                } elseif (isset($want['length']) && (int)$column->getLength() < $want['length']) {
                    $column->setLength($want['length']);
                }
                if (isset($want['notnull']) && $column->getNotnull() !== $want['notnull']) {
                    $column->setNotnull($want['notnull']);
                }
                if (array_key_exists('default', $want)) {
                    $current = $column->getDefault();
                    $differs = $want['default'] === null
                        ? $current !== null
                        : $current === null || (string)$current !== (string)$want['default'];
                    if ($differs) {
                        $column->setDefault($want['default']);
                    }
                }
            }
        }

        foreach (self::INDEXES as $tableName => $indexes) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }
            $table = $schema->getTable($tableName);
            foreach ($indexes as $indexName => $columns) {
                foreach ($table->getIndexes() as $index) {
                    if (array_map('strtolower', $index->getColumns()) === $columns) {
                        continue 2;
                    }
                }
                $table->addIndex($columns, $indexName);
            }
        }

        return $schema;
    }

    /** @param Type|\OCP\DB\Schema\ColumnType $type */
    private function isType(object $type, string $name): bool {
        return $type instanceof Type
            ? get_class($type) === get_class(Type::getType($name))
            : $type->value === $name;
    }
}
