<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Exceptions\NoActiveCompanyException;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait ResolvesSalesInvoiceErrors
{
    protected function resolveUserErrorMessage(\Throwable $e): string
    {
        if ($e instanceof AuthorizationException
            || $e instanceof NoActiveCompanyException
            || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
            throw $e;
        }

        if ($e instanceof \InvalidArgumentException) {
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'token') || str_contains($msg, 'expired') || str_contains($msg, 'stale')) {
                return __('commands.preview_expired');
            }
            if (str_contains($msg, 'warehouse')) {
                return __('commands.code_warehouse_inactive');
            }
            if (str_contains($msg, 'customer')) {
                return __('commands.code_customer_inactive');
            }
            if (str_contains($msg, 'stock') || str_contains($msg, 'insufficient')) {
                return __('commands.code_insufficient_stock');
            }

            return __('commands.code_validation_failed');
        }

        if ($e instanceof ConflictHttpException
            || $e->getCode() === 409
            || ($e instanceof HttpException && $e->getStatusCode() === 409)) {
            return __('commands.conflict_error');
        }

        return __('commands.generic_error');
    }
}
