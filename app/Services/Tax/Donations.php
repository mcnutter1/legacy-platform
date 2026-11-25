<?php

namespace App\Services\Tax;

use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Non-cash gifts (clothing, household goods, furniture, ...) valued item by item at fair market value — what the item would sell
 * for in a thrift store (Pub. 561) — so a Goodwill drop-off without a priced receipt still has a supportable deduction.
 * The total feeds Schedule A line 12 (gifts other than by cash) and is flagged against the Form 8283 and substantiation rules.
 */
final class Donations
{
    public const CONDITIONS = ['poor' => 'Worn or damaged', 'good' => 'Good', 'very_good' => 'Very good', 'like_new' => 'Like new / with tags'];

    /**
     * Typical thrift-store prices per item in good used condition, [low, high] in dollars. Planning estimates in the range charity
     * valuation guides publish; "Good" uses the low end, "Very good" the midpoint, "Like new" the high end. Always editable.
     */
    public const GUIDE = [
        "Men's clothing" => ['Shirt' => [3, 12], 'Sweater' => [4, 15], 'Pants / slacks' => [4, 15], 'Jeans' => [5, 20], 'Suit' => [15, 60], 'Sport coat / blazer' => [10, 40],
            'Coat / jacket' => [10, 50], 'Shorts' => [3, 10], 'Tie' => [1, 6], 'Pajamas / sleepwear' => [2, 8]],
        "Women's clothing" => ['Blouse / top' => [3, 12], 'Sweater' => [4, 15], 'Dress' => [5, 30], 'Skirt' => [3, 15], 'Pants / slacks' => [4, 15], 'Jeans' => [5, 20],
            'Suit' => [10, 50], 'Coat / jacket' => [10, 50], 'Evening gown' => [15, 75], 'Handbag / purse' => [3, 25]],
        "Children's clothing" => ['Shirt / top' => [2, 6], 'Pants / jeans' => [2, 8], 'Dress' => [3, 10], 'Coat / jacket' => [5, 20], 'Sleeper / onesie' => [1, 5], 'Snowsuit' => [5, 20]],
        'Shoes & accessories' => ["Men's shoes" => [5, 25], "Women's shoes" => [4, 25], "Children's shoes" => [2, 10], 'Boots' => [8, 35], 'Belt' => [2, 8], 'Hat / scarf / gloves' => [1, 8]],
        'Linens' => ['Bedspread / comforter' => [5, 25], 'Blanket' => [3, 15], 'Sheet set' => [3, 12], 'Pillow' => [2, 8], 'Towel' => [1, 5], 'Curtains (pair)' => [3, 15], 'Tablecloth' => [3, 10]],
        'Kitchen & household' => ['Dishes (set)' => [10, 40], 'Glassware (each)' => [1, 3], 'Pots & pans (set)' => [10, 40], 'Small kitchen appliance' => [5, 30],
            'Lamp' => [5, 30], 'Picture / wall art' => [5, 40], 'Mirror' => [5, 30], 'Rug (area)' => [10, 75], 'Vacuum cleaner' => [15, 60], 'Decor item' => [2, 15]],
        'Furniture' => ['Sofa' => [35, 200], 'Loveseat' => [25, 125], 'Chair (upholstered)' => [15, 75], 'Kitchen / dining chair' => [5, 25], 'Dining table' => [25, 150],
            'Coffee / end table' => [10, 50], 'Dresser' => [20, 100], 'Bed frame' => [25, 100], 'Mattress (full/queen)' => [30, 150], 'Bookcase' => [10, 50], 'Desk' => [20, 100]],
        'Electronics' => ['Television (flat screen)' => [50, 200], 'Computer / laptop' => [50, 300], 'Monitor' => [15, 60], 'Printer' => [10, 40], 'Stereo / speaker' => [10, 60],
            'Video game console' => [25, 120], 'Phone / tablet' => [20, 120]],
        'Appliances' => ['Washer' => [50, 200], 'Dryer' => [50, 175], 'Refrigerator' => [75, 300], 'Microwave' => [10, 40], 'Air conditioner (window)' => [25, 90]],
        'Books, media & toys' => ['Hardcover book' => [1, 4], 'Paperback book' => [0.5, 2], "Children's book" => [0.5, 2], 'DVD / CD / game' => [1, 5], 'Board game / puzzle' => [2, 8],
            'Toy' => [1, 10], 'Stuffed animal' => [1, 4], 'Bicycle' => [15, 80]],
        'Sports & outdoor' => ['Golf clubs (set)' => [25, 150], 'Exercise equipment' => [15, 100], 'Skis / snowboard' => [20, 100], 'Camping gear' => [5, 40], 'Tools (each)' => [2, 20]],
    ];

