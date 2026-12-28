<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

trait HasCatalogFeedback
{
    public ?string $successMessage = null;

    public ?string $errorMessage = null;

    protected function resetCatalogFeedback(): void
    {
        $this->resetErrorBag();
        $this->successMessage = null;
        $this->errorMessage = null;
    }

    public function updatedShowModal(): void
    {
        if (! $this->showModal) {
            $this->resetCatalogFeedback();
        }
    }

    /** @param  class-string|null  $editingModel */
    protected function catalogFailure(Throwable $failure, ?string $editingModel = null): void
    {
        if ($failure instanceof ModelNotFoundException && $editingModel !== null
            && $failure->getModel() === $editingModel && $this->editingId !== null && $this->showModal) {
            $this->errorMessage = __('inventory.catalog_record_unavailable');

            return;
        }

        if ($failure instanceof AuthorizationException || $failure instanceof ModelNotFoundException
            || $failure instanceof HttpExceptionInterface || $failure instanceof ValidationException) {
            throw $failure;
        }

        report($failure);
        $this->successMessage = null;
        $this->errorMessage = __('inventory.catalog_change_failed');
    }
}
