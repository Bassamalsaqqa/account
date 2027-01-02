<?php

declare(strict_types=1);

namespace Tests\Feature\AssistantPlatform;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantSchemaDriftTest extends TestCase
{
    use EnforcesDisposableDatabaseOwnership;

    public function test_each_independent_gap_blocks_reopening_until_repaired(): void
    {
        $primary = DB::getDefaultConnection();
        $this->enterIsolatedDisposableSchema();
        try {
            $this->requireIsolatedDisposableSchema();
            config(['assistant_platform.enabled' => false, 'assistant_platform.aliases_enabled' => false]);
            $this->artisan('assistant:check-schema')->assertSuccessful();

            foreach (['2026_12_31_010001_create_assistant_statement_sharing', '2026_12_31_020001_create_assistant_customer_aliases'] as $migration) {
                self::assertSame(1, DB::table('migrations')->where('migration', $migration)->update(['migration' => 'synthetic_pending']));
                $this->artisan('assistant:check-schema')->expectsOutputToContain($migration)->assertFailed();
                DB::table('migrations')->where('migration', 'synthetic_pending')->update(['migration' => $migration]);
                $this->artisan('assistant:check-schema')->assertSuccessful();
            }

            foreach (['assistant_statement_consents', 'assistant_statement_reviews', 'assistant_statement_simulations', 'assistant_customer_aliases'] as $table) {
                DB::statement("RENAME TABLE {$table} TO missing_table");
                $this->artisan('assistant:check-schema')->expectsOutputToContain($table)->assertFailed();
                DB::statement("RENAME TABLE missing_table TO {$table}");
                $this->artisan('assistant:check-schema')->assertSuccessful();
            }

            // The same table name must resolve independently in both databases, regardless of sort order.
            DB::statement('ALTER TABLE assistant_platform ENGINE=MyISAM');
            self::assertSame(1, Artisan::call('assistant:check-schema'), 'Expected MyISAM rejection in the isolated database.');
            self::assertStringContainsString('assistant_platform', Artisan::output());
            DB::usingConnection($primary, function (): void {
                $this->artisan('assistant:check-schema')->assertSuccessful();
            });
            DB::statement('ALTER TABLE assistant_platform ENGINE=InnoDB');
            $this->artisan('assistant:check-schema')->assertSuccessful();

            foreach ([
                ['assistant_customer_aliases', 'DROP COLUMN memory_revision', 'ADD memory_revision CHAR(36) NOT NULL'],
                ['assistant_customer_aliases', 'DROP PRIMARY KEY', 'ADD PRIMARY KEY (revision)'],
                ['assistant_customer_aliases', 'DROP INDEX assistant_alias_owner, ADD INDEX owner_lookup (company_id, actor_id, nickname_hash)',
                    'ADD UNIQUE assistant_alias_owner (company_id, actor_id, nickname_hash), DROP INDEX owner_lookup'],
                ['assistant_statement_consents', 'DROP INDEX assistant_statement_consents_phone_index', 'ADD INDEX assistant_statement_consents_phone_index (phone)'],
                ['assistant_statement_reviews', 'DROP INDEX statement_review_identity, ADD UNIQUE reordered (company_id, review_ref, actor_id)',
                    'ADD UNIQUE statement_review_identity (company_id, actor_id, review_ref), DROP INDEX reordered'],
                ['assistant_statement_simulations', 'DROP FOREIGN KEY assistant_statement_simulations_review_id_foreign',
                    'ADD CONSTRAINT assistant_statement_simulations_review_id_foreign FOREIGN KEY (review_id) REFERENCES assistant_statement_reviews (id)'],
                ['assistant_customer_aliases', 'DROP FOREIGN KEY assistant_customer_aliases_actor_id_foreign, ADD CONSTRAINT wrong_action FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE CASCADE',
                    'DROP FOREIGN KEY wrong_action, ADD CONSTRAINT assistant_customer_aliases_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE RESTRICT'],
                ['assistant_statement_consents', 'DROP INDEX assistant_statement_consents_sender_index, ADD INDEX truncated_sender (sender(8))',
                    'DROP INDEX truncated_sender, ADD INDEX assistant_statement_consents_sender_index (sender)'],
                ['assistant_statement_reviews', "ALTER approval_key SET DEFAULT '10000000-0000-4000-8000-000000000000'", 'ALTER approval_key DROP DEFAULT'],
                ['assistant_platform', 'ALTER enabled SET DEFAULT 1', 'ALTER enabled SET DEFAULT 0'],
                ['assistant_statement_consents', 'MODIFY withdrawn_at DATETIME NOT NULL', 'MODIFY withdrawn_at DATETIME NULL'],
                ['assistant_operations', 'MODIFY sealed_receipt TEXT NULL', 'MODIFY sealed_receipt LONGTEXT NULL'],
                ['assistant_message_inbox', 'DROP COLUMN fingerprint', 'ADD fingerprint CHAR(64) NOT NULL'],
            ] as [$table, $break, $repair]) {
                DB::statement("ALTER TABLE {$table} {$break}");
                $status = Artisan::call('assistant:check-schema');
                $context = "{$table} {$break} on ".DB::scalar('SELECT VERSION()');
                self::assertSame(1, $status, $context);
                self::assertStringContainsString($table, Artisan::output(), $context);
                DB::statement("ALTER TABLE {$table} {$repair}");
                $this->artisan('assistant:check-schema')->assertSuccessful();
            }
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }
}