    public function __construct(private readonly AccessContext $ctx) {}

    public static function guidePrice(string $category, string $item, string $condition): ?string
    {
        $r = self::GUIDE[$category][$item] ?? null;
        if (! $r || $condition === 'poor') {
            return $r ? '0' : null;
        }
        $v = match ($condition) { 'like_new' => $r[1], 'very_good' => ($r[0] + $r[1]) / 2, default => $r[0] };

        return Dec::round((string) $v, 2);
    }

    /** Year view: every donation, totals and the Form 8283 / substantiation checks. */
    public function year(int $year): array
    {
        $rows = $this->ctx->constrain(DB::table('charitable_donations'), 'tax', 'read')->where('tax_year', $year)->whereNull('archived_at')->orderByDesc('donated_on')->get();
        $total = '0';
        $byCategory = [];
        $out = [];
        foreach ($rows as $r) {
            $items = json_decode((string) $r->items, true) ?: [];
            $total = Dec::add($total, Dec::norm((string) $r->total_value));
            foreach ($items as $i) {
                $byCategory[$i['category'] ?? 'Other'] = Dec::add($byCategory[$i['category'] ?? 'Other'] ?? '0', Dec::mul((string) ($i['quantity'] ?? 1), Dec::norm((string) ($i['unit_value'] ?? '0'))));
            }
            $out[] = ['id' => $r->id, 'scope_id' => $r->scope_id, 'donated_on' => $r->donated_on, 'charity_name' => $r->charity_name, 'charity_address' => $r->charity_address,
                'kind' => $r->kind, 'items' => $items, 'total_value' => Dec::round(Dec::norm((string) $r->total_value), 2), 'acknowledgment' => (bool) $r->acknowledgment,
                'how_acquired' => $r->how_acquired, 'acquired_on' => $r->acquired_on, 'cost_basis' => $r->cost_basis !== null ? Dec::round(Dec::norm((string) $r->cost_basis), 2) : null,
                'appraisal' => (bool) $r->appraisal, 'receipt_document_id' => $r->receipt_document_id, 'notes' => $r->notes, 'edit_version' => (int) $r->edit_version,
                'checks' => self::checks($r, $items)];
        }
        $flags = [];
        if (Dec::cmp($total, '500') > 0) {
            $flags[] = ['code' => 'form_8283', 'level' => 'info', 'message' => 'Non-cash gifts total more than $500: file Form 8283 (Section A) listing each donation, the charity, a description, how and when you got the items, their cost and fair market value.'];
        }
        foreach ($byCategory as $cat => $v) {
            if (Dec::cmp($v, '5000') > 0) {
                $flags[] = ['code' => 'appraisal', 'level' => 'warning', 'message' => "{$cat} total ".'$'.number_format((float) $v, 0).' for the year: similar items over $5,000 need a qualified appraisal and Form 8283 Section B signed by the charity.'];
            }
        }

        return ['year' => $year, 'total' => Dec::round($total, 2), 'count' => count($out), 'donations' => $out, 'flags' => $flags,
            'by_category' => array_map(fn ($k, $v) => ['category' => $k, 'value' => Dec::round($v, 2)], array_keys($byCategory), $byCategory),
            'guide' => self::GUIDE, 'conditions' => self::CONDITIONS,
            'charities' => $this->ctx->constrain(DB::table('charitable_donations'), 'tax', 'read')->whereNull('archived_at')->distinct()->orderBy('charity_name')->limit(50)->pluck('charity_name'),
            'method' => 'Fair market value is what a willing buyer would pay for the item as is — for used goods, a thrift-store price (IRS Pub. 561). Clothing and household items must be in good used condition or better (IRC 170(f)(16)). Guide prices are typical thrift-store ranges, not IRS values; adjust them to what similar items sell for.'];
    }

    /** Included total for the year (feeds itemized.charitable_noncash). */
    public static function total(AccessContext $ctx, int $year): array
    {
        if (! $ctx->canAny('tax')) {
            return ['amount' => '0', 'count' => 0, 'ids' => []];
        }
        $rows = $ctx->constrain(DB::table('charitable_donations'), 'tax', 'read')->where('tax_year', $year)->whereNull('archived_at')->get(['id', 'total_value']);

        return ['amount' => Dec::round(array_reduce($rows->pluck('total_value')->all(), fn ($c, $v) => Dec::add($c, Dec::norm((string) $v)), '0'), 2), 'count' => $rows->count(), 'ids' => $rows->pluck('id')->all()];
    }

