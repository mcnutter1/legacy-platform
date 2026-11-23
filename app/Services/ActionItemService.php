<?php

namespace App\Services;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Action items generated from the records themselves: renewals and expirations (IDs, policies, registrations, estate
 * reviews), money due (estimated tax, filings, tasks) and missing information (no current value, no policy document).
 * Each item names the record to update so the UI can offer a quick action; members can snooze an item until a date.
 */
final class ActionItemService
{
    public const NOW_DAYS = 14;

    public const SOON_DAYS = 60;

    public function __construct(private readonly AccessContext $ctx) {}

    /** @return list<array<string, mixed>> sorted most urgent first */
    public function items(bool $includeSnoozed = false, ?string $subjectType = null, ?string $subjectId = null, ?array $netWorth = null): array
    {
        $ctx = $this->ctx;
        $today = now()->startOfDay();
        $horizon = $today->copy()->addDays(self::SOON_DAYS)->toDateString();
        $items = [];
        $add = function (string $key, string $kind, string $title, ?string $due, array $subject, array $record, array $extra = []) use (&$items, $today) {
            $left = $due ? (int) $today->diffInDays(Carbon::parse($due), false) : null;
            $items[] = ['key' => $key, 'kind' => $kind, 'title' => $title, 'due_on' => $due, 'days_left' => $left,
                'urgency' => $left === null ? 'info' : ($left <= self::NOW_DAYS ? 'now' : 'soon'), 'subject' => $subject, 'record' => $record] + $extra + ['detail' => null, 'amount' => null];
        };
        $rec = fn (string $type, object $r) => ['type' => $type, 'id' => $r->id, 'version' => (int) $r->edit_version, 'scope_id' => $r->scope_id ?? null];

        if ($ctx->canAny('household')) {
            $people = $ctx->constrain(DB::table('persons'), 'household')->whereNull('archived_at')->pluck('display_name', 'id');
            foreach ($ctx->constrain(DB::table('person_documents'), 'household')->whereNull('archived_at')->whereIn('status', ['current', 'renewing'])->whereNotNull('expires_on')->get() as $d) {
                $window = (int) ($d->renew_reminder_days ?? (PeopleService::RENEW_DAYS[$d->kind] ?? 60));
                if ($d->expires_on > $today->copy()->addDays(max($window, self::SOON_DAYS))->toDateString() || ! isset($people[$d->person_id])) {
                    continue;
                }
                $label = $d->label ?: ucfirst(str_replace('_', ' ', $d->kind));
                $expired = $d->expires_on < $today->toDateString();
                $add("id:{$d->id}", 'id_renewal', ($expired ? 'Expired: ' : 'Renew: ')."{$people[$d->person_id]}'s {$label}", $d->expires_on,
                    ['type' => 'person', 'id' => $d->person_id, 'label' => $people[$d->person_id]], $rec('person_documents', $d),
                    ['detail' => $d->status === 'renewing' ? 'Renewal in progress' : ($expired ? null : "Renewal window is {$window} days"),
                        'urgency_override' => $d->status === 'renewing' ? 'soon' : null]);
            }
        }
        if ($ctx->canAny('insurance')) {
            foreach ($ctx->constrain(DB::table('insurance_policies'), 'insurance')->whereNull('archived_at')->where('status', 'active')->get() as $p) {
                $subject = ['type' => 'policy', 'id' => $p->id, 'label' => $p->name];
                if ($p->term_end && $p->term_end <= $horizon && ! $p->employer_sponsored) {
                    $add("policy:{$p->id}", 'policy_renewal', ($p->term_end < $today->toDateString() ? 'Renewal overdue: ' : 'Renew: ').$p->name, $p->term_end, $subject, $rec('insurance_policies', $p),
                        ['detail' => $p->carrier, 'amount' => $p->premium ? Dec::norm($p->premium) : null, 'context' => ['term_start' => $p->term_start, 'term_end' => $p->term_end, 'premium' => $p->premium]]);
                } elseif (! $p->document_id && ! $p->employer_sponsored) {
                    $add("policy_doc:{$p->id}", 'missing_document', "Add the policy document: {$p->name}", null, $subject, $rec('insurance_policies', $p), ['detail' => 'No declarations page or policy on file']);
                }
            }
        }
        if ($ctx->canAny('assets')) {
            foreach ($ctx->constrain(DB::table('assets'), 'assets')->whereNull('archived_at')->where('status', 'owned')->whereNotNull('registration_expires_on')->where('registration_expires_on', '<=', $horizon)->get() as $a) {
                $add("registration:{$a->id}", 'registration_renewal', ($a->registration_expires_on < $today->toDateString() ? 'Registration expired: ' : 'Renew registration: ').$a->name,
                    $a->registration_expires_on, ['type' => 'asset', 'id' => $a->id, 'label' => $a->name], $rec('assets', $a), ['detail' => $a->registration_state ? "{$a->registration_state} registration" : null]);
            }
        }
        if ($ctx->canAny('estate')) {
            foreach ($ctx->constrain(DB::table('estate_documents'), 'estate')->whereNull('archived_at')->where('status', 'executed')->whereNotNull('review_due_on')->where('review_due_on', '<=', $horizon)->get() as $e) {
                $add("estate_review:{$e->id}", 'estate_review', "Review: {$e->title}", $e->review_due_on, ['type' => $e->entity_id ? 'entity' : 'person', 'id' => $e->entity_id ?? $e->person_id, 'label' => $e->title],
                    $rec('estate_documents', $e), ['detail' => 'Scheduled attorney review']);
            }
        }
        if ($ctx->canAny('tax')) {
            foreach ($ctx->constrain(DB::table('tax_payments'), 'tax')->whereNull('archived_at')->where('status', 'planned')->whereNotNull('due_on')->where('due_on', '<=', $horizon)->get() as $t) {
                $add("tax_payment:{$t->id}", 'tax_payment', "Estimated tax due ({$t->jurisdiction}".($t->installment ? " Q{$t->installment}" : '').')', $t->due_on,
                    ['type' => 'tax', 'id' => $t->tax_unit_id, 'label' => 'Tax'], $rec('tax_payments', $t), ['amount' => Dec::norm($t->amount)]);
            }
        }
        if ($ctx->canAny('governance')) {
            foreach ($ctx->constrain(DB::table('legal_obligations'), 'governance')->whereNull('archived_at')->where('status', 'open')->where('due_on', '<=', $horizon)->get() as $o) {
                $add("filing:{$o->id}", 'filing', "Filing due: {$o->title}", $o->due_on, ['type' => $o->entity_id ? 'entity' : 'governance', 'id' => $o->entity_id, 'label' => $o->title],
                    $rec('legal_obligations', $o), ['detail' => $o->recurrence && $o->recurrence !== 'none' ? ucfirst($o->recurrence) : null, 'context' => ['recurrence' => $o->recurrence]]);
            }
        }
        foreach ((new ResourceService($ctx))->query(Registry::get('tasks'))->whereNull('archived_at')->whereIn('status', ['open', 'in_progress'])->whereNotNull('due_on')->where('due_on', '<=', $horizon)->limit(50)->get() as $t) {
            $add("task:{$t->id}", 'task', $t->title, $t->due_on, ['type' => $t->related_type ?: 'task', 'id' => $t->related_id, 'label' => $t->title], $rec('tasks', $t), ['detail' => $t->description ? mb_substr($t->description, 0, 120) : null]);
        }
        $nw = $netWorth ?? ($ctx->canAny('assets') || $ctx->canAny('real_estate') ? app(NetWorthService::class)->compute($ctx) : ['unvalued' => []]);
        foreach ($nw['unvalued'] as $u) {
            if (in_array($u['type'], ['asset', 'property'], true)) {
                $add("value:{$u['type']}:{$u['id']}", 'missing_value', "Record a current value: {$u['label']}", null, ['type' => $u['type'], 'id' => $u['id'], 'label' => $u['label']],
                    ['type' => $u['type'] === 'asset' ? 'assets' : 'properties', 'id' => $u['id'], 'version' => null, 'scope_id' => null], ['detail' => 'Excluded from net worth until valued']);
            }
        }

        foreach ($items as &$i) {
            $i['urgency'] = $i['urgency_override'] ?? $i['urgency'];
            unset($i['urgency_override']);
        }
        unset($i);
        if ($subjectType) {
            $items = array_values(array_filter($items, fn ($i) => $i['subject']['type'] === $subjectType && $i['subject']['id'] === $subjectId));
        }
        $snoozes = DB::table('action_snoozes')->where('workspace_id', $ctx->workspace->id)->where('membership_id', $ctx->membership->id)
            ->where('snoozed_until', '>', $today->toDateString())->pluck('snoozed_until', 'item_key');
        $out = [];
        foreach ($items as $i) {
            $i['snoozed_until'] = $snoozes[$i['key']] ?? null;
            if ($includeSnoozed || ! $i['snoozed_until']) {
                $out[] = $i;
            }
        }
        $rank = ['now' => 0, 'soon' => 1, 'info' => 2];
        usort($out, fn ($a, $b) => [$rank[$a['urgency']], $a['due_on'] ?? '9999', $a['title']] <=> [$rank[$b['urgency']], $b['due_on'] ?? '9999', $b['title']]);

        return $out;
    }

