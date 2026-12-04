<?php

namespace App\Services;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Insurance claims: save rules (the stage drives the status and is written to the claim's timeline; payments roll
 * up into the paid amount) and the claim worksheet — what was claimed, covered, depreciated and denied, the
 * deductible that applies, the expected payout, what has been paid and what the family is left to pay.
 */
final class ClaimService
{
    public const TYPES = ['insurance_claims', 'claim_payments'];

    /** Pipeline order; denied and withdrawn end a claim from any stage. */
    public const STAGES = [
        'reported' => 'Loss reported', 'opened' => 'Claim opened', 'inspection' => 'Adjuster inspection', 'contractor_assessment' => 'Contractor assessment',
        'submitted' => 'Estimates submitted', 'negotiation' => 'Review & negotiation', 'approved' => 'Approved', 'paid' => 'Claim paid',
        'repairs' => 'Repairs & depreciation', 'closed' => 'Claim closed', 'denied' => 'Denied', 'withdrawn' => 'Withdrawn',
    ];

    private const TERMINAL = ['closed', 'denied', 'withdrawn'];

    /** Which coverage line a breakdown category normally falls under, by line name. */
    private const CATEGORY_LINE = [
        'dwelling' => '/dwelling|coverage a\b/i', 'other_structures' => '/other structure|unattached|coverage b\b/i', 'personal_property' => '/personal property|contents|coverage c\b/i',
        'loss_of_use' => '/loss of use|additional living|fair rental|temporary living/i', 'mold' => '/fungi|mold/i', 'debris_removal' => '/debris/i', 'code_upgrade' => '/ordinance|code|compliance/i',
    ];

    public function __construct(private readonly AccessContext $ctx) {}

    public static function statusFor(string $stage): string
    {
        return match ($stage) {
            'paid' => 'paid', 'closed' => 'closed', 'denied' => 'denied', 'withdrawn' => 'withdrawn', default => 'open',
        };
    }

    public static function prepare(string $type, array $data, ?object $row): array
    {
        if ($type !== 'insurance_claims') {
            return $data;
        }
        $stage = $data['stage'] ?? ($row ? null : 'reported');
        if ($stage) {
            $data['stage'] = $stage;
            $data['status'] = self::statusFor($stage);
            if (in_array($stage, self::TERMINAL, true) && empty($data['closed_on']) && empty($row?->closed_on)) {
                $data['closed_on'] = now()->toDateString();
            }
        }

        return $data;
    }

    public static function afterSave(AccessContext $ctx, string $type, string $id, bool $created): void
    {
        if ($type === 'claim_payments') {
            $claimId = DB::table('claim_payments')->where('id', $id)->value('claim_id');
            $claimId && self::rollUpPaid($claimId);

            return;
        }
        $c = DB::table('insurance_claims')->find($id);
        if (! $c) {
            return;
        }
        $last = DB::table('claim_events')->where('claim_id', $c->id)->whereNull('archived_at')->where('stage', '!=', 'note')
            ->orderByDesc('created_at')->orderByDesc('id')->value('stage');
        if ($last === $c->stage) {
            return;
        }
        $on = match (true) {
            $created && $c->stage === 'reported' => $c->reported_on ?? $c->loss_date,
            in_array($c->stage, self::TERMINAL, true) && $c->closed_on => $c->closed_on,
            default => now()->toDateString(),
        };
        DB::table('claim_events')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $c->workspace_id, 'scope_id' => $c->scope_id, 'claim_id' => $c->id,
            'stage' => $c->stage, 'occurred_on' => substr((string) $on, 0, 10), 'title' => self::STAGES[$c->stage] ?? $c->stage, 'edit_version' => 1,
            'created_by' => $ctx->user->id, 'updated_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('insurance_claims.stage', 'insurance_claims', $c->id, ['stage' => $c->stage], scopeId: $c->scope_id);
    }

    /** Claim payments received (a public adjuster's fee is money out, not a payment). */
    private static function rollUpPaid(string $claimId): void
    {
        $paid = '0';
        foreach (DB::table('claim_payments')->where('claim_id', $claimId)->whereNull('archived_at')->where('kind', '!=', 'public_adjuster_fee')->pluck('amount') as $a) {
            $paid = Dec::add($paid, (string) $a);
        }
        DB::table('insurance_claims')->where('id', $claimId)->update(['paid_amount' => $paid, 'updated_at' => now()]);
    }

