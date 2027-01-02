<?php

declare(strict_types=1);

namespace App\Providers;

use App\Livewire\AI\AiSettings;
use App\Livewire\AI\AssistantEntry;
use App\Livewire\AI\AssistantLauncher;
use App\Livewire\AI\DeepSeekSetup;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

final class Phase12ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/assistant.php'));
        $this->loadRoutesFrom(base_path('routes/assistant-messaging.php'));

        // Automatic "ai" -> "Ai" discovery does not match the AI directory on Linux.
        Livewire::component('ai.assistant-entry', AssistantEntry::class);
        Livewire::component('ai.assistant-launcher', AssistantLauncher::class);
        Livewire::component('ai.deep-seek-setup', DeepSeekSetup::class);
        Livewire::component('ai.ai-settings', AiSettings::class);
        Livewire::component('ai.settings', AiSettings::class);
    }
}
