<?php

namespace App\Services\Notifications;

use App\Models\Membership;
use App\Models\Workspace;
use App\Services\ActionItemService;
use App\Support\AccessContext;
use Illuminate\Support\Facades\DB;

/**
 * Turns each member's action items into notifications (in-app + email per their preferences) once an item is due now:
 * overdue, due within two weeks or a high-priority decision. One per item and due date; snoozed items don't notify.
 */
final class AlertService
{
    public function __construct(private readonly NotificationService $notify) {}

    public function run(?string $workspaceId = null): array
    {
        $stats = [];
        foreach (Workspace::query()->when($workspaceId, fn ($q) => $q->where('id', $workspaceId))->get() as $ws) {
            $count = 0;
            foreach (Membership::where('workspace_id', $ws->id)->where('status', 'active')->with('user')->get() as $m) {
                if (! $m->user) {
                    continue;
                }
                try {
                    $items = (new ActionItemService(new AccessContext($m->user, $ws, $m)))->items();
                } catch (\Throwable $e) {
                    report($e);
                    continue;
                }
                foreach ($items as $i) {
                    if ($i['urgency'] !== 'now') {
                        continue;
                    }
                    $overdue = $i['days_left'] !== null && $i['days_left'] < 0;
                    $body = implode(' · ', array_filter([$i['detail'], $i['due_on'] ? ($overdue ? 'Was due ' : 'Due ').$i['due_on'] : null, $i['amount'] ? '$'.number_format((float) $i['amount'], 2) : null]));
                    $count += $this->notify->notify($ws->id, [$m->id], $i['kind'], $i['title'], $body ?: null, "/w/{$ws->id}/actions?item=".rawurlencode($i['key']),
                        "action:{$i['key']}:".($i['due_on'] ?? 'open'), 'high', $i['due_on']);
                }
            }
            $stats[$ws->id] = $count;
        }
        // Expire break-glass grants.
        DB::table('break_glass_requests')->where('status', 'released')->where('expires_at', '<', now())->update(['status' => 'expired']);

        return $stats;
    }
}
