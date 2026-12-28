<?php

declare(strict_types=1);

namespace App\Support\Mobile\Receipt\Exceptions;

/** The locked company, membership or token binding failed before receipt access. */
final class MobileEventTenantDeniedException extends MobileEventForeignScopeException {}
