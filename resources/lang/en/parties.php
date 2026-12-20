<?php

declare(strict_types=1);

return [
    'required_name' => 'Name (required)',
    'mobile_optional' => 'Mobile number (optional)',
    'search' => 'Search by name or phone',
    'balance' => 'Balance',
    'customer_balance' => [
        -1 => 'Customer has credit with us',
        0 => 'No balance due',
        1 => 'Customer owes us',
    ],
    'vendor_balance' => [
        -1 => 'We have credit with the supplier',
        0 => 'No balance due',
        1 => 'We owe the supplier',
    ],
    'customer_opening' => 'Record what the customer already owes',
    'vendor_opening' => 'Record what we already owe the supplier',
    'customer_opening_hint' => 'Enter the unpaid amount the customer owed us on the opening date. This adds to their balance without creating a sale.',
    'vendor_opening_hint' => 'Enter the unpaid amount we owed the supplier on the opening date. This adds to our balance without creating a purchase.',
    'opening_saved' => 'Opening balance recorded.',
    'customer_back' => 'Back to customer',
    'vendor_back' => 'Back to supplier',
];
