<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

/** Editable evidence. It cannot be passed to a command as instruction text. */
final readonly class AudioTranscript
{
    public function __construct(#[\SensitiveParameter] public string $text, public bool $uncertain) {}
}
