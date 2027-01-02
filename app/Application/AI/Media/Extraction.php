<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use App\Support\Mobile\Contract\StrictJsonParser;

final class Extraction
{
    /** @return array<string,mixed> */
    public static function schema(string $purpose): array
    {
        $fields = [
            'transcript' => ['type' => 'string', 'maxLength' => 4096],
            'uncertain' => ['type' => 'boolean'],
        ];
        if ($purpose === 'vision') {
            $fields += [
                'document' => ['type' => 'string', 'enum' => ['supplier_invoice', 'other']],
                'supplier' => ['type' => 'string', 'maxLength' => 120],
                'number' => ['type' => 'string', 'maxLength' => 64],
                'page' => ['type' => 'integer', 'const' => 1],
            ];
        }

        return ['type' => 'object', 'additionalProperties' => false, 'properties' => $fields, 'required' => array_keys($fields)];
    }

    public static function parse(string $purpose, #[\SensitiveParameter] string $json, bool $editableAudio = false): string|InvoiceDocument|AudioTranscript
    {
        StrictJsonParser::parse($json);
        $value = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        $fields = self::schema($purpose)['properties'];
        $review = $purpose === 'audio' && $editableAudio;
        MediaUnavailable::check(is_array($value) && count($value) === count($fields)
            && is_bool($value['uncertain'] ?? null) && ($review || ! $value['uncertain']));
        foreach ($fields as $name => $rule) {
            if (isset($rule['maxLength'])) {
                self::checkText($value[$name] ?? null, $rule['maxLength']);
            }
        }
        if ($purpose === 'vision') {
            MediaUnavailable::check(($value['document'] ?? null) === 'supplier_invoice' && ($value['page'] ?? null) === 1
                && str_contains($value['transcript'], $value['supplier']) && str_contains($value['transcript'], $value['number']));

            return new InvoiceDocument($value['supplier'], $value['number']);
        }

        return $review ? new AudioTranscript($value['transcript'], $value['uncertain']) : $value['transcript'];
    }

    public static function checkText(#[\SensitiveParameter] mixed $text, int $limit): void
    {
        MediaUnavailable::check(is_string($text) && mb_strlen($text) <= $limit
            && preg_match('/[^\s\p{Cf}]/u', $text) === 1
            && preg_match('~[<>\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]|://|(?:javascript|data):~iu', $text) === 0);
    }
}
