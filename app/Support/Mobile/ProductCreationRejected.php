<?php

declare(strict_types=1);

namespace App\Support\Mobile;

use Illuminate\Validation\ValidationException;

/** Only confirmed product input or catalog rejections may close a recovery key. */
final class ProductCreationRejected extends ValidationException {}
