<?php

declare(strict_types=1);

namespace App\Support\Mobile\Receipt\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/** A required execute grant is missing. This says nothing about receipt existence. */
final class SalePermissionDeniedException extends AuthorizationException {}
