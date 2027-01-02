<?php

declare(strict_types=1);

return [
    'enabled' => env('ASSISTANT_PLATFORM_ENABLED', false),
    'catalogue_prices_enabled' => env('ASSISTANT_CATALOGUE_PRICES_ENABLED', false),
    'profiles_enabled' => env('ASSISTANT_PROFILES_ENABLED', false),
    'aliases_enabled' => env('ASSISTANT_ALIASES_ENABLED', false),
    'statements_enabled' => env('ASSISTANT_STATEMENTS_ENABLED', false),
    'staff_reports_enabled' => env('ASSISTANT_STAFF_REPORTS_ENABLED', false),
    'workflows_enabled' => env('ASSISTANT_WORKFLOWS_ENABLED', false),
    'records_enabled' => env('ASSISTANT_RECORDS_ENABLED', false),
    'updates_enabled' => env('ASSISTANT_UPDATES_ENABLED', false),
    'drafts_enabled' => env('ASSISTANT_DRAFTS_ENABLED', false),
    'catalog_enabled' => env('ASSISTANT_CATALOG_ENABLED', false),
    'directories_enabled' => env('ASSISTANT_DIRECTORIES_ENABLED', false),
    'staff_enabled' => env('ASSISTANT_STAFF_ENABLED', false),
    'payroll_reversals_enabled' => env('ASSISTANT_PAYROLL_REVERSALS_ENABLED', false),
    'payroll_enabled' => env('ASSISTANT_PAYROLL_ENABLED', false),
    'quotes_enabled' => env('ASSISTANT_QUOTES_ENABLED', false),
    'purchases_enabled' => env('ASSISTANT_PURCHASES_ENABLED', false),
    'inventory_enabled' => env('ASSISTANT_INVENTORY_ENABLED', false),
    'receiving_enabled' => env('ASSISTANT_RECEIVING_ENABLED', false),
    'posting_enabled' => env('ASSISTANT_POSTING_ENABLED', false),
    'openings_enabled' => env('ASSISTANT_OPENINGS_ENABLED', false),
    'returns_enabled' => env('ASSISTANT_RETURNS_ENABLED', false),
    'purchase_returns_enabled' => env('ASSISTANT_PURCHASE_RETURNS_ENABLED', false),
    'stock_openings_enabled' => env('ASSISTANT_STOCK_OPENINGS_ENABLED', false),
    'corrections_enabled' => env('ASSISTANT_CORRECTIONS_ENABLED', false),
    'amendments_enabled' => env('ASSISTANT_AMENDMENTS_ENABLED', false),
    'attempt_limit' => 2,
    // Dedicated prepaid pool reference. Never point this at a merchant connection.
    'source' => env('ASSISTANT_PLATFORM_SOURCE'),
    // Reviewed, immutable profile IDs only. No tokens or merchant-supplied endpoints.
    'profiles' => [],
];
