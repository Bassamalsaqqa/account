<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use Illuminate\Console\Command;

final class PruneAssistantMedia extends Command
{
    protected $signature = 'assistant:prune-media';

    protected $description = 'Remove expired private assistant uploads and permits';

    public function handle(AssistantMedia $media): int
    {
        $this->info('Removed '.$media->prune().' expired uploads.');

        return self::SUCCESS;
    }
}
