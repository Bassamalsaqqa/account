<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\AI\Messaging\Sender;
use App\Models\Customer;
use App\Models\PublicShare;
use App\Services\Sales\IssuedFinancialShares;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class SyntheticStatementRecipient
{
    public static function configure(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException;
        }
        DisposableMariaDbSchema::assertPrimarySchema(DB::connection()->getDatabaseName());
        config(['assistant_messaging' => [
            'business_id' => '701', 'phone_number_id' => '702', 'app_secret' => 'test-app', 'verify_token' => 'test-token',
            'display_number' => '+000 000', 'enabled' => true, 'support' => 'help@example.test',
            'statement_sharing' => true, 'approved_templates' => [],
        ]]);
    }

    public static function grant(PublicShare $share, Customer $customer): void
    {
        self::configure();
        if ($customer->whatsapp !== '15550102030' || $share->subject_id !== $customer->id || $share->company_id !== $customer->company_id
            || $share->subject_type !== PublicShare::SUBJECT_CUSTOMER_STATEMENT || ! $share->password_hash || ! $share->expires_at) {
            throw new LogicException;
        }
        $statement = app(IssuedFinancialShares::class)->content($share)->statement;
        $sender = new Sender('SYNTHETIC_2030', $customer->whatsapp);
        DB::table('assistant_statement_consents')->insert([
            'company_id' => $customer->company_id, 'customer_id' => $customer->id, 'share_id' => $share->id,
            'sender' => $sender->key, 'phone' => $sender->phone, 'epoch' => (string) Str::uuid(),
            'content_hash' => $share->content_hash, 'from_date' => $statement['from_date'], 'to_date' => $statement['to_date'],
            'verified_at' => now('UTC'), 'expires_at' => $share->expires_at->copy()->utc(),
        ]);
    }
}
