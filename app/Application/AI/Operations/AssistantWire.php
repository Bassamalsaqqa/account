<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Application\AI\AssistantReportPlan;
use App\Application\AI\Insights\StatementPolicy;
use App\Application\AI\Records\InventoryDirectories;
use App\Application\AI\Records\MasterRecordForm;
use App\Application\AI\Records\PartyEdits;
use App\Application\AI\Records\PayrollForm;
use App\Application\AI\Records\PayrollReversals;
use App\Application\AI\Records\ProductEdits;
use App\Application\AI\Records\PurchaseDraftForm;
use App\Application\AI\Records\PurchaseReturnForm;
use App\Application\AI\Records\QuotationConversion;
use App\Application\AI\Records\QuotationStatus;
use App\Application\AI\Records\RecordProfile;
use App\Application\AI\Records\SaleReturnForm;
use App\Application\AI\Records\SalesDraftForm;
use App\Application\AI\Records\StaffDirectory;
use App\Application\AI\Records\StockCorrectionForm;
use App\Application\AI\Records\StockTransferForm;
use App\Application\AI\Records\TradeOpeningForm;
use App\Application\AI\Workflows\CashWorkflows;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Mobile\Contract\Exceptions\CanonicalSerializationException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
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

        if (str_starts_with($action, 'aliases/')) {
            self::check(is_int($message['alias_version'] ?? null));
            if ($message['alias_version'] !== 1) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
            $extra = match ($action) {
                'aliases/lookup' => [],
                'aliases/remember' => ['party_code', 'party_id', 'party_label', 'memory_revision'],
                'aliases/forget' => ['revision'],
                default => throw new AssistantFault(404, 'NOT_FOUND'),
            };
            self::fields($message, ['protocol_version', 'alias_version', 'request_key', 'nickname', ...$extra]);
            self::check($action !== 'aliases/remember' || isset($message['party_id']));

            return $message;
        }
        if (str_starts_with($action, 'sharing/')) {
            self::check(is_int($message['sharing_version'] ?? null));
            if ($message['sharing_version'] !== 1) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
            $decision = ['request_key', 'review_ref', 'review_digest', 'share_id', 'channel', 'scope'];
            $fields = match ($action) {
                'sharing/capabilities' => [],
                'sharing/review' => ['request_key', 'party_id', 'party_code', 'from', 'to', 'channel', 'scope'],
                'sharing/status' => $decision,
                'sharing/approve' => [...$decision, 'approved'],
                default => throw new AssistantFault(404, 'NOT_FOUND'),
            };
            self::fields($message, ['protocol_version', 'sharing_version', ...$fields]);
            if ($action === 'sharing/review') {
                $utc = new DateTimeZone('UTC');
                $start = new DateTimeImmutable($message['from'], $utc);
                $end = new DateTimeImmutable($message['to'], $utc);
                self::check(isset($message['party_id']) && $start <= $end && $start->diff($end)->days < AssistantReportPlan::MAX_INCLUSIVE_DAYS);
            } elseif (isset($message['review_ref'])) {
                self::check($message['review_ref'] !== $message['request_key']);
            }

            return $message;
        }

        $staffReport = str_starts_with($action, 'staff_reports/');
        if ($staffReport || str_starts_with($action, 'statements/')) {
            $version = $staffReport ? 'staff_report_version' : 'statement_version';
            self::check(is_int($message[$version] ?? null));
            if ($message[$version] !== 1) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
            $fields = match ($action) {
                'statements/capabilities', 'staff_reports/capabilities' => [],
                'staff_reports/search' => ['request_key', 'query'],
                'statements/read', 'staff_reports/read' => ['request_key', 'metric', 'party_code', 'party_id', 'page', 'currency', 'from', 'to'],
                default => throw new AssistantFault(404, 'NOT_FOUND'),
            };
            self::fields($message, ['protocol_version', $version, ...$fields]);
            if (str_ends_with($action, '/read')) {
                self::check($staffReport === ($message['metric'] === StatementPolicy::STAFF_KEY));
                self::check($message['page'] === 1 || $message['party_id'] !== null);
                $utc = new DateTimeZone('UTC');
                $start = new DateTimeImmutable($message['from'], $utc);
                $end = new DateTimeImmutable($message['to'], $utc);
                self::check($start <= $end && $start->diff($end)->days < AssistantReportPlan::MAX_INCLUSIVE_DAYS);
            }

            return $message;
        }

        $parent = ['operation_ref', 'review_ref', 'revision'];
        if (str_starts_with($action, 'profiles/')) {
            self::check(is_int($message['profile_version'] ?? null));
            if ($message['profile_version'] !== 1) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
            $fields = match ($action) {
                'profiles/capabilities','profiles/workspace' => [],
                'profiles/forget' => ['request_key'],
                'profiles/ask' => array_key_exists('context_ref', $message) ? ['request_key', 'text', 'context_ref'] : ['request_key', 'text'],
                'profiles/consent' => ['request_key', 'purpose', 'allowed', 'revision'],
                'profiles/handoff' => [...$parent, 'request_key', 'destination'],
                'profiles/resume' => ['request_key', 'operation_ref', 'handoff_ref'],
                'profiles/media/review' => ['request_key', 'operation_ref', 'media_ref'],
                'profiles/media/accept' => [...$parent, 'request_key', 'text'],
                default => throw new AssistantFault(404, 'NOT_FOUND'),
            };
            self::fields($message, ['protocol_version', 'profile_version', ...$fields]);
            if (isset($message['text'])) {
                self::check(! preg_match('/[\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $message['text']));
            }

            return $message;
        }
        $cash = str_starts_with($action, 'workflows/');
        $profile = RecordProfile::tryFrom(explode('/', $action, 2)[0]);
        $records = $profile !== null;
        if ($profile !== null) {
            $recordVersion = $profile->field();
            self::check(is_int($message[$recordVersion] ?? null));
            if ($message[$recordVersion] !== 1) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
            $action = explode('/', $action, 2)[1];
            if ($profile === RecordProfile::Records && $action === 'menu') {
                self::fields($message, ['protocol_version', 'record_version', 'menu_version', 'profiles']);
                self::check(is_int($message['menu_version']));
                if ($message['menu_version'] !== 1) {
                    throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
                }
                $profiles = $object->profiles;
                self::check(is_array($profiles) && ($profiles[0] ?? null) === $profile->value
                    && count($profiles) <= count(RecordProfile::cases()));
                foreach ($profiles as $name) {
                    self::check(is_string($name) && RecordProfile::tryFrom($name) !== null);
                }
                self::check(count(array_unique($profiles)) === count($profiles));

                return $message;
            }
            if ($profile->editsDraft() && $action === 'open') {
                self::fields($message, ['protocol_version', $recordVersion, 'action', 'source']);
                self::check(in_array($message['action'], $profile->actions(), true));

                return $message;
            }
            self::check(in_array($action, $profile->verbs(), true));
            if (in_array($action, ['prepare', 'revise'], true)) {
                self::check(($object->form ?? null) instanceof stdClass && is_string($message['action'] ?? null));
                self::check(in_array($message['action'], $profile->actions(), true));
                // Preserve the difference between a list and a JSON object with numeric keys.
                self::check(! property_exists($object->form, 'lines') || is_array($object->form->lines));
                try {
                    match ($message['action']) {
                        'purchase.receive_unpaid' => count($message['form']) === 2 && ($object->form->received_in_full ?? null) === true
                            && self::uuid($object->form->source ?? null) && $object->form->source !== ($message['request_key'] ?? null)
                            ? true : throw new InvalidArgumentException,
                        'sale.post_credit' => self::check(count($message['form']) === 1 && self::uuid($object->form->source ?? null)
                            && $object->form->source !== ($message['request_key'] ?? null)),
                        'sale.edit', 'quotation.edit', 'purchase.edit' => self::checkDraftForm($object->form, $message),
                        'employee.advance.reverse', 'salary.entry.reverse', 'salary.payment.reverse' => PayrollReversals::normalize($message['form']),
                        'employee.advance', 'salary.entry', 'salary.payment' => PayrollForm::normalize($message['action'], $message['form']),
                        'employee.create', 'employee.edit' => StaffDirectory::normalize($message['action'], $message['form']),
                        'unit.create', 'unit.edit', 'warehouse.create', 'warehouse.edit' => InventoryDirectories::normalize($message['action'], $message['form']),
                        'quotation.mark_sent', 'quotation.reopen', 'quotation.accept', 'quotation.reject' => QuotationStatus::normalize($message['form']),
                        'purchase.draft' => PurchaseDraftForm::normalize($message['form']),
                        'stock.increase', 'stock.increase_priced', 'stock.decrease', 'stock.damage', 'stock.dispose', 'stock.opening' => StockCorrectionForm::normalize($message['action'], $message['form']),
                        'customer.opening', 'vendor.opening' => TradeOpeningForm::normalize($message['action'], $message['form']),
                        'sale.return' => SaleReturnForm::normalize($message['form']),
                        'purchase.return' => PurchaseReturnForm::normalize($message['form']),
                        'stock.transfer' => StockTransferForm::normalize($message['form']),
                        'product.edit' => ProductEdits::normalize($message['action'], $message['form']),
                        'customer.edit', 'vendor.edit' => PartyEdits::normalize($message['action'], $message['form']),
                        'quotation.convert' => QuotationConversion::normalize($message['form']),
                        'customer.create', 'vendor.create', 'product.create' => MasterRecordForm::normalize($message['action'], $message['form']),
                        'sale.draft', 'quotation.draft' => SalesDraftForm::normalize($message['form'], $message['action'] === 'sale.draft'),
                        default => throw new AssistantFault,
                    };
                } catch (InvalidArgumentException) {
                    throw new AssistantFault(422, 'CANNOT_PREPARE');
                }
            }
        }
        if ($cash) {
            self::check(is_int($message['workflow_version'] ?? null));
            if ($message['workflow_version'] !== 1) {
                throw new AssistantFault(422, 'UNSUPPORTED_VERSION');
            }
            $action = substr($action, 10);
            self::check(in_array($action, CashWorkflows::VERBS, true));
        }
        $identity = ['operation_ref', 'client_event_id', 'payload_digest'];
        $fields = match ($action) {
            'capabilities' => $cash || $records ? [] : ['card_versions'],
            'prepare' => $records ? ['action', 'form'] : ($cash ? ['text'] : throw new AssistantFault),
            'turn' => array_key_exists('context_ref', $message) ? ['input', 'context_ref'] : ['input'],
            'media/prepare' => ['content_type', 'byte_count'],
            'revise' => $records ? [...$parent, 'action', 'form'] : [...$parent, $cash ? 'text' : 'change'],
            'confirm' => [...$parent, 'client_event_id', 'payload_digest', 'review_digest', 'action_ref'],
            'status' => [...$identity, 'lookup_id'],
            'cancel' => $parent,
            'sale-handoff' => [...$parent, 'review_digest'],
            default => throw new AssistantFault(404, 'NOT_FOUND'),
        };
        if ($cash) {
            $fields[] = 'workflow_version';
            if (is_string($message['text'] ?? null)) {
                self::check(! preg_match('/[\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $message['text']));
            }
        }
        if ($profile !== null) {
            $fields[] = $profile->field();
            if (property_exists($object, 'reselect_lines')) {
                self::check(($profile === RecordProfile::Records && $action === 'revise' && $message['action'] === 'sale.draft')
                    || ($profile === RecordProfile::Drafts && in_array($action, ['prepare', 'revise'], true) && $message['action'] === 'sale.edit'));
                $lines = $profile === RecordProfile::Records ? $message['form']['lines'] : $message['form']['proposed']['lines'];
                self::check(is_array($object->reselect_lines) && $object->reselect_lines !== []);
                $last = -1;
                foreach ($object->reselect_lines as $index) {
                    self::check(is_int($index) && $index > $last && $index < count($lines) && $index < 12);
                    $last = $index;
                }
                $fields[] = 'reselect_lines';
            }
        }
        $fields[] = 'protocol_version';
        if ($action !== 'capabilities') {
            $fields[] = 'request_key';
        }
        self::fields($message, $fields);
        if (! $cash && ! $records && $action === 'capabilities') {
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

        if ($cash || $records || $action === 'sale-handoff') {
            $ids = array_intersect_key($message, array_flip(['operation_ref', 'review_ref', 'lookup_id', 'request_key', 'client_event_id']));
            self::check(count($ids) === count(array_unique($ids)));
        }

        return $message;
    }

    /** @param array<string,mixed> $message */
    private static function checkDraftForm(stdClass $form, array $message): void
    {
        self::check(count($message['form']) === 2 && self::uuid($form->source ?? null)
            && ($form->proposed ?? null) instanceof stdClass && is_array($form->proposed->lines ?? null));
        self::check(! in_array($form->source, [$message['request_key'] ?? null, $message['operation_ref'] ?? null, $message['review_ref'] ?? null], true));
        if ($message['action'] === 'purchase.edit') {
            PurchaseDraftForm::normalize($message['form']['proposed']);

            return;
        }
        SalesDraftForm::normalize($message['form']['proposed'], $message['action'] === 'sale.edit');
    }

    /** @param array<string,mixed> $data
     * @param  list<string>  $fields
     */
    private static function fields(array $data, array $fields): void
    {
        self::check(count($fields) === count($data) && array_diff($fields, array_keys($data)) === []);
        foreach ($data as $key => $value) {
            $valid = match ($key) {
                'kind', 'protocol_version', 'statement_version', 'staff_report_version', 'profile_version','workflow_version', 'card_versions', 'menu_version', 'profiles', 'record_version', 'update_version', 'draft_version', 'catalog_version', 'directory_version', 'staff_version', 'payroll_version', 'payroll_reversal_version', 'quote_version', 'purchase_version', 'inventory_version', 'amendment_version', 'correction_version', 'stock_opening_version', 'opening_version', 'return_version', 'posting_version', 'receiving_version', 'action', 'form', 'reselect_lines' => true,
                'approved' => $value === true,
                'sharing_version', 'alias_version' => $value === 1,
                'memory_revision' => self::uuid($value),
                'party_label' => StatementPolicy::reference($value, 200),
                'nickname' => StatementPolicy::staffReference($value, 48),
                'channel' => $value === 'synthetic_whatsapp',
                'scope' => $value === 'all_currencies',
                'share_id' => is_string($value) && preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value),
                'metric' => in_array($value, StatementPolicy::KEYS, true),
                'query' => StatementPolicy::staffReference($value, 64) && mb_strlen($value) >= 2,
                'party_code' => isset($data['staff_report_version'])
                    ? StatementPolicy::staffReference($value, 32)
                    : StatementPolicy::reference($value, 64),
                'party_id' => $value === null || (is_string($value) && preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value)),
                'page' => is_int($value) && $value >= 1 && $value <= 10000,
                'currency' => is_string($value) && preg_match('/\A[A-Z]{3}\z/', $value),
                'from', 'to' => StockCorrectionForm::validDate($value),
                'allowed' => is_bool($value),
                'purpose' => in_array($value, ['memory', 'audio', 'vision', 'alerts'], true),
                'destination' => in_array($value, ['web', 'native', 'messaging'], true),
                'input', 'change' => self::variant($key, $value),
                'byte_count', 'revision' => $key === 'revision' && (isset($data['purpose']) || isset($data['alias_version'])) ? self::uuid($value)
                    : is_int($value) && $value > 0 && $value <= 2147483647,
                'content_type' => in_array($value, ['image/jpeg', 'image/png', 'audio/mp4', 'audio/ogg'], true),
                'text' => is_string($value) && mb_strlen($value) <= 4096 && preg_match('/\S/u', $value)
                    && ! preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u', $value),
                'quantity' => is_string($value) && preg_match('/^(?:0\.(?=[0-9]{1,6}$)[0-9]*[1-9][0-9]*|[1-9][0-9]{0,13}(?:\.[0-9]{1,6})?)$/D', $value),
                'unit_price', 'cash_received' => is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,13})\.[0-9]{2}$/D', $value),
                'payload_digest','review_digest' => is_string($value) && preg_match('/^sha256:[a-f0-9]{64}$/D', $value),
                'choice_ref','action_ref','media_ref','handoff_ref' => is_string($value) && preg_match('/^[a-zA-Z0-9_-]{43}$/D', $value),
                'source','context_ref','request_key','client_event_id','lookup_id','operation_ref','review_ref','line_ref' => self::uuid($value),
                default => false,
            };
            self::check((bool) $valid);
        }
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value) === 1;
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
