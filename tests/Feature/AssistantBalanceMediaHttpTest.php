<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\AI\Media\AssistantProvider;
use App\Application\AI\Media\MediaPlatform;
use App\Application\AI\Media\SyntheticAdapter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantWebFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantBalanceMediaHttpTest extends TestCase
{
    use AssistantWebFixture;
    use EnforcesDisposableDatabaseOwnership;

    public function test_accepted_audio_and_retry_resolve_the_same_authorized_balance_without_recharging(): void
    {
        try {
            $this->enterIsolatedDisposableSchema();
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->startWebAssistant();
            AssistantPlatformFixture::providers('audio');
            config(['assistant_media.enabled' => true, 'assistant_media.decoder' => 'ffmpeg', 'assistant_platform.profiles_enabled' => true,
                'assistant_platform.profiles.primary.input' => 2097152, 'assistant_platform.profiles.primary.output' => 16384]);
            $route = app(MediaPlatform::class)->route('audio');
            self::assertNotNull($route);
            $key = AssistantProvider::consentKey($this->company, $this->owner, 'web', $route);
            config(['assistant_media.consents.'.$key => now()->timestamp + 600]);
            $text = 'How much does Al Nada Books owe us?';
            app()->instance(SyntheticAdapter::class, new SyntheticAdapter(json_encode([
                'transcript' => $text, 'uncertain' => false,
            ], JSON_THROW_ON_ERROR), 1));
            $audio = (new Process(['ffmpeg', '-v', 'error', '-cpucount', '1', '-filter_threads', '1', '-threads', '1',
                '-f', 'lavfi', '-i', 'sine=d=0.2', '-c:a', 'libopus', '-f', 'ogg', 'pipe:1']))->mustRun()->getOutput();
            $permit = $this->api('media/prepare', [
                'request_key' => (string) Str::uuid(), 'content_type' => 'audio/ogg', 'byte_count' => strlen($audio),
            ])->assertOk()->json();
            $transfer = $this->transferAssistantMedia($permit, 'audio/ogg', $audio);
            $review = $this->api('profiles/media/review', [
                'profile_version' => 1, 'request_key' => (string) Str::uuid(),
                'operation_ref' => $transfer['operation_ref'], 'media_ref' => $transfer['media_ref'],
            ])->assertOk()->assertHeaderMissing('X-Assistant-Balance-Role')->json();
            $input = ['profile_version' => 1, 'request_key' => (string) Str::uuid(), 'operation_ref' => $permit['operation_ref'],
                'review_ref' => $review['review_ref'], 'revision' => $review['revision'], 'text' => $text];
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->api('profiles/media/accept', $input)->assertOk()->assertJsonPath('metric', 'record.balance')
                    ->assertJsonPath('record.id', $this->customer->public_id)->assertHeader('X-Assistant-Balance-Role', 'customer');
            }
            $this->assertDatabaseCount('assistant_charge_attempts', 1);
            $this->assertDatabaseCount('assistant_operations', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }
}
