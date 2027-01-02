<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Platform\AssistantStopped;
use App\Application\AI\Sales\PartialSaleText;
use App\Models\Company;
use App\Models\User;
use App\Support\Mobile\Contract\CanonicalJsonSerializer;
use App\Support\Mobile\Contract\Exceptions\CanonicalSerializationException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

final readonly class WebhookController
{
    public function __construct(private Enrollment $enrollment, private SenderAuthority $authority) {}

    public function verify(Request $request): Response
    {
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        if (! MessagingChannel::configured() || $request->query('hub_mode') !== 'subscribe'
            || ! is_string($token) || ! hash_equals(config('assistant_messaging.verify_token'), $token)
            || ! is_string($challenge) || ! preg_match('/^[0-9]{1,32}$/D', $challenge)) {
            return $this->reply(403);
        }

        return $this->reply(200, $challenge);
    }

    public function receive(Request $request): Response
    {
        $raw = $request->getContent();
        if (! MessagingChannel::configured() || $request->hasHeader('Authorization') || ! $request->isJson()
            || strlen($raw) > 65536 || count($request->headers->all('x-hub-signature-256')) !== 1
            || ! hash_equals('sha256='.hash_hmac('sha256', $raw, config('assistant_messaging.app_secret')),
                (string) $request->header('X-Hub-Signature-256'))) {
            return $this->reply(403);
        }
        try {
            $body = json_decode(CanonicalJsonSerializer::serializeRaw($raw), true, 34, JSON_THROW_ON_ERROR);
            if (($body['object'] ?? null) !== 'whatsapp_business_account') {
                return $this->reply(400);
            }
            $batch = [];
            foreach ($this->items($body['entry'] ?? null) as $entry) {
                foreach ($this->items($entry['changes'] ?? null) as $change) {
                    $value = $change['value'] ?? null;
                    if (($entry['id'] ?? null) !== config('assistant_messaging.business_id')
                        || ($change['field'] ?? null) !== 'messages' || ($value['messaging_product'] ?? null) !== 'whatsapp'
                        || ($value['metadata']['phone_number_id'] ?? null) !== config('assistant_messaging.phone_number_id')) {
                        return $this->reply(403);
                    }
                    foreach (['messages', 'statuses'] as $field) {
                        if (! isset($value[$field])) {
                            continue;
                        }
                        foreach ($this->items($value[$field]) as $message) {
                            if (! is_array($message) || count($batch) >= 50) {
                                return $this->reply(400);
                            }
                            $batch[] = [$message, $value['contacts'] ?? [], $field === 'statuses'];
                        }
                    }
                }
            }
            DB::transaction(function () use ($batch) {
                foreach ($batch as [$message, $contacts, $status]) {
                    $this->accept($message, $contacts, $status);
                }
            }, 3);
        } catch (CanonicalSerializationException|JsonException|InvalidArgumentException) {
            return $this->reply(400);
        }

        return $this->reply(200);
    }

    /** @return list<mixed> */
    private function items(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || ! $value || count($value) > 50) {
            throw new InvalidArgumentException;
        }

        return $value;
    }

    private function reply(int $status, string $content = ''): Response
    {
        return response($content, $status, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    private static function isStop(string $text): bool
    {
        if (! preg_match('/\A\s*([a-zA-Z]+|[\x{0621}-\x{063A}\x{0641}-\x{064A}\x{0640}\x{064B}-\x{065F}\x{0670}]+)[\s.!?,;،؛؟…]*\z/u', $text, $match)) {
            return false;
        }

        $command = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $match[1]);

        return in_array(strtoupper($command ?? ''), ['STOP', 'إيقاف', 'ايقاف', 'توقف'], true);
    }

    /** @param array<string,mixed> $message */
    private function accept(array $message, mixed $contacts, bool $status): void
    {
        if ($status && ($message['status'] ?? null) !== 'blocked') {
            return; // Delivery receipts, failures and read notifications never authorize actions.
        }
        $id = $message['id'] ?? null;
        $timestamp = $message['timestamp'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9:.+_\/=-]{1,255}$/D', $id)
            || ! is_string($timestamp) || ! preg_match('/^[0-9]{10}$/D', $timestamp)) {
            return;
        }
        try {
            $sender = $this->sender($message, $contacts, $status);
        } catch (InvalidArgumentException) {
            return;
        }
        $providerId = MessagingChannel::digest($status ? 'block' : 'message', $id);
        $event = DB::table('assistant_message_inbox');
        $fingerprint = MessagingChannel::digest($sender->key, json_encode($message, JSON_THROW_ON_ERROR));
        $inserted = $event->insertOrIgnore([
            'provider_id' => $providerId, 'fingerprint' => $fingerprint,
            'created_at' => now(), 'expires_at' => now()->addMinutes(5), 'state' => 'ignored',
        ]);
        $event->where('provider_id', $providerId);
        if (! $inserted) {
            // A conflicting reuse cannot supersede the original event or release an approval.
            $event->where('fingerprint', '<>', $fingerprint)->where('state', 'pending')->update(['state' => 'conflict', 'payload' => null]);

            return;
        }
        $type = $message['type'] ?? null;
        $text = $type === 'text' && is_string($message['text']['body'] ?? null) ? trim($message['text']['body']) : '';
        $stop = self::isStop($text);
        if ($status || $stop || $type === 'system') {
            $this->enrollment->suppress($sender->key, $sender->phone, $status ? 'block' : ($stop ? 'stop' : 'identity_change'));
            $event->update(['state' => 'suppressed']);

            return;
        }
        $sent = CarbonImmutable::createFromTimestamp((int) $timestamp, config('app.timezone'));
        if (! MessagingChannel::enabled() || $sent->isFuture() || $sent->lte(now()->subMinutes(5))
            || isset($message['context']['forwarded']) || isset($message['context']['frequently_forwarded'])) {
            return;
        }
        if (! isset($message['context']) && preg_match('/^START ([a-f0-9]{32})$/D', $text, $match)) {
            $this->enrollment->prove($match[1], $sender, $sent->toDateTimeString());
            $event->update(['state' => 'enrollment']);

            return;
        }

        $link = DB::table('assistant_message_links')->where('sender', $sender->key)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
        if ($sender->phone && ((! $link && DB::table('assistant_message_links')->where('phone', $sender->phone)->exists())
            || ($link && $link->phone !== $sender->phone)
            || ($link && DB::table('assistant_message_links')->where('phone', $sender->phone)->where('binding', '<>', $link->binding)->exists()))) {
            $this->enrollment->suppress($sender->key, $sender->phone, 'identity_change');

            return;
        }
        if (! $link || $sent->toDateTimeString() <= $link->linked_at
            || DB::table('assistant_message_inbox')->where('binding', $link->binding)->where('state', 'pending')->count() >= 16) {
            return;
        }
        try {
            $this->authority->within($link, fn (Company $company, User $actor) => $this->authority->requireCurrent($company, $actor, $link->binding));
        } catch (AssistantStopped|AuthorizationException) {
            $event->update(['state' => 'suppressed']);

            return;
        }
        $command = null;
        if (isset($message['context']['from']) && $message['context']['from'] !== preg_replace('/[^0-9]/', '', config('assistant_messaging.display_number'))) {
            return;
        }
        if ($type === 'interactive' && ($message['interactive']['type'] ?? null) === 'button_reply') {
            $command = $this->consume($link, $message['context']['id'] ?? null, $message['interactive']['button_reply']['id'] ?? null);
        } elseif ($text !== '' && mb_strlen($text) <= 2000 && isset($message['context']['id'])) {
            $command = $this->consume($link, $message['context']['id'], null, $text);
        } elseif ($text !== '' && ! isset($message['context']) && mb_strlen($text) <= 2000
            && ! preg_match('/^(?:START\b|yes|ok|confirm|approve|نعم|موافق|تأكيد|اعتمد)[.! ]*$/iuD', $text)
            && ! str_starts_with($text, 'START ')) {
            $command = CashMessages::prepare($text) ?? ['action' => 'turn', 'data' => ['protocol_version' => 1, 'request_key' => (string) Str::uuid(),
                'input' => ['kind' => 'text', 'text' => $text]]];
        }
        if ($command === null || (isset($command['data']['workflow_version']) && ! $link->private_device)) {
            return;
        }
        DB::table('assistant_message_links')->where('binding', $link->binding)->where('last_inbound_at', '<', $sent)
            ->update(['last_inbound_at' => $sent]);
        $expires = $sent->addMinutes(5)->toDateTimeString();
        $event->update(['binding' => $link->binding, 'state' => 'pending', 'payload' => MessagingChannel::seal($command),
            'expires_at' => min($expires, $command['expires_at'] ?? $expires)]);
    }

    /** @param array<string,mixed> $message */
    private function sender(array $message, mixed $contacts, bool $status): Sender
    {
        if ($status) {
            return new Sender($message['recipient_user_id'] ?? null, $message['recipient_id'] ?? null);
        }
        $phone = $message['from'] ?? null;
        $userId = $message['from_user_id'] ?? null;
        if (! is_array($contacts) || ($phone === null && $userId === null)) {
            throw new InvalidArgumentException;
        }
        if ($contacts !== []) {
            $matches = array_filter($contacts, fn ($c) => ($phone !== null && ($c['wa_id'] ?? null) === $phone)
                || ($userId !== null && ($c['user_id'] ?? null) === $userId));
            $contact = reset($matches);
            if (count($matches) !== 1 || ($phone !== null && isset($contact['wa_id']) && $contact['wa_id'] !== $phone)
                || ($userId !== null && isset($contact['user_id']) && $contact['user_id'] !== $userId)) {
                throw new InvalidArgumentException;
            }
            $userId ??= $contact['user_id'] ?? null;
            $phone ??= $contact['wa_id'] ?? null;
        }

        return new Sender($userId, $phone);
    }

    /** Consume every sibling button on the exact sent card in the same transaction as inbox deduplication.
     * @return array<string,mixed>|null */
    private function consume(object $link, mixed $context, mixed $token, ?string $text = null): ?array
    {
        if (! is_string($context) || ($text === null && (! is_string($token) || ! preg_match('/^[0-9a-f]{64}$/D', $token)))) {
            return null;
        }
        $query = DB::table('assistant_message_outbox')->where('binding', $link->binding)->where('state', 'sent')
            ->where('kind', 'reply')->where('context', MessagingChannel::digest('context', $context))->where('expires_at', '>', now());
        $row = $query->lockForUpdate()->first();
        if (! $row || ! $row->payload) {
            return null;
        }
        $retained = MessagingChannel::open($row->payload);
        if ($text !== null) {
            $parent = $retained['correction'] ?? null;
            if (! $parent || ! $link->private_device || config('assistant_platform.workflows_enabled') !== true) {
                return null;
            }
            if ($parent['family'] === 'sale.cash.partial') {
                $change = PartialSaleText::correction($text, $parent['lines'], $parent['customer'] ?? null);
                if (! $change) {
                    return null;
                }
                $command = ['action' => 'revise', 'data' => $parent['data'] + ['change' => $change]];
            } else {
                $replacement = CashMessages::prepare($text);
                if (! $replacement || $replacement['family'] !== $parent['family']) {
                    return null;
                }
                $command = ['action' => 'revise', 'data' => $parent['data'] + ['text' => $text]];
            }
        } else {
            $command = $retained['actions'][MessagingChannel::digest('button', $token)] ?? null;
        }
        if (! $command || ! in_array($command['action'], ['confirm', 'revise', 'cancel', 'status'], true)
            || $command['data']['operation_ref'] !== $row->operation || ($command['data']['revision'] ?? null) !== $row->revision) {
            return null;
        }
        $query->update(['state' => 'consumed', 'payload' => null]);

        return $command + ['expires_at' => $row->expires_at];
    }
}
