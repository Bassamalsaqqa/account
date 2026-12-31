<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Platform\AssistantStopped;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class Enrollment
{
    public function __construct(private SenderAuthority $authority) {}

    public function begin(Company $company, User $actor, string $session): string
    {
        return DB::transaction(function () use ($actor, $company, $session) {
            $authority = $this->authority->snapshot($company, $actor, true);
            $token = bin2hex(random_bytes(16));
            DB::table('assistant_message_enrollments')->where('actor_id', $actor->id)->delete();
            DB::table('assistant_message_enrollments')->insert([
                'company_id' => $company->id, 'actor_id' => $actor->id, 'authority' => $authority,
                'challenge' => MessagingChannel::digest('challenge', $token), 'session' => MessagingChannel::digest('session', $session),
                'created_at' => now(), 'expires_at' => now()->addMinutes(5),
            ]);

            return $token;
        }, 3);
    }

    public function pending(Company $company, User $actor, string $session, string $token, bool $lock = false): ?object
    {
        return DB::table('assistant_message_enrollments')->where('company_id', $company->id)->where('actor_id', $actor->id)
            ->where('challenge', MessagingChannel::digest('challenge', $token))->where('session', MessagingChannel::digest('session', $session))
            ->where('expires_at', '>', now())->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /** A signed, unquoted START can only request a return code. Never bind here. */
    public function prove(string $token, Sender $sender, string $sentAt): void
    {
        $challenge = MessagingChannel::digest('challenge', $token);
        $query = DB::table('assistant_message_enrollments')->where('challenge', $challenge);
        $row = $query->whereNull('sender')->where('created_at', '<=', $sentAt)
            ->where('expires_at', '>', now())->lockForUpdate()->first();
        if (! $row || $this->ownedByAnother($sender->key, $sender->phone, $row->actor_id)
            || ! $this->mayResume($sender->key, $sender->phone, $row->created_at)) {
            return;
        }
        DB::table('assistant_message_enrollments')->where('challenge', $challenge)->update([
            'sender' => $sender->key, 'phone' => $sender->phone, 'masked' => $sender->mask,
            'destination' => $sender->destination, 'proved_at' => $sentAt,
        ]);
        try {
            $scope = $this->authority->within($row, fn (Company $company, User $actor) => $this->authority->snapshot($company, $actor));
            if (! hash_equals($row->authority, $scope)) {
                throw new AuthorizationException;
            }
        } catch (AuthorizationException|AssistantStopped) {
            DB::table('assistant_message_enrollments')->where('challenge', $challenge)->delete();

            return;
        }
        $code = (string) random_int(100000, 999999);
        DB::table('assistant_message_enrollments')->where('challenge', $challenge)->update([
            'proof' => MessagingChannel::digest('proof', $challenge, $code),
        ]);
        Outbox::enqueue($challenge, 'proof', 'proof', ['code' => $code], $row->expires_at);
    }

    /** A blocked account needs a verified unblock. STOP requires a later, explicit enrollment. */
    public function mayResume(string $sender, ?string $phone, string $started): bool
    {
        return ! DB::table('assistant_message_suppressions')->whereIn('sender', array_filter([$sender, $phone]))
            ->where(fn ($q) => $q->where('reason', 'block')->orWhere('created_at', '>=', $started))->exists();
    }

    private function ownedByAnother(string $sender, ?string $phone, int $actor): bool
    {
        $keys = array_filter([$sender, $phone]);

        return DB::table('assistant_message_links')->where('actor_id', '<>', $actor)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereIn('sender', $keys)->orWhereIn('phone', $keys))->lockForUpdate()->exists();
    }

    public function confirm(Company $company, User $actor, string $session, string $token, string $code, bool $private, bool $alerts): bool
    {
        return DB::transaction(function () use ($company, $actor, $session, $token, $code, $private, $alerts) {
            $authority = $this->authority->snapshot($company, $actor, true);
            $row = $this->pending($company, $actor, $session, $token, true);
            if (! $row || ! $row->proof || ! hash_equals($row->authority, $authority)
                || ! DB::table('assistant_message_outbox')->where('binding', $row->challenge)->where('kind', 'proof')->where('state', 'sent')->exists()
                || ! $this->mayResume($row->sender, $row->phone, $row->created_at)
                || $this->ownedByAnother($row->sender, $row->phone, $actor->id)) {
                return false;
            }
            $pending = DB::table('assistant_message_enrollments')->where('challenge', $row->challenge);
            if (! hash_equals($row->proof, MessagingChannel::digest('proof', $row->challenge, $code))) {
                $row->attempts >= 4 ? $pending->delete() : $pending->increment('attempts');

                return false;
            }
            $prior = DB::table('assistant_message_links')->where('actor_id', $actor->id)->lockForUpdate()->first();
            if ($prior && ! $prior->revoked_at) {
                $this->revoke($prior, 'replaced');
            }
            $link = [
                'actor_id' => $actor->id, 'company_id' => $company->id, 'binding' => bin2hex(random_bytes(32)),
                'epoch' => ($prior->epoch ?? 0) + 1, 'authority' => $authority, 'sender' => $row->sender, 'phone' => $row->phone,
                'destination' => $row->destination, 'masked' => $row->masked, 'private_device' => $private, 'alerts' => $alerts,
                'linked_at' => now(), 'last_inbound_at' => $row->proved_at, 'expires_at' => now()->addDays(30), 'revoked_at' => null,
            ];
            DB::table('assistant_message_links')->updateOrInsert(['actor_id' => $actor->id], $link);
            DB::table('assistant_message_suppressions')->whereIn('sender', array_filter([$row->sender, $row->phone]))->delete();
            $this->record((object) $link, $private ? 'linked_private' : 'linked_shared');
            if ($alerts) {
                $this->record((object) $link, 'alerts_consent');
            }
            $pending->delete();

            return true;
        }, 3);
    }

    public function withdraw(Company $company, User $actor, int $epoch, bool $alertsOnly): void
    {
        DB::transaction(function () use ($company, $actor, $epoch, $alertsOnly) {
            $link = DB::table('assistant_message_links')->where('actor_id', $actor->id)->where('company_id', $company->id)
                ->where('epoch', $epoch)->whereNull('revoked_at')->lockForUpdate()->first();
            if (! $link) {
                throw new AuthorizationException;
            }
            if ($alertsOnly) {
                DB::table('assistant_message_links')->where('binding', $link->binding)->update(['alerts' => false]);
                Outbox::invalidate($link->binding, 'alert');
                $this->record($link, 'alerts_withdrawn');
            } else {
                $this->suppress($link->sender, $link->phone, 'withdrawn');
            }
        }, 3);
    }

    /** Suppression never requires a funded account, active membership or a working command service. */
    public function suppress(string $sender, ?string $phone, string $reason): void
    {
        $keys = array_filter([$sender, $phone]);
        $links = DB::table('assistant_message_links')->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereIn('sender', $keys)->orWhereIn('phone', $keys))->lockForUpdate()->get();
        foreach ($links as $link) {
            $keys[] = $link->sender;
            $keys[] = $link->phone;
            $this->revoke($link, $reason);
        }
        $keys = array_unique(array_filter($keys));
        DB::table('assistant_statement_consents')->whereNull('withdrawn_at')
            ->where(fn ($q) => $q->whereIn('sender', $keys)->orWhereIn('phone', $keys))
            ->update(['withdrawn_at' => now()]);
        foreach ($keys as $key) {
            $query = DB::table('assistant_message_suppressions')->where('sender', $key);
            if ($query->lockForUpdate()->value('reason') !== 'block') {
                DB::table('assistant_message_suppressions')->updateOrInsert(['sender' => $key], ['reason' => $reason, 'created_at' => now()]);
            }
        }
        $pending = DB::table('assistant_message_enrollments')->whereIn('sender', $keys)->orWhereIn('phone', $keys);
        foreach ($pending->lockForUpdate()->pluck('challenge') as $challenge) {
            Outbox::invalidate($challenge);
        }
        $pending->delete();
    }

    private function revoke(object $link, string $reason): void
    {
        DB::table('assistant_message_links')->where('binding', $link->binding)->update([
            'revoked_at' => now(), 'alerts' => false, 'destination' => null, 'phone' => null, 'sender' => bin2hex(random_bytes(32)),
        ]);
        DB::table('assistant_message_inbox')->where('binding', $link->binding)->whereIn('state', ['pending', 'checking'])
            ->update(['state' => 'suppressed', 'payload' => null]);
        Outbox::invalidate($link->binding);
        $this->record($link, $reason);
    }

    private function record(object $link, string $event): void
    {
        DB::table('assistant_message_events')->insert(['actor_id' => $link->actor_id, 'company_id' => $link->company_id,
            'epoch' => $link->epoch, 'event' => $event, 'created_at' => now()]);
    }
}
