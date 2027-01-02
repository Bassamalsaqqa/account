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

    public function test_record_forms_have_a_closed_version_and_confirmation_identity(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../../../contracts/assistant/records/v1/examples.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $verb => $exchanges) {
            foreach ($exchanges as $exchange) {
                $request = $exchange['request'];
                $wire = json_encode($request, JSON_THROW_ON_ERROR);
                self::assertEquals($request, AssistantWire::parse('records/'.$verb, $wire));
                $this->reject('workflows/'.$verb, $wire);
                foreach ([['record_version' => 2], ['company_id' => 'foreign'], ['workflow_version' => 1]] as $invalid) {
                    $this->reject('records/'.$verb, json_encode($invalid + $request, JSON_THROW_ON_ERROR));
                }
            }
        }
        $input = $cases['prepare'][4]['request'];
        $line = $input['form']['lines'][0];
        foreach ([['unit_price' => 2], ['quantity' => '0.00'], ['quantity' => '2.0000001'], ['post' => true],
            ['product_id' => 1], ['tax_code' => str_repeat('x', 33)]] as $bad) {
            $input['form']['lines'] = [$bad + $line];
            $this->reject('records/prepare', json_encode($input, JSON_THROW_ON_ERROR));
        }
        foreach ([(object) [$line], [], array_fill(0, 13, $line)] as $bad) {
            $input['form']['lines'] = $bad;
            $this->reject('records/prepare', json_encode($input, JSON_THROW_ON_ERROR));
        }
        $party = $cases['prepare'][0]['request'];
        foreach ([['name_en' => null], ['phone' => 50], ['code' => "A\u{202e}"], ['credit_limit' => '1.00'], ['active' => false]] as $bad) {
            $this->reject('records/prepare', json_encode(['form' => $bad + $party['form']] + $party, JSON_THROW_ON_ERROR));
        }
        $confirm = $cases['confirm'][0]['request'];
        $this->reject('records/confirm', json_encode(['revision' => 99] + $confirm, JSON_THROW_ON_ERROR));
        $this->reject('records/confirm', json_encode(['action' => 'sale.draft'] + $confirm, JSON_THROW_ON_ERROR));
        $this->reject('records/revise', json_encode($party, JSON_THROW_ON_ERROR));
    }

    public function test_update_profile_cannot_import_record_approvals_or_alter_a_quotation(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../../../contracts/assistant/updates/v1/examples.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $verb => $exchanges) {
            foreach ($exchanges as $exchange) {
                $request = $exchange['request'];
                $wire = json_encode($request, JSON_THROW_ON_ERROR);
                self::assertEquals($request, AssistantWire::parse('updates/'.$verb, $wire));
                $this->reject('records/'.$verb, $wire);
                foreach ([['update_version' => 2], ['record_version' => 1], ['post' => true], ['company_id' => 'foreign']] as $invalid) {
                    $this->reject('updates/'.$verb, json_encode($invalid + $request, JSON_THROW_ON_ERROR));
                }
            }
        }
        $input = $cases['prepare'][0]['request'];
        foreach ([['quotation_number' => null], ['warehouse' => 1], ['quotation_number' => str_repeat('Q', 65)],
            ['lines' => []], ['discount' => '1.00'], ['invoice_id' => 1], ['customer' => 'another']] as $change) {
            $this->reject('updates/prepare', json_encode(['form' => $change + $input['form']] + $input, JSON_THROW_ON_ERROR));
        }
        $this->reject('updates/prepare', json_encode(['action' => 'quotation.draft'] + $input, JSON_THROW_ON_ERROR));
        unset($input['update_version']);
        $this->reject('records/prepare', json_encode(['record_version' => 1] + $input, JSON_THROW_ON_ERROR));
        $party = $cases['prepare'][1]['request'];
        foreach ([[], ['phone' => ''], ['name_ar' => null], ['credit_limit' => '1.00'], ['preferred_locale' => 'fr']] as $invalid) {
            $party['form']['changes'] = $invalid;
            $this->reject('updates/prepare', json_encode($party, JSON_THROW_ON_ERROR));
        }
        $confirm = $cases['confirm'][0]['request'];
        unset($confirm['update_version']);
        $this->reject('records/confirm', json_encode(['record_version' => 1] + $confirm, JSON_THROW_ON_ERROR));
    }

    public function test_reopening_and_catalogue_commands_have_distinct_closed_envelopes(): void
    {
        foreach (['drafts' => 'draft_version', 'catalog' => 'catalog_version', 'directories' => 'directory_version', 'staff' => 'staff_version', 'payroll' => 'payroll_version', 'payroll_reversals' => 'payroll_reversal_version', 'quotes' => 'quote_version', 'purchases' => 'purchase_version', 'inventory' => 'inventory_version', 'amendments' => 'amendment_version', 'corrections' => 'correction_version', 'openings' => 'opening_version', 'posting' => 'posting_version', 'receiving' => 'receiving_version', 'stock_openings' => 'stock_opening_version'] as $profile => $key) {
            $data = json_decode(file_get_contents(__DIR__.'/../../../contracts/assistant/'.$profile.'/v1/examples.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($data as $verb => $examples) {
                foreach ($examples as $example) {
                    $input = $example['request'];
                    $message = json_encode($input, JSON_THROW_ON_ERROR);
                    self::assertEquals($input, AssistantWire::parse($profile.'/'.$verb, $message));
                    foreach (['records', 'updates', 'catalog', 'drafts', 'directories', 'staff', 'payroll', 'payroll_reversals', 'quotes', 'purchases', 'inventory', 'amendments', 'corrections', 'openings', 'posting', 'receiving', 'stock_openings'] as $wrong) {
                        if ($wrong !== $profile) {
                            $this->reject($wrong.'/'.$verb, $message);
                        }
                    }
                    foreach ([[$key => 2], ['record_version' => 1], ['post' => true]] as $change) {
                        $this->reject($profile.'/'.$verb, json_encode($change + $input, JSON_THROW_ON_ERROR));
                    }
                }
            }
            $request = $data['prepare'][0]['request'];
            if (in_array($profile, ['directories', 'staff', 'payroll', 'payroll_reversals', 'quotes', 'purchases', 'inventory', 'corrections', 'openings', 'posting', 'receiving', 'stock_openings'], true)) {
                foreach (['active', 'send', 'warehouse_id', 'payment', 'status'] as $forbidden) {
                    $this->reject($profile.'/prepare', json_encode(['form' => [$forbidden => true] + $request['form']] + $request, JSON_THROW_ON_ERROR));
                }

                continue;
            }
            if ($profile === 'catalog') {
                foreach ([['sku' => 105], ['changes' => ['sale_price' => '0.001']], ['changes' => ['cost' => '1.00']]] as $change) {
                    $this->reject('catalog/prepare', json_encode(['form' => $change + $request['form']] + $request, JSON_THROW_ON_ERROR));
                }

                continue;
            }
            $open = $data['open'][0]['request'];
            foreach ([['source' => '1'], ['action' => 'quotation.convert'], ['request_key' => $open['source']]] as $change) {
                $this->reject($profile.'/open', json_encode($change + $open, JSON_THROW_ON_ERROR));
            }
            $request['form']['source'] = $request['request_key'];
            $this->reject($profile.'/prepare', json_encode($request, JSON_THROW_ON_ERROR));
            $request = $data['prepare'][0]['request'];
            $request['form']['proposed']['lines'] = (object) $request['form']['proposed']['lines'];
            $this->reject($profile.'/prepare', json_encode($request, JSON_THROW_ON_ERROR));
        }
    }

    public function test_statement_requests_require_exact_identity_and_dates_and_do_not_change_existing_reads(): void
    {
        $examples = json_decode(file_get_contents(__DIR__.'/../../../contracts/assistant/statements/v1/examples.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($examples as $verb => $pairs) {
            foreach ($pairs as $pair) {
                $wire = json_encode($pair['request'], JSON_THROW_ON_ERROR);
                self::assertEquals($pair['request'], AssistantWire::parse('statements/'.$verb, $wire));
                $this->reject('profiles/ask', $wire);
            }
        }

        $read = $examples['read'][0]['request'];
        foreach ([['statement_version' => 2], ['metric' => 'sales.summary'], ['party_code' => "A\u{061C}"],
            ['party_code' => ' 001'], ['party_code' => '001 '], ['currency' => 'ils'], ['party_id' => 1],
            ['party_id' => '123'], ['page' => '1'], ['page' => 2, 'party_id' => null], ['page' => 10001],
            ['from' => '2024-02-30'], ['to' => '2023-12-31'], ['to' => '2025-01-01'], ['other' => true]] as $change) {
            $this->reject('statements/read', json_encode($change + $read, JSON_THROW_ON_ERROR));
        }
    }

    public function test_employee_reports_reject_cross_profile_inputs_and_unbound_pages(): void
    {
        $pairs = json_decode(file_get_contents(__DIR__.'/../../../contracts/assistant/staff_reports/v1/examples.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($pairs as $verb => $examples) {
            foreach ($examples as $example) {
                $wire = json_encode($example['request'], JSON_THROW_ON_ERROR);
                self::assertEquals($example['request'], AssistantWire::parse('staff_reports/'.$verb, $wire));
                $this->reject('statements/'.$verb, $wire);
                $this->reject('staff_reports/'.$verb, json_encode(['statement_version' => 1] + $example['request'], JSON_THROW_ON_ERROR));
            }
        }
        $read = $pairs['read'][0]['request'];
        foreach ([['metric' => 'customers.statement'], ['page' => 2, 'party_id' => null], ['party_code' => str_repeat('0', 33)],
            ['from' => '2025-02-29'], ['party_code' => "A\u{200b}"], ['staff_report_version' => 2]] as $change) {
            $this->reject('staff_reports/read', json_encode($change + $read, JSON_THROW_ON_ERROR));
        }
        unset($read['staff_report_version']);
        $this->reject('statements/read', json_encode(['statement_version' => 1] + $read, JSON_THROW_ON_ERROR));
        foreach (['A', "بي\u{200f}", ' 001', "A\nB", str_repeat('س', 65), 12] as $bad) {
            $this->reject('staff_reports/search', json_encode(['query' => $bad] + $pairs['search'][0]['request'], JSON_THROW_ON_ERROR));
        }
    }

    public function test_return_requests_require_an_original_document_and_a_distinct_posting_profile(): void
    {
        $dir = __DIR__.'/../../../contracts/assistant/returns/v1/';
        $examples = json_decode(file_get_contents($dir.'examples.json'), true, flags: JSON_THROW_ON_ERROR);
        $purchases = json_decode(file_get_contents($dir.'purchase-examples.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ([$examples, $purchases] as $fixtures) {
            foreach ($fixtures as $verb => $pairs) {
                foreach ($pairs as $pair) {
                    $request = $pair['request'];
                    $wire = json_encode($request, JSON_THROW_ON_ERROR);
                    self::assertEquals($request, AssistantWire::parse('returns/'.$verb, $wire));
                    $this->reject('openings/'.$verb, $wire);
                    if (isset($request['action'])) {
                        $request['action'] = $request['action'] === 'sale.return' ? 'purchase.return' : 'sale.return';
                        $this->reject('returns/'.$verb, json_encode($request, JSON_THROW_ON_ERROR));
                    }
                }
            }
        }

        $request = $examples['prepare'][0]['request'];
        foreach ([['quantity' => '0'], ['quantity' => '1.0000001'], ['invoice_number' => ''], ['sku' => ' PAD'],
            ['reason' => ''], ['refund' => true], ['warehouse_id' => 1], ['disposition' => 'damage']] as $change) {
            $this->reject('returns/prepare', json_encode(['form' => $change + $request['form']] + $request, JSON_THROW_ON_ERROR));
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
