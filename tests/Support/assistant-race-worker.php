<?php

declare(strict_types=1);

use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Platform\AssistantBudget;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMariaDbSchema;
use Tests\Support\EnforcesDisposableDatabaseOwnership;

require dirname(__DIR__, 2).'/vendor/autoload.php';

DisposableMariaDbSchema::assertPrimarySchema((string) getenv('DB_DATABASE'));
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
(new class
{
    use EnforcesDisposableDatabaseOwnership {
        assertOwnedDisposableDatabase as public verify;
    }
})->verify();

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
Carbon::setTestNow(now()->setTimestamp($input['test_timestamp']));
config(['assistant_platform.enabled' => true, 'assistant_platform.source' => 'synthetic',
    'assistant_platform.workflows_enabled' => true, 'session.connection' => null]);

if (isset($input['confirm'])) {
    $confirm = $input['confirm'];
    $draftEdit = is_array($confirm) && array_key_exists('draft_version', $confirm);
    if ($draftEdit) {
        if ($confirm['draft_version'] !== 1) {
            throw new RuntimeException('Expected draft confirmation protocol version 1.');
        }
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true]);
    }
    $correction = is_array($confirm) && array_key_exists('correction_version', $confirm);
    if ($correction) {
        if ($draftEdit || $confirm['correction_version'] !== 1) {
            throw new RuntimeException('Expected correction confirmation protocol version 1.');
        }
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true,
            'assistant_platform.corrections_enabled' => true]);
    }
    $posting = is_array($confirm) && array_key_exists('posting_version', $confirm);
    if ($posting) {
        if ($draftEdit || $correction || $confirm['posting_version'] !== 1) {
            throw new RuntimeException('Expected invoice posting protocol version 1.');
        }
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.posting_enabled' => true]);
    }
    $receiving = is_array($confirm) && array_key_exists('receiving_version', $confirm);
    $amendment = is_array($confirm) && array_key_exists('amendment_version', $confirm);
    if ($receiving || $amendment) {
        if ($posting || $draftEdit || $correction || ($receiving && $amendment)
            || $confirm[$receiving ? 'receiving_version' : 'amendment_version'] !== 1) {
            throw new RuntimeException('Expected one purchase confirmation protocol version 1.');
        }
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.purchases_enabled' => true,
            'assistant_platform.amendments_enabled' => true, 'assistant_platform.receiving_enabled' => true]);
    }
    $payroll = is_array($confirm) && array_key_exists('payroll_version', $confirm);
    if ($payroll) {
        if ($draftEdit || $correction || $posting || $receiving || $amendment || $confirm['payroll_version'] !== 1) {
            throw new RuntimeException('Expected payroll confirmation protocol version 1.');
        }
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.payroll_enabled' => true]);
    }
    $handoff = ($input['handoff'] ?? false) === true;
    if ($handoff) {
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.posting_enabled' => true]);
    }
    $path = match (true) {
        $handoff => '/api/assistant/v1/sale-handoff',
        $payroll => '/api/assistant/v1/payroll/confirm',
        $receiving => '/api/assistant/v1/receiving/confirm',
        $amendment => '/api/assistant/v1/amendments/confirm',
        $posting => '/api/assistant/v1/posting/confirm',
        $draftEdit => '/api/assistant/v1/drafts/confirm',
        $correction => '/api/assistant/v1/corrections/confirm',
        default => '/api/assistant/v1/confirm',
    };
    $body = json_encode($confirm, JSON_THROW_ON_ERROR);
    $request = Request::create('https://localhost'.$path, 'POST', [], $input['cookies'], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => strlen($body),
        'HTTP_ORIGIN' => 'https://localhost', 'HTTP_X_CSRF_TOKEN' => $input['csrf'],
        'HTTP_X_ASSISTANT_WORKSPACE' => $input['workspace'],
    ], $body);
    if ($handoff) {
        $request->headers->set('X-Assistant-Sale-Handoff', '1');
    }
    $kernel = app(HttpKernel::class);
    fwrite(STDOUT, DB::scalar('SELECT CONNECTION_ID()')."\n");
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    // Compare the complete response with authenticated status recovery without emitting a receipt.
    echo $response->getStatusCode().':'.hash('sha256', $response->getContent())
        .(($draftEdit || $correction || $posting || $receiving || $amendment || $payroll) ? ':'.(string) $response->headers->get('X-Assistant-Record-Status', '') : '');
} else {
    $company = Company::findOrFail($input['company']);
    $actor = User::findOrFail($input['actor']);
    auth()->setUser($actor);
    app(CompanyContext::class)->setCompany($company, $actor);
    setPermissionsTeamId($company->id);
    config(['assistant_platform.profiles' => $input['profiles']]);
    $channel = $input['channel'];
    app(AssistantAccess::class)->requireAvailable($company, $actor, $channel);
    $budget = app(AssistantBudget::class);
    $profile = $budget->route('text');
    if (! $profile || $profile['id'] !== 'primary' || $profile['provider'] !== 'synthetic' || $profile['maximum_units'] !== 1) {
        throw new RuntimeException('Expected the one-unit synthetic text route.');
    }
    fwrite(STDOUT, DB::scalar('SELECT CONNECTION_ID()')."\n");
    echo $budget->reserve($company, $actor, $channel, 'text',
        'job-'.$channel, 'attempt-'.$channel, 1, providerConsent: true, expectedProfile: $profile['id']);
}
