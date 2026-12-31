<?php

declare(strict_types=1);

namespace App\Application\AI\Reads;

use App\Application\AI\Operations\AssistantFault;
use App\Models\Customer;
use App\Models\Vendor;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Verify against the entire freshly locked set. No client record ID is accepted. */
final readonly class BalanceChoices
{
    public function __construct(private string $authority, private ?string $selection) {}

    /**
     * @param  list<Customer|Vendor>  $matches
     * @return Customer|Vendor|array<string,mixed>
     */
    public function resolve(array $matches, string $role, string $text): Customer|Vendor|array
    {
        if ($this->selection === null && count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) < 2 || count($matches) > 5) {
            throw $this->selection === null ? new InvalidArgumentException : AssistantFault::denied();
        }
        $now = now()->timestamp;
        $expires = $this->selection === null ? $now + 300 : (int) substr($this->selection, 0, 10);
        if ($expires <= $now || $expires > $now + 300) {
            throw AssistantFault::denied();
        }

        $scope = [];
        foreach ($matches as $party) {
            if (! $party->active) {
                throw $this->selection === null ? new InvalidArgumentException : AssistantFault::denied();
            }
            $scope[] = [$party->id, $party->public_id, $party->name_ar, $party->name_en, $party->code];
        }
        $binding = json_encode(['balance-choice-v1', $this->authority, app()->getLocale(), $role, $text, $expires, $scope], JSON_THROW_ON_ERROR);
        $choices = [];
        foreach ($matches as $party) {
            $token = $expires.hash_hmac('sha256', $binding.'|'.$party->public_id, app('encrypter')->getKey());
            if ($this->selection !== null) {
                if (hash_equals($token, $this->selection)) {
                    return $party;
                }

                continue;
            }
            $code = trim((string) $party->code);
            $code = $code === '' ? null : $code;
            if ($code !== null && ! preg_match('/^(?=.*\S)[^\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]{1,64}$/uD', $code)) {
                throw new InvalidArgumentException;
            }
            $identity = AssistantReads::identity($party->public_id, $party->displayName());
            $display = static fn (string $value): string => preg_replace('/[\s\p{Cf}]+/u', ' ', trim($value)) ?? '';
            foreach ($choices as $other) {
                if ($display($identity['label']) === $display($other['label']) && $display((string) $code) === $display((string) $other['code'])) {
                    throw new InvalidArgumentException;
                }
            }
            $choices[] = $identity + compact('code', 'token');
        }
        if ($this->selection !== null) {
            throw AssistantFault::denied();
        }

        return ['kind' => 'balance_choices', 'role' => $role, 'choices' => $choices,
            'expires_at' => CarbonImmutable::createFromTimestampUTC($expires)->toIso8601ZuluString()];
    }
}
