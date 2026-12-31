<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Media dispatch needs real commits and independent, empty fixture tables. */
abstract class AssistantMediaTestCase extends TestCase
{
    use EnforcesDisposableDatabaseOwnership;

    protected function setUp(): void
    {
        parent::setUp();
        $primary = $this->capturePrimaryDisposableBaseline();
        $schema = $this->isolatedFixtureSchema = DisposableMariaDbSchema::create();
        $this->beforeApplicationDestroyed(fn () => $this->exitAndVerifyIsolatedDisposableSchema());
        $schema->switchLaravelConnection();
        self::assertSame($schema->schemaName(), $this->resolveActualSelectedDatabase(DB::connection()));
        self::assertSame(0, DB::transactionLevel());

        // Copy only the table shapes from this run's verified primary. No row
        // data, temporary-table privilege or shared connection is needed.
        foreach ([
            'users', 'companies', 'company_user', 'ai_company_policies', 'sessions',
            'roles', 'permissions', 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
            'assistant_media', 'assistant_platform', 'assistant_entitlements', 'assistant_provider_routes',
            'assistant_charge_attempts', 'assistant_preferences', 'assistant_customer_aliases', 'assistant_message_links', 'assistant_message_outbox',
            'assistant_operations', 'assistant_operation_requests', 'assistant_handoffs', 'assistant_message_inbox',
        ] as $table) {
            DB::statement("CREATE TABLE `$table` LIKE `$primary`.`$table`");
        }
    }
}
