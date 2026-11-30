<?php

namespace App\Services\RealEstate;

use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Property tax history (assessment + levy per year), NJ quarterly installments, and the deed reference from the tax list.
 * Paying an installment posts a property_tax expense, which is what the tax engine reads (Schedule A/E, NJ deduction).
 */
final class PropertyTaxService
{
    /** NJ statutory due dates (N.J.S.A. 54:4-66): Feb 1, May 1, Aug 1, Nov 1. */
    public const NJ_DUE = [1 => '02-01', 2 => '05-01', 3 => '08-01', 4 => '11-01'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** Store what the MOD-IV tax list says. Manual or bill-sourced years are never overwritten. */
    public function recordFromParcel(object $property, array $parcel): array
    {
        $listYear = (int) now()->format('Y');
        $out = ['years' => [], 'installments' => 0, 'instruments' => 0];
        $this->upsertYear($property, $listYear, [
            'assessed_land' => $parcel['assessed_land'] ?? null, 'assessed_improvement' => $parcel['assessed_improvement'] ?? null,
            'assessed_total' => $parcel['assessed_total'] ?? null, 'property_class' => $parcel['property_class'] ?? null,
        ]) && $out['years'][] = $listYear;
        if (! empty($parcel['last_year_tax']) && Dec::cmp(Dec::norm($parcel['last_year_tax']), '0') > 0) {
            $this->upsertYear($property, $listYear - 1, ['tax_amount' => Dec::norm($parcel['last_year_tax'])]) && $out['years'][] = $listYear - 1;
            $out['installments'] = $this->projectInstallments($property, $listYear, Dec::norm($parcel['last_year_tax']));
        }
        if (! empty($parcel['deed_book']) && ! empty($parcel['deed_page'])) {
            $exists = DB::table('recorded_instruments')->where('property_id', $property->id)->where('book', $parcel['deed_book'])->where('page', $parcel['deed_page'])->whereNull('archived_at')->exists();
            if (! $exists) {
                DB::table('recorded_instruments')->insert([
                    'id' => (string) Str::ulid(), 'workspace_id' => $property->workspace_id, 'scope_id' => $property->scope_id, 'property_id' => $property->id,
                    'kind' => 'deed', 'recorded_on' => $parcel['deed_date'] ?? null, 'book' => mb_substr((string) $parcel['deed_book'], 0, 16), 'page' => mb_substr((string) $parcel['deed_page'], 0, 16),
                    'consideration' => $parcel['sale_price'] ?? null, 'county' => $parcel['county'] ?? null, 'source' => 'mod_iv',
                    'notes' => 'From the municipal tax list (deed date shown; the recording date may differ). Attach the recorded copy from the county clerk.',
                    'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
                ]);
                $out['instruments'] = 1;
            }
        }

        return $out;
    }

    /**
     * Projected installments for a year from the prior year's levy (NJ preliminary bills are half the prior year,
     * so quarters start at prior/4). Existing billed or paid installments are left alone.
     */
    public function projectInstallments(object $property, int $year, string $priorYearTax): int
    {
        $quarter = Dec::round(Dec::div($priorYearTax, '4', 6), 2);
        $created = 0;
        foreach (self::NJ_DUE as $q => $md) {
            $amount = $q === 4 ? Dec::sub($priorYearTax, Dec::mul($quarter, '3')) : $quarter;
            $row = DB::table('property_tax_installments')->where('property_id', $property->id)->where('tax_year', $year)->where('quarter', $q)->first();
            if ($row) {
                if ($row->status === 'projected' && $row->source === 'estimate') {
                    DB::table('property_tax_installments')->where('id', $row->id)->update(['amount' => $amount, 'updated_at' => now()]);
                }

                continue;
            }
            DB::table('property_tax_installments')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $property->workspace_id, 'scope_id' => $property->scope_id, 'property_id' => $property->id,
                'tax_year' => $year, 'quarter' => $q, 'due_on' => "{$year}-{$md}", 'amount' => $amount, 'status' => 'projected', 'source' => 'estimate',
                'notes' => 'Estimated from the prior year levy; replace with the amount on your tax bill.',
                'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
            ]);
            $created++;
        }

