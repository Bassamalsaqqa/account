<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Assistant\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

trait AssistantWebFixture
{
    use AssistantSaleFixture;

    private string $sessionId;

    private string $token;

    private string $selection = '';

    private function assistantOwnerRole(): Role
    {
        $role = $this->owner->roles()->firstOrFail();
        self::assertInstanceOf(Role::class, $role);

        return $role;
    }

    private function startWebAssistant(): void
    {
        $this->assistantSaleFixture();
        AssistantPlatformFixture::enable($this->company);
        config(['assistant_platform.workflows_enabled' => true]);
        $this->startAssistantSession();
    }

    private function startAssistantSession(): void
    {
        config(['session.driver' => 'database', 'session.connection' => null]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        auth()->forgetGuards();
        // DatabaseSessionHandler resolves the default guard from the container on each write.
        app()->forgetInstance('auth.driver');
        $this->sessionId = Str::random(40);
        $this->token = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $this->sessionId, 'user_id' => $this->owner->id, 'last_activity' => now()->timestamp,
            'payload' => base64_encode(serialize([
                auth()->guard('web')->getName() => $this->owner->id, 'password_hash_web' => $this->owner->getAuthPassword(),
                '_token' => $this->token, 'active_company_id' => $this->company->id, 'phase11_session_started_at' => now()->timestamp,
            ])),
        ]);
    }

    /**
     * @param  array<string,mixed>  $permit
     * @return array<string,mixed>
     */
    private function transferAssistantMedia(array $permit, string $mime, string $bytes): array
    {
        auth()->forgetGuards();

        return $this->call('POST', 'https://localhost/api/assistant/v1/media/transfer',
            cookies: $this->prepareCookiesForRequest(), server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'https://localhost',
                'HTTP_X_CSRF_TOKEN' => $this->token,
                'HTTP_X_ASSISTANT_WORKSPACE' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, $this->selection),
                'HTTP_X_ASSISTANT_OPERATION' => $permit['operation_ref'], 'HTTP_X_ASSISTANT_UPLOAD' => $permit['upload_ref'],
                'CONTENT_TYPE' => $mime, 'CONTENT_LENGTH' => (string) strlen($bytes),
            ], content: $bytes)->assertOk()->assertJsonPath('operation_ref', $permit['operation_ref'])->json();
    }

    /** @param array<string,mixed> $input
     * @param  array<string,string>  $headers
     * @return TestResponse<Response>
     */
    private function api(string $action, array $input, array $headers = []): TestResponse
    {
        auth()->forgetGuards();

        return $this->withCredentials()->withCookie(config('session.cookie'), $this->sessionId)
            ->json('POST', 'https://localhost/api/assistant/v1/'.$action, $input + ['protocol_version' => 1],
                $headers + ['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => $this->token, 'X-Assistant-Workspace' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, $this->selection)])
            ->assertHeader('X-Assistant-Time')->assertHeader('X-Assistant-Started-At');
    }
}