    public function save(array $d, ?string $id = null, ?int $version = null): array
    {
        $row = $id ? $this->ctx->constrain(DB::table('charitable_donations'), 'tax', 'write')->where('id', $id)->whereNull('archived_at')->first() : null;
        if ($id && ! $row) {
            throw ApiError::notFound();
        }
        if ($row && $version !== (int) $row->edit_version) {
            throw ApiError::conflict('This donation changed. Reload and try again.');
        }
        $scope = $row->scope_id ?? ($d['scope_id'] ?? null);
        if (! $scope || ! $this->ctx->can('tax', 'write', $scope)) {
            throw ApiError::forbidden();
        }
        $items = [];
        $total = '0';
        foreach ($d['items'] as $i) {
            $cond = $i['condition'] ?? 'good';
            $qty = max(1, (int) ($i['quantity'] ?? 1));
            // Worn clothing and household goods aren't deductible (170(f)(16)); one item over $500 can be, with an appraisal.
            $unit = $cond === 'poor' && ! ((float) $i['unit_value'] > 500 && ! empty($d['appraisal'])) ? '0' : Dec::round(Dec::norm((string) $i['unit_value']), 2);
            $items[] = ['category' => mb_substr((string) ($i['category'] ?? 'Other'), 0, 60), 'item' => mb_substr((string) $i['item'], 0, 120), 'condition' => $cond,
                'quantity' => $qty, 'unit_value' => $unit, 'guide' => isset(self::GUIDE[$i['category'] ?? ''][$i['item']])];
            $total = Dec::add($total, Dec::mul((string) $qty, $unit));
        }
        $vals = ['tax_year' => (int) substr($d['donated_on'], 0, 4), 'donated_on' => $d['donated_on'], 'charity_name' => trim($d['charity_name']), 'charity_address' => $d['charity_address'] ?? null,
            'kind' => 'goods', 'items' => json_encode($items), 'total_value' => Dec::round($total, 2), 'acknowledgment' => (bool) ($d['acknowledgment'] ?? false),
            'how_acquired' => $d['how_acquired'] ?? null, 'acquired_on' => $d['acquired_on'] ?? null, 'cost_basis' => isset($d['cost_basis']) && $d['cost_basis'] !== '' ? Dec::norm((string) $d['cost_basis']) : null,
            'appraisal' => (bool) ($d['appraisal'] ?? false), 'notes' => $d['notes'] ?? null, 'updated_at' => now(), 'updated_by' => $this->ctx->user->id];
        if ($row) {
            DB::table('charitable_donations')->where('id', $row->id)->update($vals + ['edit_version' => $row->edit_version + 1]);
            $id = $row->id;
        } else {
            $id = (string) Str::ulid();
            DB::table('charitable_donations')->insert($vals + ['id' => $id, 'workspace_id' => $this->ctx->workspace->id, 'scope_id' => $scope, 'created_at' => now(),
                'created_by' => $this->ctx->user->id, 'edit_version' => 1]);
        }
        Audit::log($row ? 'donation.updated' : 'donation.created', 'charitable_donation', $id, ['total' => Dec::round($total, 2), 'items' => count($items)], scopeId: $scope);

        return ['id' => $id, 'total_value' => Dec::round($total, 2)];
    }

    public function archive(string $id): void
    {
        $n = $this->ctx->constrain(DB::table('charitable_donations'), 'tax', 'write')->where('id', $id)->whereNull('archived_at')->update(['archived_at' => now(), 'updated_at' => now()]);
        if (! $n) {
            throw ApiError::notFound();
        }
        Audit::log('donation.archived', 'charitable_donation', $id);
    }

    /** Substantiation for one donation (Pub. 526, Pub. 1771). */
    private static function checks(object $r, array $items): array
    {
        $v = (float) $r->total_value;
        $out = [];
        if ($v >= 250 && ! $r->acknowledgment) {
            $out[] = 'A gift of $250 or more needs a written acknowledgment from the charity, received before you file (a drop-off receipt with the charity name, date and a description of the items).';
        }
        if ($v > 500 && (! $r->how_acquired || ! $r->acquired_on || $r->cost_basis === null)) {
            $out[] = 'Over $500: Form 8283 needs how you got the items, roughly when, and what you paid.';
        }
        if (collect($items)->contains(fn ($i) => ($i['condition'] ?? '') === 'poor' && (float) $i['unit_value'] === 0.0)) {
            $out[] = 'Items in worn or damaged condition are not deductible and are counted at $0.';
        }

        return $out;
    }
}
