<?php

declare(strict_types=1);

use App\Application\AI\Platform\AssistantBudget;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMariaDbSchema;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;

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
config(['assistant_platform.enabled' => true, 'assistant_platform.source' => 'synthetic',
    'assistant_platform.workflows_enabled' => true, 'session.connection' => null]);
$table = isset($input['confirm']) ? 'companies' : 'assistant_platform';
$connection = DB::scalar('SELECT CONNECTION_ID()');

// Signal only once the actual command is about to contend on the parent's row lock.
DB::connection()->beforeExecuting(static function (string $sql) use ($table, $connection): void {
    static $ready = false;

    if (! $ready && (new StrictBarrier)->observe($sql, $table)) {
        $ready = true;
        fwrite(STDOUT, $connection."\n");
    }
});

if (isset($input['confirm'])) {
    $body = json_encode($input['confirm'], JSON_THROW_ON_ERROR);
    $request = Request::create('https://localhost/api/assistant/v1/confirm', 'POST', [], $input['cookies'], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => strlen($body),
        'HTTP_ORIGIN' => 'https://localhost', 'HTTP_X_CSRF_TOKEN' => $input['csrf'],
        'HTTP_X_ASSISTANT_WORKSPACE' => $input['workspace'],
    ], $body);
    $kernel = app(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    // Compare the complete response with authenticated status recovery without emitting a receipt.
    echo $response->getStatusCode().':'.hash('sha256', $response->getContent());
} else {
    $company = Company::findOrFail($input['company']);
    $actor = User::findOrFail($input['actor']);
    auth()->setUser($actor);
    app(CompanyContext::class)->setCompany($company, $actor);
    setPermissionsTeamId($company->id);
    config(['assistant_platform.profiles' => $input['profiles']]);
    $channel = $input['channel'];
    echo app(AssistantBudget::class)->reserve($company, $actor, $channel, 'text',
        'job-'.$channel, 'attempt-'.$channel, 1, providerConsent: true);
}
