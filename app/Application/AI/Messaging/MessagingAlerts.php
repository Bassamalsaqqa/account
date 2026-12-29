<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Platform\AssistantStopped;
use App\Application\Reporting\Queries\ExpiryReportQuery;
use App\Application\Reporting\Queries\LowStockReportQuery;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** One neutral daily inventory digest per eligible staff link. Never accept a recipient or message from a caller. */
final readonly class MessagingAlerts
{
    public function __construct(private SenderAuthority $authority, private AssistantAccess $access, private AssistantReportCatalog $catalog) {}

    /** Bounded keyset page. Return the last visited actor for the next scheduled slice, or zero at end. */
    public function collect(int $after = 0, int $limit = 10): int
    {
        if (! MessagingChannel::enabled() || config('assistant_platform.enabled') !== true
            || DB::table('assistant_platform')->where('id', 1)->value('alerts') !== 1) {
            return 0;
        }
        $links = DB::table('assistant_message_links')->where('actor_id', '>', $after)->where('alerts', true)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->orderBy('actor_id')->limit(max(1, min(25, $limit)))->get();
        foreach ($links as $link) {
            try {
                $this->authority->within($link, function (Company $company, User $actor) use ($link) {
                    $this->authority->requireCurrent($company, $actor, $link->binding);
                    $day = now($company->timezone);
                    $event = implode('|', [$company->id, $actor->id, $link->epoch, 'inventory', $day->toDateString()]);
                    if (DB::table('assistant_message_outbox')->where('delivery',
                        MessagingChannel::digest('delivery', $link->binding, 'alert', $event))->exists()
                        || ! $this->needed($company, $actor, $link)) {
                        return;
                    }
                    DB::transaction(function () use ($company, $actor, $link, $event, $day) {
                        $current = $this->authority->current($company, $actor, $link->binding, true);
                        if ($current->alerts && $this->access->alertsAvailable($company, $actor, 'messaging', true)) {
                            Outbox::enqueue($link->binding, 'alert', $event, ['day' => $day->toDateString()],
                                $day->endOfDay()->timezone(config('app.timezone'))->toDateTimeString());
                        }
                    }, 3);
                });
            } catch (AuthorizationException|AssistantStopped|AssistantUnavailable) {
                continue;
            }
        }

        return $links->last()->actor_id ?? 0;
    }

    /** Check the deterministic business condition again before dispatch. Never cache amounts, stock or customer names. */
    public function needed(Company $company, User $actor, object $link): bool
    {
        if (! $link->alerts || ! $this->access->alertsAvailable($company, $actor, 'messaging')) {
            return false;
        }
        $keys = $this->catalog->permittedKeys($company, $actor);
        $filters = ['preset' => 'today', 'per_page' => 1];
        if (in_array('inventory.low-stock', $keys, true)) {
            $this->catalog->authorize($company, $actor, 'inventory.low-stock');
            if (app(LowStockReportQuery::class)->execute($company, $filters, $actor)->totals['total_alert_count'] > 0) {
                return true;
            }
        }
        if (in_array('inventory.expiry', $keys, true)) {
            $this->catalog->authorize($company, $actor, 'inventory.expiry');
            $lots = app(ExpiryReportQuery::class)->execute($company, $filters, $actor)->totals;

            return $lots['expired_count'] > 0 || $lots['soon_count'] > 0;
        }

        return false;
    }
}
