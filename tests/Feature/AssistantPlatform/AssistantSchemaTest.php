<?php

declare(strict_types=1);

namespace Tests\Feature\AssistantPlatform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AssistantSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_incomplete_forward_installation_is_refused_even_with_every_rollout_switch_off(): void
    {
        config(['assistant_platform.enabled' => false, 'assistant_platform.workflows_enabled' => false,
            'assistant_platform.profiles_enabled' => false, 'assistant_platform.records_enabled' => false,
            'assistant_media.enabled' => false, 'assistant_messaging.enabled' => false]);
        $this->artisan('assistant:check-schema')->assertSuccessful();
        self::assertSame('longtext', Schema::getColumnType('assistant_operations', 'sealed_receipt'));
        self::assertTrue(Schema::hasIndex('assistant_operations', ['draft_source_ref'], 'unique'));
        self::assertTrue(Schema::hasColumn('assistant_operations', 'draft_source_digest'));
        $migration = '2026_12_29_080001_add_legacy_cutover_to_assistant_platform';
        $row = DB::table('migrations')->where('migration', $migration);
        $row->update(['migration' => 'synthetic_pending']);
        $this->artisan('assistant:check-schema')->assertFailed();
        DB::table('migrations')->where('migration', 'synthetic_pending')->update(['migration' => $migration]);
        DB::table('assistant_platform')->where('id', 1)->update(['enabled' => 1]);
        $this->artisan('assistant:check-schema')->assertFailed();
        $this->assertDatabaseHas('assistant_platform', ['id' => 1, 'enabled' => 1, 'legacy_cutover_at' => null]);
    }
}