    /** The claim with its policy, timeline, quotes, breakdown, payments and the payout math. */
    public function worksheet(string $id): array
    {
        $rs = new ResourceService($this->ctx);
        $claim = $rs->find('insurance_claims', $id);
        $c = $rs->present(Registry::get('insurance_claims'), $claim);
        $children = function (string $type) use ($rs, $id) {
            $def = Registry::get($type);

            [$col, $dir] = $def['order'] ?? ['created_at', 'asc'];

            return $rs->query($def)->where('claim_id', $id)->orderBy($col, $dir)->orderBy('created_at', $dir)->get()->map(fn ($r) => $rs->present($def, $r))->values()->all();
        };
        $events = $children('claim_events');
        $quotes = $children('claim_quotes');
        $items = $children('claim_items');
        $payments = $children('claim_payments');

        $policy = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance')->where('id', $claim->policy_id)->first(['id', 'name', 'carrier', 'kind', 'deductible', 'term_start', 'term_end', 'status']);
        $lines = $policy ? DB::table('policy_coverages')->where('policy_id', $policy->id)->whereNull('archived_at')->get(['id', 'coverage', 'line_kind', 'limit_amount', 'deductible', 'subject_type', 'subject_id']) : collect();
        $subject = null;
        if ($claim->property_id && $this->ctx->canAny('real_estate')) {
            $subject = ($p = $this->ctx->constrain(DB::table('properties'), 'real_estate')->where('id', $claim->property_id)->first(['id', 'name'])) ? ['type' => 'property', 'id' => $p->id, 'name' => $p->name] : null;
        } elseif ($claim->asset_id && $this->ctx->canAny('assets')) {
            $subject = ($a = $this->ctx->constrain(DB::table('assets'), 'assets')->where('id', $claim->asset_id)->first(['id', 'name'])) ? ['type' => 'asset', 'id' => $a->id, 'name' => $a->name] : null;
        }

        $deductibles = $lines->filter(fn ($l) => $l->deductible !== null && ($l->line_kind === 'deductible' || preg_match('/deductible/i', (string) $l->coverage)))
            ->map(fn ($l) => ['coverage_id' => $l->id, 'label' => $l->coverage, 'amount' => Dec::norm($l->deductible)])->values()->all();
        $suggested = $this->suggestDeductible($claim, $deductibles, $policy);
        $deductible = $claim->deductible !== null ? Dec::norm($claim->deductible) : ($suggested['amount'] ?? '0');

        // Coverage line per item: the one chosen, else the line its category normally falls under on this policy.
        $coverage = $lines->where('line_kind', 'coverage');
        $lineFor = function (array $i) use ($coverage, $claim) {
            if ($i['coverage_id']) {
                return [$coverage->firstWhere('id', $i['coverage_id']), false];
            }
            $re = self::CATEGORY_LINE[$i['category']] ?? null;
            if (! $re) {
                return [null, false];
            }
            $match = $coverage->filter(fn ($l) => preg_match($re, (string) $l->coverage) && ! preg_match('/liabil|replacement cost/i', (string) $l->coverage));
            $own = $match->filter(fn ($l) => ! $l->subject_id || $l->subject_id === ($claim->property_id ?? $claim->asset_id));

            return [($own->isNotEmpty() ? $own : $match)->first(), true];
        };

        $t = ['claimed' => '0', 'covered' => '0', 'not_covered' => '0', 'pending' => '0', 'withdrawn' => '0', 'depreciation' => '0'];
        $byLine = [];
        foreach ($items as &$i) {
            $claimed = Dec::norm($i['claimed_amount'] ?? 0);
            $decision = $i['decision'] ?? 'pending';
            $approved = match ($decision) {
                'covered' => $i['approved_amount'] !== null ? Dec::norm($i['approved_amount']) : $claimed,
                'partial' => Dec::norm($i['approved_amount'] ?? 0),
                default => '0',
            };
            if ($decision === 'withdrawn') {
                $t['withdrawn'] = Dec::add($t['withdrawn'], $claimed);
            } else {
                $t['claimed'] = Dec::add($t['claimed'], $claimed);
            }
            match ($decision) {
                'pending' => $t['pending'] = Dec::add($t['pending'], $claimed),
                'not_covered' => $t['not_covered'] = Dec::add($t['not_covered'], $claimed),
                'partial' => $t['not_covered'] = Dec::add($t['not_covered'], Dec::sub($claimed, $approved)),
                default => null,
            };
            $t['covered'] = Dec::add($t['covered'], $approved);
            if (in_array($decision, ['covered', 'partial'], true) && $i['depreciation'] !== null) {
                $t['depreciation'] = Dec::add($t['depreciation'], Dec::norm($i['depreciation']));
            }
            [$line, $guessed] = $lineFor($i);
            $i['line'] = $line ? ['id' => $line->id, 'coverage' => $line->coverage, 'limit' => $line->limit_amount !== null ? Dec::norm($line->limit_amount) : null, 'suggested' => $guessed] : null;
            $i['approved_effective'] = $approved;
            if ($line) {
                $byLine[$line->id] ??= ['coverage' => $line->coverage, 'limit' => $line->limit_amount !== null ? Dec::norm($line->limit_amount) : null, 'claimed' => '0', 'covered' => '0'];
                if ($decision !== 'withdrawn') {
                    $byLine[$line->id]['claimed'] = Dec::add($byLine[$line->id]['claimed'], $claimed);
                }
                $byLine[$line->id]['covered'] = Dec::add($byLine[$line->id]['covered'], $approved);
            }
        }
        unset($i);

        $warnings = [];
        $capped = $t['covered'];
        foreach ($byLine as $l) {
            if ($l['limit'] !== null && Dec::cmp($l['covered'], $l['limit']) > 0) {
                $capped = Dec::sub($capped, Dec::sub($l['covered'], $l['limit']));
                $warnings[] = ['level' => 'warning', 'text' => "{$l['coverage']} pays at most $".number_format((float) $l['limit']).'; the covered amount above it is not payable.'];
            }
        }
        $max0 = fn (string $v) => Dec::cmp($v, '0') < 0 ? '0' : $v;
        $quoted = '0';
        foreach ($quotes as $q) {
            if (! in_array($q['status'], ['declined', 'superseded', 'requested'], true) && $q['total'] !== null) {
                $quoted = Dec::add($quoted, Dec::norm($q['total']));
            }
        }
        // Without a breakdown yet, the quotes (or the estimate) stand in for what is being claimed.
        $basis = $items ? 'breakdown' : (Dec::cmp($quoted, '0') > 0 ? 'quotes' : 'estimate');
        $lossAmount = match ($basis) {
            'breakdown' => $t['claimed'], 'quotes' => $quoted, default => Dec::norm($claim->estimated_loss ?? 0)
        };
        $expected = $max0(Dec::sub($capped, $deductible));
        $acvNow = $max0(Dec::sub(Dec::sub($capped, $t['depreciation']), $deductible));
        $potential = $basis === 'breakdown' ? $max0(Dec::sub(Dec::add($capped, $t['pending']), $deductible)) : $max0(Dec::sub($lossAmount, $deductible));

        $paid = '0';
        $feePaid = '0';
        foreach ($payments as $p) {
            if ($p['kind'] === 'public_adjuster_fee') {
                $feePaid = Dec::add($feePaid, Dec::norm($p['amount']));
            } else {
                $paid = Dec::add($paid, Dec::norm($p['amount']));
            }
        }
        $pct = $claim->public_adjuster_fee_pct !== null ? Dec::norm($claim->public_adjuster_fee_pct) : null;
        $payoutBasis = Dec::cmp($expected, '0') > 0 ? $expected : $potential;
        $fee = $pct !== null ? Dec::round(Dec::div(Dec::mul(Dec::cmp($paid, $payoutBasis) > 0 ? $paid : $payoutBasis, $pct), '100')) : $feePaid;
        $recovery = Dec::sub($payoutBasis, $fee);
        $outOfPocket = $max0(Dec::sub($lossAmount, $recovery));

        if (Dec::cmp($lossAmount, '0') > 0 && Dec::cmp($lossAmount, $deductible) <= 0) {
            $warnings[] = ['level' => 'warning', 'text' => 'The loss is at or below the deductible, so the claim would pay nothing; it can still count against the claims history.'];
        }
        if (Dec::cmp($t['pending'], '0') > 0) {
            $warnings[] = ['level' => 'info', 'text' => '$'.number_format((float) $t['pending'], 2).' of the breakdown is still awaiting the insurer’s decision.'];
        }
        if (! $claim->claim_number && ! in_array($claim->stage, ['reported', 'withdrawn'], true)) {
            $warnings[] = ['level' => 'info', 'text' => 'Add the carrier’s claim number once it is assigned.'];
        }
        if ($policy && $claim->loss_date && (($policy->term_start && $claim->loss_date < $policy->term_start) || ($policy->term_end && $claim->loss_date > $policy->term_end))) {
            $warnings[] = ['level' => 'warning', 'text' => 'The date of loss is outside the policy term on file.'];
        }
        if (Dec::cmp($t['depreciation'], '0') > 0 && ! in_array($claim->stage, ['repairs', 'closed'], true)) {
            $warnings[] = ['level' => 'info', 'text' => 'Recoverable depreciation of $'.number_format((float) $t['depreciation'], 2).' is usually released after the repairs are finished and invoiced.'];
        }
        if ($suggested['note'] ?? null) {
            $warnings[] = ['level' => 'info', 'text' => $suggested['note']];
        }

        $reached = [];
        foreach ($events as $e) {
            if (isset(self::STAGES[$e['stage']])) {
                $reached[$e['stage']] = isset($reached[$e['stage']]) ? min($reached[$e['stage']], $e['occurred_on']) : $e['occurred_on'];
            }
        }

        return [
            'claim' => $c, 'policy' => $policy ? (array) $policy : null, 'subject' => $subject,
            'stages' => array_map(fn ($k) => ['id' => $k, 'label' => self::STAGES[$k], 'reached_on' => $reached[$k] ?? null], array_keys(self::STAGES)),
            'events' => $events, 'quotes' => $quotes, 'items' => $items, 'payments' => $payments, 'coverage_lines' => array_values($byLine),
            'deductibles' => $deductibles, 'deductible' => ['amount' => $deductible, 'source' => $claim->deductible !== null ? 'claim' : ($suggested['source'] ?? 'none'), 'label' => $claim->deductible !== null ? null : ($suggested['label'] ?? null)],
            'totals' => [
                'basis' => $basis, 'loss' => $lossAmount, 'quoted' => $quoted, 'claimed' => $t['claimed'], 'covered' => $t['covered'], 'covered_after_limits' => $capped,
                'not_covered' => $t['not_covered'], 'pending' => $t['pending'], 'withdrawn' => $t['withdrawn'], 'depreciation' => $t['depreciation'], 'deductible' => $deductible,
                'expected_payout' => $expected, 'payable_now' => $acvNow, 'potential_payout' => $potential, 'paid' => $paid, 'outstanding' => $max0(Dec::sub($payoutBasis, $paid)),
                'public_adjuster_fee' => $fee, 'public_adjuster_fee_estimated' => $pct !== null && Dec::isZero($feePaid), 'net_recovery' => $recovery, 'out_of_pocket' => $outOfPocket,
            ],
            'warnings' => $warnings,
            'note' => 'A worksheet from what is recorded on the claim, not the carrier’s settlement. Payout = covered amount (capped at each coverage limit) less the deductible; recoverable depreciation is paid after repairs.',
        ];
    }

