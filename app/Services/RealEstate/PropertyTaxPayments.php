<?php

namespace App\Services\RealEstate;

use App\Services\BankOutflows;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Property tax payments seen in bank data (Monarch): a payment to the property's municipality settles the installment
 * (or consecutive installments) it covers, allowing for late interest. Alongside the municipal portal, this shows for
 * each quarter whether the collector has it as paid, whether the money left the bank, or whether a mortgage escrow pays it.
 */
final class PropertyTaxPayments
{
    private const STOP = ['twp', 'township', 'borough', 'boro', 'city', 'town', 'village', 'of', 'the', 'county', 'municipal', 'municipality', 'tax', 'taxes', 'collector'];

    /** Late payments include interest (NJ up to 8% to $1,500 then 18%, plus a possible 6% penalty). */
    private const MAX_OVERAGE = '0.15';

    public function __construct(private readonly AccessContext $ctx) {}

    /** Match the last $days of bank outflows to installments and mark unpaid ones paid. */
    public function sync(int $days = 400): array
    {
        $stats = ['tax_payments_matched' => 0, 'tax_installments_paid' => 0];
        if (! $this->ctx->canAny('real_estate') || ! $this->ctx->canAny('ledger')) {
            return $stats;
        }
        $props = $this->ctx->constrain(DB::table('properties'), 'real_estate', 'write')->whereNull('archived_at')->whereNotNull('municipality')->get()
            ->map(fn ($p) => ['row' => $p, 'tokens' => self::tokens((string) $p->municipality)])->filter(fn ($p) => $p['tokens'])->values();
        if ($props->isEmpty()) {
            return $stats;
        }
        $used = DB::table('property_tax_installments')->whereIn('property_id', $props->pluck('row.id'))->whereNotNull('bank_ref')->pluck('bank_ref')->flip();
        $cands = BankOutflows::list($this->ctx, now()->subDays($days)->toDateString(), fn (string $cat, string $merchant) => ! preg_match('/mortgage/i', $cat)
            && $props->contains(fn ($p) => self::names($merchant, $p['tokens'])));
        foreach ($cands as $t) {
            if (isset($used[$t['ref']])) {
                continue;
            }
            foreach ($props->filter(fn ($p) => self::names($t['merchant'], $p['tokens'])) as $p) {
                $run = $this->settles($p['row']->id, $t);
                if (! $run) {
                    continue;
                }
                foreach ($run as $row) {
                    DB::table('property_tax_installments')->where('id', $row->id)->update(['bank_paid_on' => $t['posted_on'], 'bank_amount' => $t['amount'],
                        'bank_payee' => mb_substr($t['merchant'], 0, 120), 'bank_ref' => $t['ref'], 'updated_at' => now()]);
                    if ($row->status !== 'paid') {
                        (new PropertyTaxService($this->ctx))->postPaid(DB::table('property_tax_installments')->find($row->id), $t['posted_on'], Dec::norm($row->amount), 'Paid from the bank account (matched transaction).');
                        $stats['tax_installments_paid']++;
                    }
                }
                $stats['tax_payments_matched']++;
                $used[$t['ref']] = true;
                Audit::log('property_tax.bank_matched', 'properties', $p['row']->id, ['installments' => count($run)], scopeId: $p['row']->scope_id);
                break;
            }
        }

        return $stats;
    }

