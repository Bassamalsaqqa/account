<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

interface ExtractionAdapter
{
    /** No history, credentials, actor, private handles, or tools.
     * @param  array<string,mixed>  $schema
     * @return array{json:string,units:mixed} Provider usage requires runtime validation.
     */
    public function extract(string $model, string $format, #[\SensitiveParameter] string $content, array $schema, int $outputLimit): array;
}
