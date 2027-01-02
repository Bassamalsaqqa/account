<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use Illuminate\Support\Facades\Schema;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantAliasMigrationTest extends TestCase
{
    use EnforcesDisposableDatabaseOwnership;

    public function test_empty_shortcut_table_can_be_removed_and_restored(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->requireIsolatedDisposableSchema();
            $migration = require database_path('migrations/2026_12_31_020001_create_assistant_customer_aliases.php');
            $table = 'assistant_customer_aliases';
            $columns = Schema::getColumnListing($table);
            $this->assertContains('memory_revision', $columns);
            $migration->down();
            $this->assertFalse(Schema::hasTable($table));
            $migration->up();
            $this->assertSame($columns, Schema::getColumnListing($table));
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }
}