    /** Per-installment status for a property: collector (portal), bank and escrow. */
    public function status(string $propertyId): array
    {
        $p = Str::isUlid($propertyId) ? $this->ctx->constrain(DB::table('properties'), 'real_estate')->where('id', $propertyId)->whereNull('archived_at')->first() : null;
        if (! $p) {
            throw ApiError::notFound();
        }
        $escrow = $this->ctx->canAny('debt') ? $this->ctx->constrain(DB::table('liabilities'), 'debt')->whereNull('archived_at')->where('status', 'active')
            ->where('collateral_type', 'property')->where('collateral_id', $p->id)->where('escrow_amount', '>', 0)->first(['id', 'name', 'lender', 'payee']) : null;
        $today = now()->toDateString();
        $rows = DB::table('property_tax_installments')->where('property_id', $p->id)->whereNull('archived_at')->orderByDesc('tax_year')->orderByDesc('quarter')->limit(16)->get()
            ->map(function ($r) use ($today, $escrow) {
                $paid = $r->status === 'paid' || $r->bank_paid_on;
                $grace = date('Y-m-d', strtotime($r->due_on.' +10 days'));
                $state = $paid ? 'paid' : ($r->status === 'waived' ? 'waived' : ($grace < $today ? 'overdue' : ($r->due_on <= date('Y-m-d', strtotime('+30 days')) ? 'due' : 'upcoming')));
                $interest = $r->bank_amount !== null && Dec::cmp(Dec::norm($r->bank_amount), Dec::norm($r->amount)) > 0
                    && DB::table('property_tax_installments')->where('bank_ref', $r->bank_ref)->count() === 1 ? Dec::round(Dec::sub(Dec::norm($r->bank_amount), Dec::norm($r->amount)), 2) : null;

                return ['id' => $r->id, 'tax_year' => (int) $r->tax_year, 'quarter' => (int) $r->quarter, 'due_on' => substr((string) $r->due_on, 0, 10), 'amount' => Dec::round(Dec::norm($r->amount), 2),
                    'status' => $r->status, 'state' => $state, 'paid_on' => $r->paid_on ? substr((string) $r->paid_on, 0, 10) : null, 'paid_amount' => $r->paid_amount !== null ? Dec::round(Dec::norm($r->paid_amount), 2) : null,
                    'portal' => $r->source === 'tax_portal' ? ($r->status === 'paid' ? 'paid' : ($state === 'overdue' ? 'past_due' : 'open')) : null,
                    'bank' => $r->bank_paid_on ? ['paid_on' => substr((string) $r->bank_paid_on, 0, 10), 'amount' => Dec::round(Dec::norm($r->bank_amount), 2), 'payee' => $r->bank_payee, 'interest' => $interest] : null,
                    'escrow' => $escrow && ! $r->bank_paid_on, 'edit_version' => (int) $r->edit_version];
            })->values()->all();

        return ['property_id' => $p->id, 'portal_linked' => (bool) $p->tax_portal_url, 'portal_synced_at' => $p->tax_portal_synced_at,
            'escrow' => $escrow ? ['debt_id' => $escrow->id, 'name' => $escrow->name, 'lender' => $escrow->payee ?: $escrow->lender] : null,
            'installments' => $rows];
    }

    /** The consecutive unsettled installments a payment covers: due within 75 days before to 45 days after it, amount within the late-interest allowance. */
    private function settles(string $propertyId, array $t): ?array
    {
        $open = DB::table('property_tax_installments')->where('property_id', $propertyId)->whereNull('archived_at')->whereNull('bank_ref')->whereIn('status', ['projected', 'billed', 'paid'])
            ->whereBetween('due_on', [date('Y-m-d', strtotime($t['posted_on'].' -75 days')), date('Y-m-d', strtotime($t['posted_on'].' +45 days'))])
            ->orderBy('due_on')->get()->values();
        $best = null;
        for ($s = 0; $s < $open->count(); $s++) {
            $sum = '0';
            for ($n = 0; $n < 4 && $s + $n < $open->count(); $n++) {
                $sum = Dec::add($sum, Dec::norm($open[$s + $n]->amount));
                $over = Dec::sub($t['amount'], $sum);
                if (Dec::cmp($over, '-1') < 0) {
                    break;
                }
                if (Dec::cmp($over, Dec::add(Dec::mul($sum, self::MAX_OVERAGE), '1')) <= 0 && (! $best || Dec::cmp(Dec::abs($over), $best[0]) < 0)) {
                    $best = [Dec::abs($over), $open->slice($s, $n + 1)->values()->all()];
                }
            }
        }

        return $best[1] ?? null;
    }

    private static function tokens(string $municipality): array
    {
        return array_values(array_diff(preg_split('/[^a-z0-9]+/', mb_strtolower($municipality), -1, PREG_SPLIT_NO_EMPTY), self::STOP));
    }

    private static function names(string $merchant, array $tokens): bool
    {
        $m = ' '.preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($merchant)).' ';

        return $tokens && collect($tokens)->every(fn ($w) => str_contains($m, " {$w} "));
    }
}
