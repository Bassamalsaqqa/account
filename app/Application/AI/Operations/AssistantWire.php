<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Mobile\Contract\Exceptions\CanonicalSerializationException;
use JsonException;
use stdClass;

final class AssistantWire
{
    /** @return array<string,mixed> */
    public static function parse(string $action, string $raw): array
    {
        try {
            $canonical = Json::serializeRaw($raw);
            $object = json_decode($canonical, flags: JSON_THROW_ON_ERROR);
            self::check($object instanceof stdClass);
            $message = json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
        } catch (CanonicalSerializationException|JsonException) {
            throw new AssistantFault;
        }
        self::check(is_int($message['protocol_version'] ?? null));
        if ($message['protocol_version'] !== 1) {
            throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
        }

        $parent = ['operation_ref', 'review_ref', 'revision'];
        $identity = ['operation_ref', 'client_event_id', 'payload_digest'];
        $fields = match ($action) {
            'capabilities' => ['card_versions'],
            'turn' => array_key_exists('context_ref', $message) ? ['input', 'context_ref'] : ['input'],
            'media/prepare' => ['content_type', 'byte_count'],
            'revise' => [...$parent, 'change'],
            'confirm' => [...$parent, 'client_event_id', 'payload_digest', 'review_digest', 'action_ref'],
            'status' => [...$identity, 'lookup_id'],
            'cancel' => $parent,
            default => throw new AssistantFault(404, 'NOT_FOUND'),
        };
        $fields[] = 'protocol_version';
        if ($action !== 'capabilities') {
            $fields[] = 'request_key';
        }
        self::fields($message, $fields);
        if ($action === 'capabilities') {
            $versions = $object->card_versions;
            self::check(is_array($versions) && count($versions) >= 1 && count($versions) <= 8);
            foreach ($versions as $version) {
                self::check(is_int($version) && $version >= 1 && $version <= 65535);
            }
            self::check(count(array_unique($versions)) === count($versions));
            if (! in_array(1, $versions, true)) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
        }
        if ($action === 'confirm') {
            $copy = $message;
            unset($copy['payload_digest']);
            if (! hash_equals(Json::computeDigest($copy), $message['payload_digest'])) {
                throw AssistantFault::conflict();
            }
        }
        if (isset($message['client_event_id'])) {
            self::check($message['client_event_id'] !== $message['request_key']);
        }

        return $message;
    }

    /** @param array<string,mixed> $data
     * @param  list<string>  $fields
     */
    private static function fields(array $data, array $fields): void
    {
        self::check(count($fields) === count($data) && array_diff($fields, array_keys($data)) === []);
        foreach ($data as $key => $value) {
            $valid = match ($key) {
                'kind', 'protocol_version', 'card_versions' => true,
                'input', 'change' => self::variant($key, $value),
                'byte_count', 'revision' => is_int($value) && $value > 0 && $value <= 2147483647,
                'content_type' => in_array($value, ['image/jpeg', 'image/png', 'audio/mp4', 'audio/ogg'], true),
                'text' => is_string($value) && mb_strlen($value) <= 4096 && preg_match('/\S/u', $value)
                    && ! preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u', $value),
                'quantity' => is_string($value) && preg_match('/^(?:0\.(?=[0-9]{1,6}$)[0-9]*[1-9][0-9]*|[1-9][0-9]{0,13}(?:\.[0-9]{1,6})?)$/D', $value),
                'unit_price', 'cash_received' => is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,13})\.[0-9]{2}$/D', $value),
                'payload_digest','review_digest' => is_string($value) && preg_match('/^sha256:[a-f0-9]{64}$/D', $value),
                'choice_ref','action_ref','media_ref' => is_string($value) && preg_match('/^[a-zA-Z0-9_-]{43}$/D', $value),
                'context_ref','request_key','client_event_id','lookup_id','operation_ref','review_ref','line_ref' => is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value),
                default => false,
            };
            self::check((bool) $valid);
        }
    }

    private static function variant(string $key, mixed $value): bool
    {
        self::check(is_array($value));
        $kind = $value['kind'] ?? null;
        $fields = $key === 'input' ? match ($kind) {
            'text' => ['text'],
            'media' => ['operation_ref', 'media_ref'],
            default => throw new AssistantFault,
        } : match ($kind) {
            'choose' => ['choice_ref'],
            'set_quantity' => ['line_ref', 'quantity'],
            'set_unit_price' => ['line_ref', 'unit_price'],
            'set_cash_received' => ['cash_received'],
            'refresh' => [],
            default => throw new AssistantFault,
        };
        self::fields($value, ['kind', ...$fields]);

        return true;
    }

    private static function check(bool $valid): void
    {
        if (! $valid) {
            throw new AssistantFault;
        }
    }
}
