<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Assistant\AssistantSchema;
use Illuminate\Console\Command;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckAssistantSchema extends Command
{
    protected $signature = 'assistant:check-schema';

    protected $description = 'Verify required assistant schema and cutover state without changing data';

    public function handle(): int
    {
        $gap = $this->schemaGap();
        if ($gap !== null) {
            $this->error("Incomplete assistant schema ({$gap}). Keep maintenance in place and verify the approved forward migrations.");

            return self::FAILURE;
        }
        $pool = DB::table('assistant_platform')->where('id', 1)->first();
        if (! $pool || ($pool->legacy_cutover_at === null && ($pool->enabled || $pool->held || $pool->settled
            || DB::table('assistant_operations')->exists() || DB::table('assistant_charge_attempts')->exists()
            || DB::table('assistant_entitlements')->where('held', '<>', 0)->orWhere('settled', '<>', 0)->exists()
            || $this->previouslyActivated()))) {
            $this->error('Assistant activation history is inconsistent. Keep maintenance in place and reconcile the evidence.');

            return self::FAILURE;
        }
        $this->info('Required assistant migrations, tables, columns, indexes, constraints and platform state verified.');

        return self::SUCCESS;
    }

    private function schemaGap(): ?string
    {
        if (! Schema::hasColumn('migrations', 'migration')) {
            return 'migrations.migration';
        }
        $recorded = DB::table('migrations')->whereIn('migration', AssistantSchema::MIGRATIONS)->pluck('migration')->countBy();
        foreach (AssistantSchema::MIGRATIONS as $migration) {
            if (! is_file(database_path("migrations/{$migration}.php")) || $recorded->get($migration) !== 1) {
                return $migration;
            }
        }

        $tables = array_column(Schema::getTables(DB::getDatabaseName()), 'engine', 'name');
        // Laravel's index listing omits prefix lengths. A prefix cannot prove full-key identity.
        $indexes = DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->whereIn('table_name', array_keys(AssistantSchema::TABLES))
            ->where('index_type', 'BTREE')
            ->selectRaw('table_name AS tbl, index_name AS idx, non_unique AS ordinary, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols')
            ->groupBy('table_name', 'index_name', 'non_unique')
            ->havingRaw('COUNT(sub_part) = 0 AND COUNT(column_name) = COUNT(*)')
            ->get()->groupBy('tbl');

        foreach (AssistantSchema::TABLES as $table => $required) {
            if (strcasecmp($tables[$table] ?? '', 'InnoDB') !== 0) {
                return $table;
            }
            $columns = array_column(Schema::getColumns($table), null, 'name');
            foreach ($required['columns'] as $type => $names) {
                foreach ($names as $name) {
                    $column = $columns[$name] ?? null;
                    if (! $column || $column['nullable'] !== str_starts_with($type, '?')
                        || $column['auto_increment'] !== ($name === 'id' && $table !== 'assistant_platform')
                        || $column['generation'] !== null
                        || (! isset($required['defaults'][$name]) && ! in_array($column['default'], [null, 'NULL'], true))
                        || ! $this->matchesType($table, $name, ltrim($type, '?'), $column['type'])) {
                        return "column {$table}.{$name}";
                    }
                }
            }
            foreach ($required['defaults'] ?? [] as $name => $default) {
                if (! in_array((string) $columns[$name]['default'], [$default, "'{$default}'"], true)) {
                    return "default {$table}.{$name}";
                }
            }
            foreach ($required['ascii_bin'] ?? [] as $name) {
                if ($columns[$name]['collation'] !== 'ascii_bin') {
                    return "collation {$table}.{$name}";
                }
            }

            $actual = [];
            foreach ($indexes->get($table, []) as $index) {
                $kind = $index->idx === 'PRIMARY' ? 'primary' : ($index->ordinary ? 'index' : 'unique');
                $actual[$kind][] = $index->cols;
            }
            foreach (['primary', 'unique', 'index'] as $kind) {
                foreach ($required[$kind] ?? [] as $key) {
                    $fields = implode(',', $key);
                    if (! in_array($fields, $actual[$kind] ?? [], true)) {
                        return "{$kind} {$table}({$fields})";
                    }
                }
            }
            if (isset($required['foreign'])) {
                $keys = Schema::getForeignKeys($table);
                foreach ($required['foreign'] as $column => $target) {
                    [$parent, $reference] = explode('.', $target);
                    $onDelete = $column === 'sales_invoice_id' ? ['set null'] : ['restrict', 'no action'];
                    if (! array_any($keys, static fn (array $key): bool => $key['columns'] === [$column]
                        && $key['foreign_schema'] === DB::getDatabaseName()
                        && $key['foreign_table'] === $parent && $key['foreign_columns'] === [$reference]
                        && in_array($key['on_delete'], $onDelete, true)
                        && in_array($key['on_update'], ['restrict', 'no action'], true))) {
                        return "foreign key {$table}.{$column} to {$target}";
                    }
                }
            }
        }

        return null;
    }

    private function matchesType(string $table, string $name, string $expected, string $actual): bool
    {
        // The mysql driver reports MariaDB JSON as LONGTEXT with a validation constraint.
        if ($expected === 'json' && $actual === 'longtext') {
            $connection = DB::connection();
            if (! $connection instanceof MySqlConnection || ! $connection->isMaria()) {
                return false;
            }

            return DB::table('information_schema.check_constraints')
                ->where('constraint_schema', DB::getDatabaseName())->where('table_name', $table)
                ->where('check_clause', "json_valid(`{$name}`)")->exists();
        }
        if ($expected === 'uuid') {
            return in_array($actual, ['uuid', 'char(36)'], true);
        }

        // Integer display widths vary by server version and do not affect capacity.
        return preg_replace('/int\(\d+\)/', 'int', $actual) === $expected;
    }

    private function previouslyActivated(): bool
    {
        $events = DB::table('assistant_operator_events')->where('operation', 'service')
            ->select(['id', 'changes'])->lazyById(100);
        foreach ($events as $event) {
            $changes = json_decode($event->changes, true, flags: JSON_THROW_ON_ERROR);
            if (! in_array($changes['enabled'] ?? null, [false, 0, '0'], true)) {
                return true;
            }
        }

        return false;
    }
}
