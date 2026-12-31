<?php

declare(strict_types=1);

use App\Application\AI\Profiles\ProfileCommands;
use App\Application\AI\Records\RecordProfile;
use App\Application\AI\Workflows\CashWorkflows;
use App\Http\Controllers\AssistantController;
use App\Http\Middleware\AssistantSession;
use App\Http\Middleware\MobileV2Authenticate;
use App\Http\Middleware\Phase11ApiGuard;
use App\Http\Middleware\SetCompanyContext;
use Illuminate\Support\Facades\Route;

$profiles = array_map(static fn (string $verb): string => 'profiles/'.$verb, ProfileCommands::ACTIONS);
$workflows = array_map(static fn (string $verb): string => 'workflows/'.$verb, CashWorkflows::VERBS);
$records = [];
foreach (RecordProfile::cases() as $profile) {
    if ($profile->editsDraft()) {
        $records[] = $profile->value.'/open';
    }
    foreach ($profile->verbs() as $verb) {
        $records[] = $profile->value.'/'.$verb;
    }
}
$statements = ['sharing/capabilities', 'sharing/review', 'sharing/approve', 'sharing/status', 'statements/capabilities', 'statements/read', 'staff_reports/capabilities', 'staff_reports/search', 'staff_reports/read'];
$aliases = ['aliases/lookup', 'aliases/remember', 'aliases/forget'];
foreach ([...$aliases, ...$workflows, ...$records, 'records/menu', ...$statements, ...$profiles, 'capabilities', 'turn', 'media/prepare', 'media/transfer', 'revise', 'confirm', 'cancel', 'sale-handoff', 'status'] as $action) {
    Route::post('/api/assistant/v1/'.$action, AssistantController::class)
        ->middleware(['web', 'auth', 'auth.session', AssistantSession::class, Phase11ApiGuard::class])
        ->withoutMiddleware(SetCompanyContext::class)
        ->defaults('assistantAction', $action);
    if ($action === 'records/menu') {
        continue;
    }
    Route::post('/api/mobile/assistant/v1/companies/{companyId}/'.$action, AssistantController::class)
        ->where('companyId', '[0-7][0-9A-HJKMNP-TV-Z]{25}')
        ->middleware(MobileV2Authenticate::class)
        ->defaults('assistantAction', $action);
}
