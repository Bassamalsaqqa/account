<?php

declare(strict_types=1);

namespace App\Support\Mobile\Receipt\Exceptions;

use RuntimeException;

/**
 * Typed domain business refusal raised at explicit precheck sites for Mobile V2
 * online cash sales (v2_online_sale_intent).
 *
 * Uses a closed catalog of fixed, sanitized public conflict codes and messages
 * without raw stock quantities, internal SQL IDs, or credential details.
 */
final class OnlineSaleBusinessRejectionException extends RuntimeException
{
    public const string CODE_INSUFFICIENT_STOCK = 'INSUFFICIENT_STOCK';

    public const string CODE_ENTITY_UNAVAILABLE = 'ENTITY_UNAVAILABLE';

    public const string CODE_INACTIVE_ENTITY = 'INACTIVE_ENTITY';

    public const string CODE_QUANTITY_INVALID = 'QUANTITY_INVALID';

    public const string CODE_UNIT_CONVERSION_CONFLICT = 'UNIT_CONVERSION_CONFLICT';

    /** @var list<string> */
    public const array ALLOWED_CODES = [
        self::CODE_INSUFFICIENT_STOCK,
        self::CODE_ENTITY_UNAVAILABLE,
        self::CODE_INACTIVE_ENTITY,
        self::CODE_QUANTITY_INVALID,
        self::CODE_UNIT_CONVERSION_CONFLICT,
    ];

    private function __construct(
        public readonly string $conflictCode,
        public readonly string $conflictReason,
    ) {
        parent::__construct($conflictReason);
    }

    public static function insufficientStock(): self
    {
        return new self(
            self::CODE_INSUFFICIENT_STOCK,
            'Insufficient stock available to fulfill one or more items.'
        );
    }

    public static function entityUnavailable(): self
    {
        return new self(
            self::CODE_ENTITY_UNAVAILABLE,
            'A selected product, unit, customer, tax rate, warehouse, or cash account is unavailable.'
        );
    }

    public static function inactiveEntity(): self
    {
        return new self(
            self::CODE_INACTIVE_ENTITY,
            'A selected product, unit, customer, tax rate, warehouse, or cash account is inactive or unavailable.'
        );
    }

    public static function quantityInvalid(): self
    {
        return new self(
            self::CODE_QUANTITY_INVALID,
            'Requested quantity violates unit precision rules.'
        );
    }

    public static function unitConversionConflict(): self
    {
        return new self(
            self::CODE_UNIT_CONVERSION_CONFLICT,
            'Selected product unit configuration is inactive or unavailable.'
        );
    }
}