    /** The policy deductible that likely applies to this cause of loss. */
    private function suggestDeductible(object $claim, array $deductibles, ?object $policy): array
    {
        $find = fn (string $re) => collect($deductibles)->first(fn ($d) => preg_match($re, $d['label']));
        $hurricane = $find('/hurricane|named storm|windstorm/i');
        $aop = $find('/all other|aop|all peril|other peril/i');
        $wind = $find('/wind|hail/i');
        $pick = match (true) {
            in_array($claim->deductible_basis, ['hurricane', 'named_storm'], true) => $hurricane,
            $claim->deductible_basis === 'wind_hail' => $wind ?? $hurricane,
            $claim->deductible_basis === 'all_other_perils' => $aop,
            in_array($claim->cause, ['wind', 'storm', 'hail'], true) => $wind && $wind !== $hurricane ? $wind : $aop,
            default => $aop,
        } ?? $aop ?? ($deductibles[0] ?? null);
        $note = $hurricane && $pick !== $hurricane && in_array($claim->cause, ['wind', 'storm', 'hail'], true)
            ? "{$hurricane['label']} of $".number_format((float) $hurricane['amount']).' applies instead if the carrier treats the storm as a hurricane or named storm (a nor’easter normally isn’t).' : null;
        if ($pick) {
            return ['amount' => $pick['amount'], 'source' => 'policy', 'label' => $pick['label'], 'note' => $note];
        }
        if ($policy?->deductible !== null) {
            return ['amount' => Dec::norm($policy->deductible), 'source' => 'policy', 'label' => 'Policy deductible', 'note' => $note];
        }

        return ['amount' => null, 'source' => 'none', 'label' => null, 'note' => null];
    }
}
