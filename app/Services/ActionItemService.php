<?php

namespace App\Services;

use App\Resources\RecordLabels;
use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Services\RealEstate\HomeSystemService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
            // An expired document still needs replacing; only replaced, lost and archived ones drop off.
            foreach ($ctx->constrain(DB::table('person_documents'), 'household')->whereNull('archived_at')->whereIn('status', ['current', 'renewing', 'expired'])->whereNotNull('expires_on')->get() as $d) {
                $window = (int) ($d->renew_reminder_days ?? (PeopleService::RENEW_DAYS[$d->kind] ?? 60));
                if ($d->expires_on > $today->copy()->addDays(max($window, self::SOON_DAYS))->toDateString() || ! isset($people[$d->person_id])) {
                    continue;
                }
                $label = $d->label ?: ucfirst(str_replace('_', ' ', $d->kind));
                $expired = $d->expires_on < $today->toDateString();
                $first = strtok((string) $people[$d->person_id], ' ');
                $what = stripos($label, (string) $first) !== false ? $label : "{$people[$d->person_id]}'s {$label}";
                $add("id:{$d->id}", 'id_renewal', ($expired ? 'Expired: ' : 'Renew: ').$what, $d->expires_on,
                    ['type' => 'person', 'id' => $d->person_id, 'label' => $people[$d->person_id]], $rec('person_documents', $d),
                    ['detail' => $d->status === 'renewing' ? 'Renewal in progress' : ($expired ? null : "Renewal window is {$window} days"),
                        'urgency_override' => $d->status === 'renewing' ? 'soon' : null]);
            }
            // Loyalty programs: points about to expire (90 days), elite status ending, vouchers and certificates expiring.
            $pointsBy = $today->copy()->addDays(90)->toDateString();
            $since = $today->copy()->subDays(30)->toDateString();
            foreach ($ctx->constrain(DB::table('person_programs'), 'household')->whereNull('archived_at')
                ->where(fn ($w) => $w->whereBetween('points_expire_on', [$since, $pointsBy])->orWhere(fn ($x) => $x->whereNotNull('status_level')->whereBetween('status_expires_on', [$since, $horizon])))
                ->get() as $p) {
                if (! isset($people[$p->person_id])) {
                    continue;
                }
                $who = $people[$p->person_id];
                $subject = ['type' => 'person', 'id' => $p->person_id, 'label' => $who];
                if ($p->points_expire_on && $p->points_expire_on >= $since && $p->points_expire_on <= $pointsBy) {
                    $expired = $p->points_expire_on < $today->toDateString();
                    if ($p->kind === 'voucher') {
                        $add("program_redeemable:{$p->id}", 'redeemable_expiring', ($expired ? 'Expired: ' : 'Use before it expires: ')."{$p->program} ({$who})", $p->points_expire_on, $subject,
                            $rec('person_programs', $p), ['amount' => $p->estimated_value !== null ? Dec::norm($p->estimated_value) : null, 'detail' => $p->status_level]);
                    } elseif (($n = (int) ($p->expiring_balance ?: $p->balance)) > 0) {
                        $unit = $p->currency && $p->currency !== 'other' ? $p->currency : 'points';
                        $add("program_points:{$p->id}", 'points_expiring', ($expired ? 'Expired: ' : '').number_format($n)." {$unit} ".($expired ? '' : 'expire ')."— {$p->program} ({$who})", $p->points_expire_on,
                            $subject, $rec('person_programs', $p), ['amount' => LoyaltyPrograms::value(null, $n, $p->point_value_cents),
                                'detail' => 'Earning or redeeming any amount extends the expiry in most programs']);
                    }
                }
                // Rank 0 is a program's base (non-elite) level: nothing to lose.
                if ($p->status_level && (string) $p->status_rank !== '0' && $p->status_expires_on && $p->status_expires_on >= $since && $p->status_expires_on <= $horizon) {
                    $add("program_status:{$p->id}", 'status_expiring', ($p->status_expires_on < $today->toDateString() ? 'Status ended: ' : 'Status ends: ')."{$p->status_level} — {$p->program} ({$who})",
                        $p->status_expires_on, $subject, $rec('person_programs', $p),
                        ['detail' => $p->points_to_next_level !== null && $p->next_level ? number_format((int) $p->points_to_next_level)." more to reach {$p->next_level}" : 'Requalify, or plan around losing the benefits']);
                }
            }
        }
        if ($ctx->canAny('insurance')) {
            foreach ($ctx->constrain(DB::table('insurance_policies'), 'insurance')->whereNull('archived_at')->where('status', 'active')->get() as $p) {
                $subject = ['type' => 'policy', 'id' => $p->id, 'label' => $p->name];
                if ($p->term_end && $p->term_end <= $horizon && ! $p->employer_sponsored) {
                    $add("policy:{$p->id}", 'policy_renewal', ($p->term_end < $today->toDateString() ? 'Renewal overdue: ' : 'Renew: ').$p->name, $p->term_end, $subject, $rec('insurance_policies', $p),
                        ['detail' => $p->carrier, 'amount' => $p->premium ? Dec::norm($p->premium) : null, 'context' => ['term_start' => $p->term_start, 'term_end' => $p->term_end, 'premium' => $p->premium]]);
                } elseif (! $p->document_id && ! $p->employer_sponsored
                    && ! DB::table('document_links')->where('subject_type', 'policy')->where('subject_id', $p->id)->whereNull('archived_at')->exists()) {
                    $add("policy_doc:{$p->id}", 'missing_document', "Add the policy document: {$p->name}", null, $subject, $rec('insurance_policies', $p), ['detail' => 'No declarations page or policy on file']);
                }
            }
            // Coverage gaps from the insurance matrix (high and medium); excluding one on either page hides it in both.
            if ($subjectType === null || in_array($subjectType, ['property', 'asset', 'person', 'entity', 'policy', 'insurance'], true)) {
                try {
                    $gaps = (new InsuranceMatrix($ctx))->build()['recommendations'];
                } catch (\Throwable $e) {
                    report($e);
                    $gaps = [];
                }
                foreach ($gaps as $g) {
                    if (! in_array($g['priority'], ['high', 'medium'], true)) {
                        continue;
                    }
                    $s = $g['subject'] ?? null;
                    $subject = $s ? ['type' => $s['type'], 'id' => $s['id'], 'label' => $s['name']]
                        : (isset($g['policy_id']) ? ['type' => 'policy', 'id' => $g['policy_id'], 'label' => $g['area']] : ['type' => 'insurance', 'id' => null, 'label' => $g['area']]);
                    $add('insurance_gap:'.substr(hash('sha256', $g['key']), 0, 32), 'insurance_gap', $g['title'], null, $subject,
                        ['type' => 'insurance_policies', 'id' => $g['policy_id'] ?? '', 'version' => null, 'scope_id' => null],
                        ['detail' => $g['detail'], 'context' => ['rec_key' => $g['key'], 'priority' => $g['priority'], 'area' => $g['area'], 'policy_id' => $g['policy_id'] ?? null],
                            'urgency_override' => $g['priority'] === 'high' ? 'soon' : 'info']);
                }
            }
        }
        if ($ctx->canAny('assets')) {
            foreach ($ctx->constrain(DB::table('assets'), 'assets')->whereNull('archived_at')->where('status', 'owned')->whereNotNull('registration_expires_on')->where('registration_expires_on', '<=', $horizon)->get() as $a) {
                $add("registration:{$a->id}", 'registration_renewal', ($a->registration_expires_on < $today->toDateString() ? 'Registration expired: ' : 'Renew registration: ').$a->name,
                    $a->registration_expires_on, ['type' => 'asset', 'id' => $a->id, 'label' => $a->name], $rec('assets', $a), ['detail' => $a->registration_state ? "{$a->registration_state} registration" : null]);
            }
        }
        // Expiring key documents on assets and properties (warranties, inspections, rental permits…); a registration's expiry is tracked on the vehicle itself.
        foreach (['asset_documents' => ['assets', 'asset_id', 'assets', 'asset'], 'property_documents' => ['real_estate', 'property_id', 'properties', 'property']] as $table => [$domain, $parent, $subjects, $docSubject]) {
            if (! $ctx->canAny($domain)) {
                continue;
            }
            $flowed = array_keys(array_filter(Registry::get($table)['variants']['flows'] ?? [], fn ($f) => isset($f['expires_on'])));
            $docs = $ctx->constrain(DB::table($table), $domain)->whereNull('archived_at')->whereIn('status', ['current', 'renewing', 'expired'])->whereNotNull('expires_on')
                ->whereNotIn('kind', $flowed ?: ['-'])->get();
            $names = $docs->isEmpty() ? collect() : $ctx->constrain(DB::table($subjects), $domain)->whereIn('id', $docs->pluck($parent))->pluck('name', 'id');
            foreach ($docs as $d) {
                $window = (int) ($d->renew_reminder_days ?? 30);
                if ($d->expires_on > $today->copy()->addDays(max($window, self::SOON_DAYS))->toDateString() || ! isset($names[$d->{$parent}])) {
                    continue;
                }
                $what = ($d->label ?: ucfirst(str_replace('_', ' ', $d->kind))).' — '.$names[$d->{$parent}];
                $add("keydoc:{$d->id}", 'document_renewal', ($d->expires_on < $today->toDateString() ? 'Expired: ' : 'Renew: ').$what, $d->expires_on,
                    ['type' => $docSubject, 'id' => $d->{$parent}, 'label' => $names[$d->{$parent}]], $rec($table, $d), ['detail' => $d->status === 'renewing' ? 'Renewal in progress' : null]);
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
            $years = now()->month <= 4 ? [now()->year - 1, now()->year] : [now()->year];
            // Things to finish before filing are due on the filing date; until then they're missing information.
            $filing = fn (int $y) => ($d = ($y + 1).'-04-15') <= $horizon ? $d : null;
            foreach ($ctx->constrain(DB::table('charitable_donations'), 'tax')->whereNull('archived_at')->whereIn('tax_year', $years)->get() as $g) {
                $v = (float) $g->total_value;
                $subject = ['type' => 'deductions', 'id' => null, 'label' => 'Deductions'];
                if ($v >= 250 && ! $g->acknowledgment) {
                    $add("donation_receipt:{$g->id}", 'donation_receipt', "Get a receipt from {$g->charity_name}", $filing((int) $g->tax_year), $subject, $rec('charitable_donations', $g),
                        ['amount' => Dec::norm((string) $g->total_value), 'detail' => 'Donations of $250 or more need a written acknowledgment before you file', 'link' => 'tax/deductions']);
                }
                if ($v > 500 && (! $g->how_acquired || ! $g->acquired_on || $g->cost_basis === null)) {
                    $add("donation_8283:{$g->id}", 'donation_details', "Add Form 8283 details: {$g->charity_name} donation", $filing((int) $g->tax_year), $subject, $rec('charitable_donations', $g),
                        ['amount' => Dec::norm((string) $g->total_value), 'detail' => 'How and when you got the items, and what you paid', 'link' => 'tax/deductions']);
                }
            }
            foreach ($ctx->constrain(DB::table('deductible_items'), 'tax')->whereNull('archived_at')->whereIn('tax_year', $years)->where('bucket', 'vehicle_registration')
                ->where('status', 'included')->whereNull('amount_override')->get() as $di) {
                $add("deduction_review:{$di->id}", 'deduction_review', 'Set the deductible part of a registration fee: '.($di->merchant ?: $di->description ?: 'registration'), $filing((int) $di->tax_year),
                    ['type' => 'deductions', 'id' => null, 'label' => 'Deductions'], $rec('deductible_items', $di),
                    ['amount' => Dec::norm((string) $di->amount), 'detail' => 'Only the value-based part counts (usually $0 in New Jersey); set it or exclude the item', 'link' => 'tax/deductions']);
            }
            foreach ($ctx->constrain(DB::table('tax_units'), 'tax')->whereNull('archived_at')->whereIn('tax_year', $years)->get() as $u) {
                $run = DB::table('tax_runs')->where('tax_unit_id', $u->id)->where('kind', '!=', 'strategy')->whereIn('status', ['estimate', 'calculated', 'reconciled', 'cpa_reviewed'])
                    ->orderByDesc('created_at')->first(['input_manifest']);
                $missing = $run ? (json_decode((string) $run->input_manifest, true)['missing_inputs'] ?? []) : [];
                foreach (array_slice($missing, 0, 12) as $m) {
                    if (str_contains($m, 'not yet classified as repair or improvement')) {
                        continue;
                    }
                    $add('tax_input:'.$u->id.':'.substr(md5($m), 0, 12), 'tax_missing_input', "{$u->tax_year} tax: ".mb_strimwidth($m, 0, 110, '…'), $filing((int) $u->tax_year),
                        ['type' => 'tax', 'id' => $u->id, 'label' => "{$u->tax_year} tax"], $rec('tax_units', $u), ['detail' => mb_substr($m, 0, 300), 'link' => "tax/units/{$u->id}"]);
                }
            }
            if ($ctx->canAny('real_estate')) {
                foreach ($ctx->constrain(DB::table('property_expenses'), 'real_estate', 'read', null, 'property_expenses')->join('properties as p', 'p.id', '=', 'property_expenses.property_id')
                    ->whereNull('property_expenses.archived_at')->where('property_expenses.treatment', 'undetermined')->where('property_expenses.incurred_on', '>=', min($years).'-01-01')
                    ->groupBy('property_expenses.property_id', 'p.name', 'p.scope_id', 'p.edit_version')
                    ->selectRaw('property_expenses.property_id as id, p.name, p.scope_id, p.edit_version, COUNT(*) as n, SUM(property_expenses.amount) as total, MIN(property_expenses.incurred_on) as first')->get() as $x) {
                    $add("classify_expenses:{$x->id}", 'classify_expense', "Classify {$x->n} expense".($x->n == 1 ? '' : 's')." as repair or improvement: {$x->name}", $filing((int) substr((string) $x->first, 0, 4)),
                        ['type' => 'property', 'id' => $x->id, 'label' => $x->name], ['type' => 'properties', 'id' => $x->id, 'version' => (int) $x->edit_version, 'scope_id' => $x->scope_id],
                        ['amount' => Dec::norm((string) $x->total), 'detail' => 'Repairs are deducted on Schedule E; improvements are depreciated. The tax forecast stays an estimate until these are classified.',
                            'link' => "businesses/rentals/{$x->id}?tab=expenses"]);
                }
            }
        }
        if ($ctx->canAny('governance')) {
            foreach ($ctx->constrain(DB::table('legal_obligations'), 'governance')->whereNull('archived_at')->whereIn('status', ['open', 'prepared', 'extended'])->where('due_on', '<=', $horizon)->get() as $o) {
                $add("filing:{$o->id}", 'filing', "Filing due: {$o->title}", $o->due_on, ['type' => $o->entity_id ? 'entity' : 'governance', 'id' => $o->entity_id, 'label' => $o->title],
                    $rec('legal_obligations', $o), ['detail' => implode(' · ', array_filter([$o->form, $o->status !== 'open' ? ucfirst($o->status) : null, $o->fee !== null ? 'Fee $'.number_format((float) $o->fee, 2) : null,
                        ! $o->form && $o->recurrence && $o->recurrence !== 'none' ? ucfirst($o->recurrence) : null])) ?: null, 'amount' => $o->fee !== null ? Dec::norm($o->fee) : null,
                        'context' => ['recurrence' => $o->recurrence], 'link' => $o->entity_id ? "family/entities/{$o->entity_id}?tab=filings&filing={$o->id}" : null]);
            }
        }
        foreach ((new ResourceService($ctx))->query(Registry::get('tasks'))->whereNull('archived_at')->whereIn('status', ['open', 'in_progress'])->whereNotNull('due_on')->where('due_on', '<=', $horizon)->limit(50)->get() as $t) {
            $add("task:{$t->id}", 'task', $t->title, $t->due_on, ['type' => $t->related_type ?: 'task', 'id' => $t->related_id, 'label' => $t->title], $rec('tasks', $t), ['detail' => $t->description ? mb_substr($t->description, 0, 120) : null]);
        }
        // Decisions raised by extraction, tax, estate runs and MCP proposals (formerly the review inbox).
        foreach ((new ResourceService($ctx))->query(Registry::get('review_items'))->where('status', 'open')->orderBy('created_at')->limit(200)->get() as $r) {
            $evidence = is_string($r->evidence) ? json_decode($r->evidence, true) : (array) $r->evidence;
            $add("review:{$r->id}", 'review', $r->title, $r->due_on ? substr((string) $r->due_on, 0, 10) : null, ['type' => $r->subject_type ?: 'review', 'id' => $r->subject_id, 'label' => $r->title],
                $rec('review_items', $r), ['detail' => $r->reason ? mb_substr($r->reason, 0, 160) : null,
                    'review' => ['kind' => $r->kind, 'domain' => $r->domain, 'severity' => $r->severity, 'reason' => $r->reason, 'evidence' => $evidence ?: null, 'created_at' => (string) $r->created_at],
                    'urgency_override' => $r->due_on ? null : ($r->severity === 'high' ? 'now' : 'soon')]);
        }
        if ($ctx->canAny('compensation')) {
            foreach ($ctx->constrain(DB::table('equity_grants'), 'compensation')->whereNull('archived_at')->whereIn('status', ['active', 'fully_vested'])->whereNotNull('expiration_date')
                ->whereBetween('expiration_date', [$today->toDateString(), $today->copy()->addDays(90)->toDateString()])->get() as $g) {
                $add("grant_expiry:{$g->id}", 'grant_expiring', "Equity grant expires: {$g->company_name}", $g->expiration_date, ['type' => 'grant', 'id' => $g->id, 'label' => $g->company_name],
                    $rec('equity_grants', $g), ['detail' => 'Exercise or let it lapse before expiry', 'link' => "employment/grants/{$g->id}", 'urgency_override' => 'now']);
            }
            // Past their vest date but not vested automatically: conditions to confirm, or the job ended first.
            $grants = $ctx->constrain(DB::table('equity_grants'), 'compensation')->whereNull('archived_at')->where('status', 'active')->get()->keyBy('id');
            $ended = DB::table('employments')->whereIn('id', $grants->pluck('employment_id')->filter())->whereNotNull('end_on')->pluck('end_on', 'id');
            foreach (DB::table('equity_tranches')->whereIn('grant_id', $grants->keys())->whereNull('archived_at')->where('status', 'scheduled')
                ->where('vest_date', '<', $today->toDateString())->orderBy('vest_date')->get() as $t) {
                $g = $grants[$t->grant_id];
                $jobEnded = ($end = $ended[$g->employment_id ?? ''] ?? null) && $end < $t->vest_date;
                if ($t->condition === 'time' && ! $jobEnded) {
                    continue;
                }
                $type = RecordLabels::e($g->grant_type);
                $add("vest_confirm:{$t->id}", 'vest_confirm', "Confirm vesting: {$g->company_name} {$type}", $t->vest_date, ['type' => 'grant', 'id' => $g->id, 'label' => $g->company_name],
                    $rec('equity_tranches', $t), ['detail' => number_format((float) $t->units).' units scheduled '.Carbon::parse($t->vest_date)->format('M j, Y').' · '
                        .($jobEnded ? 'the job ended '.Carbon::parse($end)->format('M j, Y').' — vested (acceleration) or forfeited?' : RecordLabels::e($t->condition).' condition — was it met?'),
                        'urgency_override' => 'now']);
            }
            foreach ($ctx->constrain(DB::table('equity_grants'), 'compensation')->whereNull('archived_at')->where('election_83b_filed', false)->whereNotNull('election_83b_deadline')
                ->whereBetween('election_83b_deadline', [$today->toDateString(), $horizon])->get() as $g) {
                $add("election_83b:{$g->id}", 'election_83b', "83(b) election deadline: {$g->company_name}", $g->election_83b_deadline, ['type' => 'grant', 'id' => $g->id, 'label' => $g->company_name],
                    $rec('equity_grants', $g), ['detail' => 'File with the IRS within 30 days of the grant; mark it filed on the grant', 'link' => "employment/grants/{$g->id}", 'urgency_override' => 'now']);
            }
        }
        if ($ctx->canAny('ledger')) {
            foreach ($ctx->constrain(DB::table('source_connections'), 'ledger')->whereNull('archived_at')->whereNotNull('last_success_at')->get() as $c) {
                if (now()->diffInHours($c->last_success_at, true) > ($c->freshness_hours ?: 168)) {
                    $add("stale_source:{$c->id}", 'stale_source', "Data source is stale: {$c->label}", null, ['type' => 'source', 'id' => $c->id, 'label' => $c->label], $rec('source_connections', $c),
                        ['detail' => 'Last successful sync '.Carbon::parse($c->last_success_at)->toFormattedDateString(), 'link' => 'integrations']);
                }
            }
            if (now()->month >= 10 && $ctx->canAny('household')) {
                foreach ($ctx->constrain(DB::table('accounts'), 'ledger', 'read', null, 'accounts')->join('persons as p', 'p.id', '=', 'accounts.owner_person_id')
                    ->whereIn('accounts.kind', ['ira', '401k', '403b', '457b', 'sep_ira'])->whereNull('accounts.archived_at')->whereNotNull('p.birth_date')
                    ->get(['accounts.id', 'accounts.name', 'accounts.scope_id', 'accounts.edit_version', 'p.birth_date']) as $a) {
                    $by = (int) substr($a->birth_date, 0, 4);
                    if (now()->year - $by >= ($by <= 1959 ? 73 : 75)) {
                        $add("rmd:{$a->id}:".now()->year, 'rmd', "Required minimum distribution: {$a->name}", now()->year.'-12-31', ['type' => 'account', 'id' => $a->id, 'label' => $a->name],
                            $rec('accounts', $a), ['link' => "accounts/{$a->id}"]);
                    }
                }
            }
        }
        if ($ctx->canAny('real_estate')) {
            $escrowed = $ctx->canAny('debt') ? $ctx->constrain(DB::table('liabilities'), 'debt')->whereNull('archived_at')->where('status', 'active')
                ->where('collateral_type', 'property')->where('escrow_amount', '>', 0)->pluck('collateral_id')->flip() : collect();
            foreach ($ctx->constrain(DB::table('property_tax_installments'), 'real_estate')->whereNull('archived_at')->whereIn('status', ['projected', 'billed'])->whereNull('bank_paid_on')
                ->whereBetween('due_on', [$today->copy()->subDays(120)->toDateString(), $today->copy()->addDays(30)->toDateString()])->get() as $i) {
                $late = $i->due_on < $today->copy()->subDays(10)->toDateString();
                // The mortgage servicer pays escrowed taxes; only a missed one needs attention.
                if (($late && ($i->status !== 'billed' || $i->source !== 'tax_portal')) || (! $late && isset($escrowed[$i->property_id]))) {
                    continue;
                }
                $add("property_tax:{$i->id}", 'property_tax', ($late ? 'Property tax past due' : 'Property tax due')." (Q{$i->quarter} {$i->tax_year})", $i->due_on,
                    ['type' => 'property', 'id' => $i->property_id, 'label' => 'Property tax'], $rec('property_tax_installments', $i),
                    ['amount' => $i->amount ? Dec::norm($i->amount) : null, 'detail' => $late ? 'Accruing interest after the 10-day grace period' : '10-day grace period before interest', 'link' => "real-estate/{$i->property_id}?tab=taxes"]);
            }
            foreach ($ctx->constrain(DB::table('properties'), 'real_estate')->whereNull('archived_at')->where('status', 'owned')->get(['id', 'name', 'scope_id', 'edit_version']) as $p) {
                $last = DB::table('valuations')->where('workspace_id', $ctx->workspace->id)->where('subject_type', 'property')->where('subject_id', $p->id)->where('status', 'accepted')->whereNull('archived_at')->max('as_of');
                if ($last && $last < $today->copy()->subYear()->toDateString()) {
                    $add("stale_value:{$p->id}", 'missing_value', "Update the value: {$p->name}", null, ['type' => 'property', 'id' => $p->id, 'label' => $p->name],
                        $rec('properties', $p), ['detail' => 'Last accepted valuation '.Carbon::parse($last)->toFormattedDateString()]);
                }
            }
        }
        // Home systems: repairs, service due, warranties ending, end of life, and an incomplete inventory.
        foreach ((new HomeSystemService($ctx))->actionItems() as [$key, $kind, $title, $due, $subject, $record, $extra]) {
            $add($key, $kind, $title, $due, $subject, $record, $extra);
        }
        $nw = $netWorth ?? ($ctx->canAny('assets') || $ctx->canAny('real_estate') ? app(NetWorthService::class)->compute($ctx) : ['unvalued' => []]);
        if ($ctx->canAny('debt')) {
            foreach ($ctx->constrain(DB::table('liabilities'), 'debt')->whereNull('archived_at')->where('status', 'active')->whereNotNull('payment_amount')->whereNull('first_payment_on')
                ->whereNull('payment_day')->get(['id', 'name', 'kind', 'scope_id', 'edit_version']) as $l) {
                $add("payment_date:{$l->id}", 'missing_value', "Add the payment due date: {$l->name}", null, ['type' => 'liability', 'id' => $l->id, 'label' => $l->name],
                    $rec('liabilities', $l), ['detail' => $l->kind === 'mortgage' ? 'Upcoming assumes the 1st until the first payment date is set' : 'Set the first payment date so the payment shows in Upcoming',
                        'link' => "debts/{$l->id}"]);
            }
            foreach ((new LoanPayments($ctx))->unmatched() as $u) {
                $add('untracked_loan:'.substr(hash('sha256', mb_strtolower($u['payee'])), 0, 16), 'missing_value', "Add the loan paid to {$u['payee']}", null,
                    ['type' => 'liability', 'id' => '', 'label' => $u['payee']], ['type' => 'liabilities', 'id' => '', 'version' => null, 'scope_id' => null],
                    ['amount' => $u['typical'], 'detail' => "{$u['payments']} payments in bank transactions, usually around day {$u['day']}, with no debt recorded", 'link' => 'debts']);
            }
        }
        foreach ($nw['unvalued'] as $u) {
            if (in_array($u['type'], ['asset', 'property'], true)) {
                $add("value:{$u['type']}:{$u['id']}", 'missing_value', "Record a current value: {$u['label']}", null, ['type' => $u['type'], 'id' => $u['id'], 'label' => $u['label']],
                    ['type' => $u['type'] === 'asset' ? 'assets' : 'properties', 'id' => $u['id'], 'version' => null, 'scope_id' => null], ['detail' => 'Excluded from net worth until valued']);
            }
        }

        foreach ($items as &$i) {
            $i['urgency'] = $i['urgency_override'] ?? $i['urgency'];
            $i['category'] = self::category($i);
            unset($i['urgency_override']);
        }
        unset($i);
        if ($subjectType) {
            $items = array_values(array_filter($items, fn ($i) => $i['subject']['type'] === $subjectType && ($subjectId === null || $i['subject']['id'] === $subjectId)));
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

    /** Category => label, in display order. */
    public const CATEGORIES = ['tax' => 'Tax', 'property' => 'Property & assets', 'insurance' => 'Insurance', 'family' => 'Family & IDs', 'estate' => 'Estate & entities',
        'work' => 'Work & equity', 'accounts' => 'Accounts & data', 'tasks' => 'Tasks & decisions'];

    private const KIND_CATEGORY = [
        'tax_payment' => 'tax', 'tax_missing_input' => 'tax', 'donation_receipt' => 'tax', 'donation_details' => 'tax', 'deduction_review' => 'tax', 'classify_expense' => 'tax',
        'election_83b' => 'tax', 'rmd' => 'tax', 'property_tax' => 'property', 'missing_value' => 'property', 'registration_renewal' => 'property',
        'system_repair' => 'property', 'system_service' => 'property', 'system_warranty' => 'property', 'system_end_of_life' => 'property', 'system_info' => 'property',
        'policy_renewal' => 'insurance', 'missing_document' => 'insurance', 'insurance_gap' => 'insurance', 'id_renewal' => 'family', 'estate_review' => 'estate', 'filing' => 'estate',
        'grant_expiring' => 'work', 'vest_confirm' => 'work', 'stale_source' => 'accounts', 'task' => 'tasks',
        'points_expiring' => 'family', 'status_expiring' => 'family', 'redeemable_expiring' => 'family',
    ];

    private const DOMAIN_CATEGORY = ['tax' => 'tax', 'real_estate' => 'property', 'assets' => 'property', 'insurance' => 'insurance', 'household' => 'family', 'estate' => 'estate',
        'governance' => 'estate', 'compensation' => 'work', 'ledger' => 'accounts', 'portfolio' => 'accounts', 'debt' => 'accounts'];

    private static function category(array $i): string
    {
        if ($i['kind'] === 'review') {
            return self::DOMAIN_CATEGORY[$i['review']['domain'] ?? ''] ?? 'tasks';
        }

        return self::KIND_CATEGORY[$i['kind']] ?? 'tasks';
    }

    /** Hide an item for this member until a date; it comes back then if still unresolved. */
    public function snooze(string $key, string $until, ?string $note = null): array
    {
        if (! preg_match('/^[a-z0-9_]+:[A-Za-z0-9:]{26,60}$/', $key)) {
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
            ['id' => DB::table('action_snoozes')->where('workspace_id', $this->ctx->workspace->id)->where('membership_id', $this->ctx->membership->id)->where('item_key', $key)->value('id') ?? (string) Str::ulid(),
                'snoozed_until' => $date, 'note' => $note ? mb_substr($note, 0, 255) : null, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('action_item.snoozed', 'action_item', null, ['key' => $key, 'until' => $date]);

        return ['key' => $key, 'snoozed_until' => $date];
    }

    public function unsnooze(string $key): void
    {
        DB::table('action_snoozes')->where('workspace_id', $this->ctx->workspace->id)->where('membership_id', $this->ctx->membership->id)->where('item_key', $key)->delete();
    }
}
