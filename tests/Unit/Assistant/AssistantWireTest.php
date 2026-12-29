<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantWire;
use PHPUnit\Framework\TestCase;

final class AssistantWireTest extends TestCase
{
    public function test_only_closed_messages_with_exact_confirmation_proofs_are_accepted(): void
    {
        $sale = json_decode(file_get_contents(__DIR__.'/../../../contracts/assistant/v1/examples/sale.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['capabilities', 'turn', 'edit' => 'revise', 'confirm', 'lookup' => 'status', 'cancel'] as $example => $action) {
            $message = $sale[is_int($example) ? $action : $example];
            self::assertEquals($message, AssistantWire::parse($action, json_encode($message, JSON_THROW_ON_ERROR)));
            $this->reject($action, json_encode($message + ['company_id' => 'no'], JSON_THROW_ON_ERROR));
        }
        $edit = $sale['edit'];
        foreach ([['kind' => 'approve'], ['kind' => 'refresh', 'price' => '0.00'],
            ['kind' => 'set_quantity', 'quantity' => '0.00000', 'line_ref' => $edit['request_key']],
            ['kind' => 'set_cash_received', 'cash_received' => 12],
            ['kind' => 'choose', 'choice_ref' => str_repeat('z', 43)."\n"]] as $change) {
            $this->reject('revise', json_encode(['change' => $change] + $edit, JSON_THROW_ON_ERROR));
        }
        $this->reject('confirm', json_encode(['revision' => 999] + $sale['confirm'], JSON_THROW_ON_ERROR));
        $this->reject('confirm', json_encode(['action_ref' => str_repeat('a', 43)] + $sale['confirm'], JSON_THROW_ON_ERROR));
        foreach (['[1.0]', '[1,1]', '{"0":1}', '[true]', '[-0]', '[1e0]', '[1],"protocol_version":1'] as $raw) {
            $this->reject('capabilities', '{"protocol_version":1,"card_versions":'.$raw.'}');
        }
    }

    private function reject(string $action, string $raw): void
    {
        try {
            AssistantWire::parse($action, $raw);
            self::fail('Invalid message was accepted');
        } catch (AssistantFault $fault) {
            self::assertContains($fault->status, [400, 409, 422]);
        }
    }
}
