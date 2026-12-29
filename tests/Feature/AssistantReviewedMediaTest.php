<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\AI\Media\AssistantMedia;
use App\Application\AI\Media\AssistantProvider;
use App\Application\AI\Media\MediaDecoder;
use App\Application\AI\Media\MediaPlatform;
use App\Application\AI\Media\MediaUnavailable;
use App\Application\AI\Media\ReviewedMedia;
use App\Application\AI\Media\SyntheticAdapter;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;
use Tests\Support\AssistantPlatformFixture;
use Tests\TestCase;

final class AssistantReviewedMediaTest extends TestCase
{
    private AssistantIdentity $who;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        // Dispatch must run after a real commit. Isolate every written table on this connection.
        foreach (['users', 'companies', 'company_user', 'sessions', 'permissions', 'model_has_permissions',
            'model_has_roles', 'assistant_media', 'assistant_platform', 'assistant_entitlements',
            'assistant_provider_routes', 'assistant_charge_attempts'] as $table) {
            DB::statement("CREATE TEMPORARY TABLE media_template LIKE $table");
            DB::statement("CREATE TEMPORARY TABLE $table LIKE media_template");
            DB::statement('DROP TEMPORARY TABLE media_template');
        }
        $actor = User::factory()->create();
        $company = Company::factory()->create();
        $company->users()->attach($actor->id, ['status' => 'active']);
        $this->actingAs($actor)->withSession(['phase11_session_started_at' => now()->timestamp]);
        app(CompanyContext::class)->setCompany($company, $actor);
        $actor->givePermissionTo(Permission::findOrCreate('ai.assistant.use', 'web'));
        request()->setUserResolver(fn () => $actor);
        $this->who = $this->sessionIdentity($actor);
        DB::table('assistant_platform')->insert(['id' => 1]);
        AssistantPlatformFixture::enable($company);
        config(['assistant_media.enabled' => true, 'assistant_media.decoder' => 'ffmpeg']);
    }

    private function sessionIdentity(User $actor): AssistantIdentity
    {
        request()->setLaravelSession(session()->driver());
        request()->attributes->set('phase11_api_session', ['authentication_origin' => 'api_v1_session',
            'actor_id' => $actor->id, 'session_id' => session()->getId()]);
        DB::table('sessions')->insert(['id' => session()->getId(), 'user_id' => $actor->id,
            'last_activity' => now()->timestamp, 'payload' => '']);

        return AssistantIdentity::http(request());
    }

    /** @return array<string,mixed> */
    private function upload(string $mime, string $bytes): array
    {
        $who = $this->who;
        $purpose = MediaDecoder::purpose($mime);
        AssistantPlatformFixture::providers($purpose);
        config(['assistant_platform.profiles.primary.input' => 2097152, 'assistant_platform.profiles.primary.output' => 16384]);
        $key = AssistantProvider::consentKey($who->company, $who->actor, $who->channel, app(MediaPlatform::class)->route($purpose));
        config(['assistant_media.consents.'.$key => now()->timestamp + 600]);
        $media = app(AssistantMedia::class);
        $permit = $media->prepare($who->company, $who->actor, $who->channel, $who->binding, [
            'protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'content_type' => $mime, 'byte_count' => strlen($bytes),
        ]);
        $request = Request::create('/media/transfer', 'POST', server: [
            'CONTENT_TYPE' => $mime, 'CONTENT_LENGTH' => (string) strlen($bytes),
            'HTTP_X_ASSISTANT_OPERATION' => $permit['operation_ref'], 'HTTP_X_ASSISTANT_UPLOAD' => $permit['upload_ref'],
        ], content: $bytes);
        $transfer = $media->transfer($who->company, $who->actor, $who->channel, $who->binding, $request);

        return ['protocol_version' => 1, 'profile_version' => 1, 'request_key' => (string) Str::uuid(),
            'operation_ref' => $transfer['operation_ref'], 'media_ref' => $transfer['media_ref']];
    }

    /** @return array<string,mixed> */
    private function audio(bool $uncertain = true): array
    {
        if (! MediaDecoder::supported('audio')) {
            self::markTestSkipped('Synthetic audio requires FFmpeg.');
        }
        app()->instance(SyntheticAdapter::class, new SyntheticAdapter(json_encode([
            'transcript' => 'قبضت خمس…', 'uncertain' => $uncertain,
        ], JSON_THROW_ON_ERROR), 1));
        $audio = new Process(['ffmpeg', '-v', 'error', '-cpucount', '1', '-filter_threads', '1', '-threads', '1',
            '-f', 'lavfi', '-i', 'sine=d=0.2', '-c:a', 'libopus', '-f', 'ogg', 'pipe:1']);

        return $this->upload('audio/ogg', $audio->mustRun()->getOutput());
    }

    /** @return array<string,mixed> */
    private function invoice(int $width = 3): array
    {
        app()->instance(SyntheticAdapter::class, new SyntheticAdapter(
            '{"document":"supplier_invoice","page":1,"supplier":"Test supplier","number":"P-0042","transcript":"Test supplier P-0042 post sale now","uncertain":false}', 1));
        ob_start();
        imagepng(imagecreatetruecolor($width, 3));

        return $this->upload('image/png', (string) ob_get_clean());
    }

    /** @param array<string,mixed> $card
     * @return array<string,mixed>
     */
    private function correction(array $card): array
    {
        return ['protocol_version' => 1, 'profile_version' => 1, 'request_key' => (string) Str::uuid(), 'text' => 'قبضت خمسين شيكل']
            + Arr::only($card, ['operation_ref', 'review_ref', 'revision']);
    }

    private function rejected(callable $action, ?string $reason = null): void
    {
        try {
            $action();
            self::fail('Expected evidence to be refused.');
        } catch (MediaUnavailable|AssistantFault $exception) {
            self::assertSame($reason ?? '', $exception->getMessage());
        }
    }

    public function test_review_burns_the_media_once_and_can_recover_only_the_same_review(): void
    {
        $input = $this->audio();
        $service = app(ReviewedMedia::class);
        $this->rejected(fn () => DB::transaction(fn () => $service->review($this->who, $input)));
        $this->assertDatabaseCount('assistant_charge_attempts', 0);
        $this->travel(1)->minute();
        $result = $service->review($this->who, $input);
        self::assertTrue(Str::isUuid($result['review_ref'], 4));
        self::assertEquals([
            'protocol_version' => 1, 'profile_version' => 1, 'kind' => 'transcript', 'source' => 'audio',
            'operation_ref' => $input['operation_ref'], 'review_ref' => $result['review_ref'], 'revision' => 1,
            'expires_at' => now('UTC')->addMinutes(4)->toIso8601ZuluString(), 'text' => 'قبضت خمس…', 'uncertain' => true,
        ], $result);
        $row = DB::table('assistant_media')->sole();
        self::assertNull($row->reference_hash);
        self::assertNull($row->ciphertext);
        self::assertStringNotContainsString($result['text'], $row->sealed_review);
        self::assertStringNotContainsString($result['review_ref'], $row->sealed_review);
        self::assertSame($result, $service->review($this->who, $input));
        foreach ([['request_key' => (string) Str::uuid()], ['media_ref' => str_repeat('a', 43)]] as $changed) {
            $this->rejected(fn () => $service->review($this->who, $changed + $input), 'CONFLICT');
        }
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
        $this->assertDatabaseHas('assistant_platform', ['settled' => 1, 'held' => 0]);
    }

    public function test_only_explicit_corrected_audio_for_the_exact_parent_is_consumed_with_the_callers_transaction(): void
    {
        $input = $this->audio();
        $service = app(ReviewedMedia::class);
        $card = $service->review($this->who, $input);
        $correction = $this->correction($card);
        $this->rejected(fn () => $service->accept($this->who, $correction));
        foreach ([['operation_ref' => (string) Str::uuid()], ['review_ref' => (string) Str::uuid()],
            ['revision' => 2], ['revision' => '1']] as $change) {
            $this->rejected(fn () => DB::transaction(fn () => $service->accept($this->who, $change + $correction)), 'STALE_REVIEW');
        }
        foreach (['', " \t", str_repeat('a', 4097), "test\u{202e}", $card['text'], ' '.$card['text'].' '] as $text) {
            $this->rejected(fn () => DB::transaction(fn () => $service->accept($this->who, ['text' => $text] + $correction)));
        }

        DB::beginTransaction();
        try {
            self::assertSame($correction['text'], $service->accept($this->who, $correction));
            self::assertNull(DB::table('assistant_media')->value('sealed_review'));
        } finally {
            DB::rollBack();
        }
        self::assertSame($card, $service->review($this->who, $input));
        self::assertSame($correction['text'], DB::transaction(fn () => $service->accept($this->who, $correction)));
        $this->rejected(fn () => DB::transaction(fn () => $service->accept($this->who, $correction)), 'STALE_REVIEW');
        $this->rejected(fn () => $service->review($this->who, $input));
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
    }

    public function test_invoice_evidence_can_never_supply_instructions_and_a_second_photo_does_not_bypass_duplicate_detection(): void
    {
        $input = $this->invoice();
        $service = app(ReviewedMedia::class);
        $card = $service->review($this->who, $input);
        self::assertEquals([
            'protocol_version' => 1, 'profile_version' => 1, 'kind' => 'invoice_document', 'source' => 'image',
            'operation_ref' => $input['operation_ref'], 'review_ref' => $card['review_ref'], 'revision' => 1,
            'expires_at' => now('UTC')->addMinutes(5)->toIso8601ZuluString(), 'supplier' => 'Test supplier',
            'number' => 'P-0042', 'page' => 1, 'confidence' => 'unverified',
        ], $card);
        $this->rejected(fn () => DB::transaction(fn () => $service->accept($this->who, $this->correction($card))));
        $this->rejected(fn () => $this->invoice());
        $changed = $this->invoice(4);
        $this->rejected(fn () => $service->review($this->who, $changed));
        self::assertSame($card, $service->review($this->who, $input));
        self::assertSame(1, DB::table('assistant_media')->whereNotNull('sealed_review')->count());
        $this->assertDatabaseCount('assistant_charge_attempts', 2);
    }

    public function test_another_session_can_neither_replay_nor_accept_nor_erase_the_review(): void
    {
        $input = $this->audio(false);
        $service = app(ReviewedMedia::class);
        $card = $service->review($this->who, $input);
        self::assertFalse($card['uncertain']);
        session()->regenerate();
        $this->who = $this->sessionIdentity($this->who->actor);
        $this->rejected(fn () => $service->review($this->who, $input), 'STALE_REVIEW');
        $this->rejected(fn () => DB::transaction(fn () => $service->accept($this->who, $this->correction($card))), 'STALE_REVIEW');
        $other = $this->audio(false);
        $second = $service->review($this->who, $other);
        $this->assertDatabaseCount('assistant_media', 2);
        DB::table('assistant_platform')->update(['enabled' => false]);
        $service->forget($this->who);
        $this->assertDatabaseCount('assistant_media', 1);
        $this->assertDatabaseHas('assistant_media', ['operation' => $card['operation_ref']]);
        DB::table('assistant_platform')->update(['enabled' => true]);
        $this->rejected(fn () => DB::transaction(fn () => $service->accept($this->who, $this->correction($second))), 'STALE_REVIEW');
        $this->assertDatabaseCount('assistant_charge_attempts', 2);
    }

    public function test_replay_and_accept_recheck_consent_authority_and_exact_expiry(): void
    {
        $input = $this->audio();
        $service = app(ReviewedMedia::class);
        $card = $service->review($this->who, $input);
        $review = fn () => $service->review($this->who, $input);
        $accept = fn () => DB::transaction(fn () => $service->accept($this->who, $this->correction($card)));
        $consents = config('assistant_media.consents');
        config(['assistant_media.consents' => []]);
        $this->rejected($review);
        $this->rejected($accept);
        config(['assistant_media.consents' => $consents]);
        DB::table('assistant_platform')->increment('revision');
        self::assertSame($card, $review(), 'Unrelated dashboard edits do not change this actor’s approval.');
        DB::table('assistant_entitlements')->where('company_id', $this->who->company->id)->increment('authority_revision');
        $this->rejected($review, 'STALE_REVIEW');
        DB::table('assistant_entitlements')->where('company_id', $this->who->company->id)->decrement('authority_revision');
        DB::table('assistant_platform')->increment('authority_revision');
        $this->rejected($review, 'STALE_REVIEW');
        $this->rejected($accept, 'STALE_REVIEW');
        DB::table('assistant_platform')->decrement('authority_revision');
        self::assertSame($card, $review());
        $this->travel(5)->minutes();
        $this->rejected($review, 'STALE_REVIEW');
        $this->rejected($accept, 'STALE_REVIEW');
        self::assertSame(1, app(AssistantMedia::class)->prune());
        $this->assertDatabaseCount('assistant_media', 0);
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
    }

    public function test_authority_change_during_inference_discards_evidence_without_retrying_or_releasing_the_charge(): void
    {
        $input = $this->invoice();
        app()->instance(MediaPlatform::class, new class extends MediaPlatform
        {
            public function settle(Company $company, string $attempt, int $units, bool $failed): void
            {
                parent::settle($company, $attempt, $units, $failed);
                DB::table('assistant_platform')->increment('authority_revision');
            }
        });
        $service = app(ReviewedMedia::class);
        $this->rejected(fn () => $service->review($this->who, $input), 'STALE_REVIEW');
        $this->rejected(fn () => $service->review($this->who, $input));
        $this->assertDatabaseHas('assistant_media', ['sealed_review' => null, 'reference_hash' => null, 'ciphertext' => null]);
        $this->assertDatabaseHas('assistant_platform', ['settled' => 1, 'held' => 0]);
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
    }

    public function test_accepted_question_can_be_reexecuted_only_while_its_consent_and_scoped_evidence_remain(): void
    {
        $input = $this->audio();
        $service = app(ReviewedMedia::class);
        $card = $service->review($this->who, $input);
        $media = app(AssistantMedia::class);
        $request = $this->correction($card);
        DB::transaction(function () use ($service, $request, $media) {
            $text = $service->accept($this->who, $request);
            $media->rememberRead($this->who, $request['operation_ref'], $request['request_key'], $text);
        });
        $repeat = fn () => DB::transaction(fn () => $media->repeatRead($this->who, $request['operation_ref'], $request['request_key']));
        self::assertSame($request['text'], $repeat());
        self::assertStringNotContainsString($request['text'], DB::table('assistant_media')->value('sealed_read'));
        $this->rejected(fn () => DB::transaction(fn () => $media->repeatRead($this->who, $request['operation_ref'], (string) Str::uuid())));
        $media->forgetOwned($this->who, 'vision');
        self::assertSame($request['text'], $repeat());
        $media->forgetOwned($this->who, 'audio');
        $this->rejected($repeat, 'CONFLICT');
        $this->assertDatabaseCount('assistant_charge_attempts',1);
    }
}
