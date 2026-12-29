<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

final readonly class SyntheticAdapter implements ExtractionAdapter
{
    public function __construct(private ?string $json = null, private int $units = 0) {}

    public function extract(string $model, string $format, #[\SensitiveParameter] string $content, array $schema, int $outputLimit): array
    {
        MediaUnavailable::check(app()->environment('testing') && $this->json !== null);

        return ['json' => $this->json, 'units' => $this->units];
    }
}
