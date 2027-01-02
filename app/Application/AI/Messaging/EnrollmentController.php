<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Platform\AssistantStopped;
use App\Application\Platform\SupportViewContext;
use App\Models\Company;
use App\Models\User;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final readonly class EnrollmentController
{
    private const string SESSION_KEY = 'assistant_messaging_challenge';

    public function __construct(private Enrollment $enrollment, private SenderAuthority $authority) {}

    public function index(Request $request): Response
    {
        [$company, $actor] = $this->identity($request);
        $link = DB::table('assistant_message_links')->where('actor_id', $actor->id)
            ->where('company_id', $company->id)->whereNull('revoked_at')->first();
        abort_unless($link || MessagingChannel::enabled() || session('messaging') === 'disconnected', 404);
        $token = $this->token($request);
        $scope = null;
        $pending = $token ? $this->enrollment->pending($company, $actor, $request->session()->getId(), $token) : null;
        try {
            $scope = $this->authority->snapshot($company, $actor);
            $available = true;
        } catch (AssistantStopped|AuthorizationException) {
            $available = false;
            $pending = null;
        }
        $active = $link && $available && hash_equals($link->authority, $scope) && $link->expires_at > now()->toDateTimeString();
        $proofSent = $pending && $pending->proof && DB::table('assistant_message_outbox')
            ->where('binding', $pending->challenge)->where('state', 'sent')->exists();

        return response()->view('assistant-messaging.enrollment', compact('company', 'actor', 'link', 'active', 'available', 'pending', 'token', 'proofSent'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function start(Request $request): RedirectResponse
    {
        [$company, $actor] = $this->identity($request);
        abort_unless(MessagingChannel::enabled(), 404);
        try {
            $token = $this->enrollment->begin($company, $actor, $request->session()->getId());
        } catch (AssistantStopped) {
            return to_route('assistant.messaging.index')->with('messaging', 'unavailable');
        }
        $request->session()->put(self::SESSION_KEY, Crypt::encryptString($token));

        return to_route('assistant.messaging.index');
    }

    public function confirm(Request $request): RedirectResponse
    {
        [$company, $actor] = $this->identity($request);
        $code = $request->input('code');
        $code = is_string($code) ? strtr($code, array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))) : '';
        try {
            if (! preg_match('/^[0-9]{6}$/D', $code) || ! $this->enrollment->confirm($company, $actor, $request->session()->getId(),
                $this->token($request), $code, $request->boolean('private_device'), $request->boolean('alerts'))) {
                return to_route('assistant.messaging.index')->with('messaging', 'invalid')
                    ->withInput($request->only(['private_device', 'alerts']));
            }
        } catch (AssistantStopped) {
            return to_route('assistant.messaging.index')->with('messaging', 'unavailable');
        }
        $request->session()->forget(self::SESSION_KEY);

        return to_route('assistant.messaging.index')->with('messaging', 'linked');
    }

    public function withdraw(Request $request): RedirectResponse
    {
        [$company, $actor] = $this->identity($request);
        $alertsOnly = $request->routeIs('assistant.messaging.alerts.stop');
        $this->enrollment->withdraw($company, $actor, $request->integer('epoch'), $alertsOnly);

        return to_route('assistant.messaging.index')->with('messaging', $alertsOnly ? 'alerts_stopped' : 'disconnected');
    }

    /** A handoff only chooses the exact server operation. Web must issue its own fresh review after reauthorization. */
    public function review(Request $request, string $delivery): RedirectResponse
    {
        [$company, $actor] = $this->identity($request);
        $job = DB::table('assistant_message_outbox')->where('delivery', $delivery)->where('kind', 'reply')
            ->where('state', 'sent')->whereNotNull('operation')->where('expires_at', '>', now())->first();
        abort_unless($job && $job->payload && isset(MessagingChannel::open($job->payload)['handoff']), 404);
        try {
            $this->authority->requireCurrent($company, $actor, $job->binding);
        } catch (AuthorizationException|AssistantStopped) {
            abort(404);
        }

        WorkspaceContext::selectMessagingReview($request, $job->operation);

        return redirect('/assistant?operation_ref='.$job->operation)->header('Referrer-Policy', 'no-referrer');
    }

    private function token(Request $request): string
    {
        $cipher = $request->session()->get(self::SESSION_KEY);

        return $cipher ? Crypt::decryptString($cipher) : '';
    }

    /** @return array{Company,User} */
    private function identity(Request $request): array
    {
        abort_if(! MessagingChannel::configured(), 404);
        abort_if($request->isMethod('POST') && $request->query->count() > 0, 400);
        $company = app(CompanyContext::class)->company();
        $actor = $request->user();
        abort_if(app(SupportViewContext::class)->active() || $request->hasHeader('Authorization')
            || ! $actor instanceof User || ! $actor->belongsToCompany($company->id), 403);
        abort_if($request->isMethod('POST') && $request->input('company') !== $company->public_id, 409);

        return [$company, $actor];
    }
}