    /** Hide an item for this member until a date; it comes back then if still unresolved. */
    public function snooze(string $key, string $until, ?string $note = null): array
    {
        if (! preg_match('/^[a-z_]+:[A-Za-z0-9:]{26,60}$/', $key)) {
            throw new ApiError('validation_failed', 'Unknown action item.', 422);
        }
        if (! collect($this->items(true))->contains('key', $key)) {
            throw ApiError::notFound();
        }
        $date = Carbon::parse($until)->toDateString();
        if ($date <= now()->toDateString() || $date > now()->addYear()->toDateString()) {
            throw new ApiError('validation_failed', 'Snooze until a date within the next year.', 422, ['until' => ['must be after today and within a year']]);
        }
        DB::table('action_snoozes')->updateOrInsert(['workspace_id' => $this->ctx->workspace->id, 'membership_id' => $this->ctx->membership->id, 'item_key' => $key],
            ['id' => DB::table('action_snoozes')->where('workspace_id', $this->ctx->workspace->id)->where('membership_id', $this->ctx->membership->id)->where('item_key', $key)->value('id') ?? (string) \Illuminate\Support\Str::ulid(),
                'snoozed_until' => $date, 'note' => $note ? mb_substr($note, 0, 255) : null, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('action_item.snoozed', 'action_item', null, ['key' => $key, 'until' => $date]);

        return ['key' => $key, 'snoozed_until' => $date];
    }

    public function unsnooze(string $key): void
    {
        DB::table('action_snoozes')->where('workspace_id', $this->ctx->workspace->id)->where('membership_id', $this->ctx->membership->id)->where('item_key', $key)->delete();
    }
}
