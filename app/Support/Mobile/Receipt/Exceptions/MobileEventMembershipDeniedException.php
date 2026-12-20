<?php

declare(strict_types=1);

namespace App\Support\Mobile\Receipt\Exceptions;

/** The locked membership check failed before any receipt lookup. */
final class MobileEventMembershipDeniedException extends MobileEventForeignScopeException {}