        return $created;
    }

    /** Record a payment and post it as a property_tax expense so returns and Schedule E pick it up. */
    public function pay(string $installmentId, string $paidOn, string $amount): array
    {
        $row = Str::isUlid($installmentId) ? $this->ctx->constrain(DB::table('property_tax_installments'), 'real_estate', 'write')->where('id', $installmentId)->whereNull('archived_at')->first() : null;
        if (! $row) {
            throw ApiError::notFound();
        }
        if ($row->status === 'paid') {
            throw ApiError::conflict('This installment is already recorded as paid.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn) || ! strtotime($paidOn) || $paidOn > now()->addDay()->toDateString()) {
            throw new ApiError('validation_failed', 'Paid date must be a real date, not in the future.', 422);
        }
        $amount = Dec::tryNorm($amount);
        if ($amount === null || Dec::cmp($amount, '0') <= 0) {
            throw new ApiError('validation_failed', 'Enter the amount paid.', 422);
        }

        return DB::transaction(function () use ($row, $paidOn, $amount) {
            $expenseId = (string) Str::ulid();
            DB::table('property_expenses')->insert([
                'id' => $expenseId, 'workspace_id' => $row->workspace_id, 'scope_id' => $row->scope_id, 'property_id' => $row->property_id,
                'incurred_on' => $paidOn, 'category' => 'property_tax', 'amount' => $amount, 'treatment' => 'expense',
                'notes' => "Property tax {$row->tax_year} Q{$row->quarter}", 'source' => 'tax_installment',
                'created_by' => $this->ctx->user->id, 'updated_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
            ]);
            $n = DB::table('property_tax_installments')->where('id', $row->id)->where('edit_version', $row->edit_version)->update([
                'status' => 'paid', 'paid_on' => $paidOn, 'paid_amount' => $amount, 'expense_id' => $expenseId,
                'edit_version' => $row->edit_version + 1, 'updated_by' => $this->ctx->user->id, 'updated_at' => now(),
            ]);
            if ($n !== 1) {
                throw ApiError::conflict('This installment changed. Reload and try again.');
            }
            $this->refreshYearTotal($row->property_id, (int) $row->tax_year);
            Audit::log('property_tax.paid', 'property_tax_installments', $row->id, ['amount' => $amount, 'expense_id' => $expenseId], scopeId: $row->scope_id);

            return ['installment_id' => $row->id, 'expense_id' => $expenseId, 'status' => 'paid'];
        });
    }

    /**
     * Pull the property's municipal tax account and file it: bills become installments, quarters the collector shows
     * as paid become paid installments with a property_tax expense dated when the payment posted (cash basis).
     */
    public function syncPortal(object $property, ?EdmundsWippClient $client = null): array
    {
        if (! $property->tax_portal_url) {
            throw ApiError::unsupported('Add the tax portal link to this property first.');
        }
        $ref = EdmundsWippClient::parse($property->tax_portal_url);
        try {
            $data = ($client ?? new EdmundsWippClient)->fetch($ref['wipp_id'], $ref['account'], (now()->year - 2).'-01-01');
        } catch (ApiError $e) {
            DB::table('properties')->where('id', $property->id)->update(['tax_portal_status' => 'error', 'tax_portal_error' => mb_substr($e->getMessage(), 0, 255), 'updated_at' => now()]);
            throw $e;
        }

        return DB::transaction(function () use ($property, $data) {
            $stats = $this->recordPortal($property, $data);
            $stats += (new PropertyTaxPayments($this->ctx))->sync();
            DB::table('properties')->where('id', $property->id)->update(['tax_portal_synced_at' => now(), 'tax_portal_status' => 'ok', 'tax_portal_error' => null, 'updated_at' => now()]);
            Audit::log('property_tax.portal_synced', 'properties', $property->id, array_diff_key($stats, ['overdue' => 1]), scopeId: $property->scope_id);

            return $stats;
        });
    }

    private function recordPortal(object $property, array $data): array
    {
        $stats = ['installments' => 0, 'newly_paid' => 0, 'payment_dates_matched' => 0, 'interest_paid' => '0', 'overdue' => []];
        $bills = $data['bills'];
        usort($bills, fn ($a, $b) => [$a['year'], $a['quarter']] <=> [$b['year'], $b['quarter']]);
        foreach ($bills as &$b) {
            $b['due_on'] ??= "{$b['year']}-".self::NJ_DUE[$b['quarter']];
        }
        unset($b);
        $paidOn = self::matchPayments($bills, $data['payments']);
        foreach ($bills as $b) {
            $key = "{$b['year']}-{$b['quarter']}";
            $paid = Dec::cmp($b['balance'], '0') <= 0;
            $row = DB::table('property_tax_installments')->where('property_id', $property->id)->where('tax_year', $b['year'])->where('quarter', $b['quarter'])->first();
            $note = 'From the municipal tax portal.';
            if (! $paid && $row?->status === 'paid') {
                $note = 'Recorded as paid here; the municipal tax portal does not show the payment yet.';
            } elseif (! $paid && $b['due_on'] < now()->toDateString()) {
                $note = 'Past due on the municipal tax portal'.(Dec::cmp($b['interest_due'], '0') > 0 ? ' with '.Dec::round($b['interest_due'], 2).' interest accrued' : '').'.';
                $stats['overdue'][] = ['year' => $b['year'], 'quarter' => $b['quarter'], 'due_on' => $b['due_on'], 'balance' => Dec::round($b['balance'], 2), 'interest' => Dec::round($b['interest_due'], 2)];
            }
            $vals = ['amount' => $b['amount'], 'due_on' => $b['due_on'], 'source' => 'tax_portal', 'notes' => $note, 'updated_at' => now()];
            if (! $row) {
                $id = (string) Str::ulid();
                DB::table('property_tax_installments')->insert($vals + ['id' => $id, 'workspace_id' => $property->workspace_id, 'scope_id' => $property->scope_id,
                    'property_id' => $property->id, 'tax_year' => $b['year'], 'quarter' => $b['quarter'], 'status' => 'billed', 'created_by' => $this->ctx->user->id,
                    'created_at' => now(), 'edit_version' => 1]);
                $row = DB::table('property_tax_installments')->find($id);
            } elseif ($row->status !== 'paid') {
                DB::table('property_tax_installments')->where('id', $row->id)->update($vals + ['status' => 'billed', 'edit_version' => $row->edit_version + 1]);
            } elseif ($row->source !== 'tax_portal' || $row->notes !== $note || Dec::cmp($row->amount, $b['amount']) !== 0) {
                // A payment recorded by hand stays as entered; only the billed amount is corrected.
                DB::table('property_tax_installments')->where('id', $row->id)->update($vals + ['edit_version' => $row->edit_version + 1]);
            }
            $stats['installments']++;
            if ($paid && $row->status !== 'paid') {
                $when = $paidOn[$key]['date'] ?? null;
                $stats['payment_dates_matched'] += $when ? 1 : 0;
                $this->postPaid($row, $when ?? $b['due_on'], $b['amount'], $when ? null : 'Payment date is older than the portal history; the due date is used.');
                $stats['newly_paid']++;
                if (isset($paidOn[$key]['interest'])) {
                    $stats['interest_paid'] = Dec::add($stats['interest_paid'], $paidOn[$key]['interest']);
                }
            }
        }
        foreach (array_unique(array_column($bills, 'year')) as $y) {
            $this->refreshYearTotal($property->id, (int) $y);
        }
        $i = $data['info'];
        $this->upsertYear($property, (int) now()->format('Y'), ['assessed_land' => $i['land'], 'assessed_improvement' => $i['improvement'], 'assessed_total' => $i['total'],
            'property_class' => $i['property_class']], 'tax_bill');
        $full = collect($bills)->groupBy('year')->filter(fn ($g) => $g->count() === 4)->sortKeys()->last();
        DB::table('properties')->where('id', $property->id)->update(array_filter([
            'assessed_land' => $i['land'], 'assessed_improvement' => $i['improvement'], 'assessed_total' => $i['total'],
            'annual_property_tax' => $full ? Dec::add(...$full->pluck('amount')->all()) : null,
        ], fn ($v) => $v !== null) + ['updated_at' => now()]);
        $stats['interest_paid'] = Dec::round($stats['interest_paid'], 2);

        return $stats;
    }

    /**
     * Payments carry no quarter. A payment settles a consecutive run of quarters the portal shows as paid; the run whose
     * overage best matches the interest a late payment would accrue wins. Returns "year-quarter" => [date, interest?].
     */
    public static function matchPayments(array $bills, array $payments): array
    {
        $paid = array_values(array_filter($bills, fn ($b) => Dec::cmp($b['balance'], '0') <= 0));
        usort($payments, fn ($a, $b) => strcmp($a['date'], $b['date']));
        $out = [];
        foreach ($payments as $p) {
            $amt = (float) $p['amount'];
            $open = array_values(array_filter($paid, fn ($b) => ! isset($out["{$b['year']}-{$b['quarter']}"]) && $b['due_on'] <= date('Y-m-d', strtotime($p['date'].' +45 days'))
                && $b['due_on'] >= date('Y-m-d', strtotime($p['date'].' -400 days'))));
            $best = null;
            for ($s = 0; $s < count($open); $s++) {
                $sum = 0.0;
                $expected = 0.0;
                for ($n = 0; $n < 4 && $s + $n < count($open); $n++) {
                    $b = $open[$s + $n];
                    $sum += (float) $b['amount'];
                    $late = (strtotime($p['date']) - strtotime($b['due_on'])) / 86400;
                    // NJ: interest runs from the due date once the 10-day grace is missed (8% shown as a floor estimate).
                    $expected += $late > 10 ? (float) $b['amount'] * 0.08 * $late / 365 : 0.0;
                    if ($sum > $amt + 0.01) {
                        break;
                    }
                    if ($amt <= $sum * 1.25 + 1) {
                        $miss = abs(($amt - $sum) - $expected);
                        if (! $best || $miss < $best[2]) {
                            $best = [$s, $n + 1, $miss, $amt - $sum];
                        }
                    }
                }
            }
            if ($best) {
                for ($k = 0; $k < $best[1]; $k++) {
                    $b = $open[$best[0] + $k];
                    $out["{$b['year']}-{$b['quarter']}"] = ['date' => $p['date']] + ($k === $best[1] - 1 && $best[3] > 0.005 ? ['interest' => number_format($best[3], 2, '.', '')] : []);
                }
            }
        }

        return $out;
    }

    /** Mark an installment paid and post its property_tax expense, reusing a matching expense already on file. */
    public function postPaid(object $row, string $paidOn, string $amount, ?string $note): void
    {
        $existing = DB::table('property_expenses')->where('property_id', $row->property_id)->where('category', 'property_tax')->whereNull('archived_at')
            ->whereBetween('incurred_on', [date('Y-m-d', strtotime($paidOn.' -45 days')), date('Y-m-d', strtotime($paidOn.' +45 days'))])
            ->whereRaw('ABS(amount - ?) < 0.01', [$amount])->whereNotIn('id', DB::table('property_tax_installments')->whereNotNull('expense_id')->select('expense_id'))->value('id');
        $expenseId = $existing ?? (string) Str::ulid();
        if (! $existing) {
            DB::table('property_expenses')->insert([
                'id' => $expenseId, 'workspace_id' => $row->workspace_id, 'scope_id' => $row->scope_id, 'property_id' => $row->property_id,
                'incurred_on' => $paidOn, 'category' => 'property_tax', 'amount' => $amount, 'treatment' => 'expense',
                'notes' => "Property tax {$row->tax_year} Q{$row->quarter}".($note ? ". {$note}" : ''), 'source' => 'tax_portal',
                'created_by' => $this->ctx->user->id, 'updated_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
            ]);
        }
        DB::table('property_tax_installments')->where('id', $row->id)->update(['status' => 'paid', 'paid_on' => $paidOn, 'paid_amount' => $amount, 'expense_id' => $expenseId,
            'edit_version' => $row->edit_version + 1, 'updated_at' => now()]);
    }

    /** Year levy = sum of billed/paid installments once all four are known. */
    private function refreshYearTotal(string $propertyId, int $year): void
    {
        $rows = DB::table('property_tax_installments')->where('property_id', $propertyId)->where('tax_year', $year)->whereNull('archived_at')->get();
        if ($rows->count() === 4 && $rows->every(fn ($r) => in_array($r->status, ['billed', 'paid'], true))) {
            $p = DB::table('properties')->find($propertyId);
            $this->upsertYear($p, $year, ['tax_amount' => Dec::add(...$rows->map(fn ($r) => Dec::norm($r->status === 'paid' ? $r->paid_amount : $r->amount))->all())], 'tax_bill');
        }
    }

    private function upsertYear(object $property, int $year, array $values, string $source = 'mod_iv'): bool
    {
        $values = array_filter($values, fn ($v) => $v !== null && $v !== '');
        if (! $values) {
            return false;
        }
        $row = DB::table('property_tax_years')->where('property_id', $property->id)->where('tax_year', $year)->first();
        if ($row) {
            // Manual entries win; MOD-IV only fills blanks on bill-sourced years.
            if ($row->source === 'manual' || ($row->source === 'tax_bill' && $source === 'mod_iv')) {
                $values = array_filter($values, fn ($v, $k) => $row->{$k} === null, ARRAY_FILTER_USE_BOTH);
            }
            if (! $values) {
                return false;
            }
            DB::table('property_tax_years')->where('id', $row->id)->update($values + ['source' => $row->source === 'manual' ? 'manual' : $source, 'as_of' => now()->toDateString(),
                'edit_version' => $row->edit_version + 1, 'updated_at' => now()]);

            return true;
        }
        DB::table('property_tax_years')->insert($values + [
            'id' => (string) Str::ulid(), 'workspace_id' => $property->workspace_id, 'scope_id' => $property->scope_id, 'property_id' => $property->id,
            'tax_year' => $year, 'source' => $source, 'as_of' => now()->toDateString(),
            'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
        ]);

        return true;
    }
}
