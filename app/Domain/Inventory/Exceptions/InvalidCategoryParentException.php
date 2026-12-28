<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Exceptions;

use InvalidArgumentException;

final class InvalidCategoryParentException extends InvalidArgumentException {}
