<?php

declare(strict_types=1);

namespace App\Livewire\AI;

use App\Support\Tenancy\CompanyContext;
use Livewire\Attributes\Locked;

trait BindsAssistantConversation
{
    #[Locked]
    public ?int $conversationCompanyId = null;

    #[Locked]
    public ?int $conversationActorId = null;

    #[Locked]
    public ?string $conversationSessionHash = null;

    private function bindConversation(): bool
    {
        $context = app(CompanyContext::class);
        if (! auth()->check() || ! $context->hasCompany()) {
            return false;
        }

        $this->conversationCompanyId = (int) $context->companyId();
        $this->conversationActorId = (int) auth()->id();
        $this->conversationSessionHash = hash('sha256', session()->getId());

        return true;
    }

    private function matchesConversationContext(): bool
    {
        $context = app(CompanyContext::class);

        return auth()->check() && $context->hasCompany()
            && $this->conversationCompanyId === (int) $context->companyId()
            && $this->conversationActorId === (int) auth()->id()
            && hash_equals($this->conversationSessionHash ?? '', hash('sha256', session()->getId()));
    }

    private function assertConversationContext(): void
    {
        abort_unless($this->matchesConversationContext(), 403);
    }
}
