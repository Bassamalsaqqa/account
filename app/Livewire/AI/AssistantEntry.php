<?php

declare(strict_types=1);

namespace App\Livewire\AI;

use App\Application\AI\AssistantRecordContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

final class AssistantEntry extends Component
{
    use BindsAssistantConversation;

    #[Locked]
    public string $context;

    /** @var array{type: string, public_id: string}|null */
    #[Locked]
    public ?array $record = null;

    #[Locked]
    public bool $panelMounted = false;

    public function mount(string $context): void
    {
        abort_unless($this->bindConversation(), 403);
        $this->context = $context;
        $this->record = AssistantRecordContext::fromRoute();
    }

    public function hydrate(): void
    {
        $this->assertConversationContext();
    }

    #[On('ai:open-assistant')]
    public function showAssistant(): void
    {
        $this->panelMounted = true;
    }

    public function render(): View
    {
        return view('livewire.ai.assistant-entry');
    }
}
