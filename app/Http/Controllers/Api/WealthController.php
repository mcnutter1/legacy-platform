<?php

namespace App\Http\Controllers\Api;

use App\Jobs\JobService;
use App\Services\ActionItemService;
use App\Services\EquityService;
use App\Services\InsightService;
use App\Services\LedgerService;
use App\Services\NetWorthService;
use App\Services\OwnershipService;
use App\Services\PortfolioService;
use App\Services\YearCloseService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WealthController extends ApiController
{
    private function date(Request $r, string $key = 'as_of'): ?string
    {
        $d = $r->query($key);
        if ($d !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)) {
            throw new ApiError('validation_failed', 'Dates must be YYYY-MM-DD.');
        }

        return $d;
    }

    public function home(): JsonResponse
    {
        return $this->ok((new InsightService($this->ctx()))->home());
    }

    /** Renewals, expirations, payments and missing info that need someone to act. */
    public function actionItems(Request $r): JsonResponse
    {
        $r->validate(['subject_type' => ['nullable', 'string', 'max:24'], 'subject_id' => ['nullable', 'string', 'size:26'], 'snoozed' => ['nullable', 'boolean']]);

        return $this->ok((new ActionItemService($this->ctx()))->items($r->boolean('snoozed'), $r->query('subject_type'), $r->query('subject_id')));
    }

    public function snoozeActionItem(Request $r): JsonResponse
    {
        $r->validate(['key' => ['required', 'string', 'max:80'], 'until' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:255']]);

        return $this->ok((new ActionItemService($this->ctx()))->snooze($r->input('key'), $r->input('until'), $r->input('note')));
    }

    public function unsnoozeActionItem(Request $r): JsonResponse
    {
        $r->validate(['key' => ['required', 'string', 'max:80']]);
        (new ActionItemService($this->ctx()))->unsnooze($r->input('key'));

        return $this->ok(['key' => $r->input('key'), 'snoozed_until' => null]);
    }

    public function netWorth(Request $r, NetWorthService $svc): JsonResponse
    {
        return $this->ok($svc->compute($this->ctx(), $this->date($r), $this->owners($r)));
    }

    /** Owners to scope a summary to: `owners=id,id` (or the older single `person_id`); none means everyone. */
    private function owners(Request $r): ?array
    {
        $raw = (string) ($r->query('owners') ?? $r->query('person_id') ?? '');
        $ids = array_values(array_filter(array_map('trim', explode(',', $raw))));

        return $ids ?: null;
    }

    public function netWorthHistory(Request $r, NetWorthService $svc): JsonResponse
    {
        $days = $r->query('days') !== null ? max(7, min(90, (int) $r->query('days'))) : null;

        return $this->ok($svc->cachedHistory($this->ctx(), max(3, min(60, (int) ($r->query('months') ?: 24))), $this->owners($r), $days, max(1, min(7, (int) ($r->query('step') ?: 3)))));
    }

    /** Index futures before the U.S. open (only while futures trade and the cash market is closed). */
    public function futures(\App\Services\MarketFutures $svc): JsonResponse
    {
        if (! $this->ctx()->canAny('portfolio')) {
            throw \App\Support\ApiError::forbidden();
        }

        return $this->ok($svc->snapshot());
    }

    /** Every job with current pay, equity and benefit counts. */
    public function employment(): JsonResponse
    {
        return $this->ok((new \App\Services\EmploymentService($this->ctx()))->overview());
    }

    /** One job: role history, pay by year, W-2s, benefits, employer-provided insurance and equity. */
    public function employmentDetail(string $employment): JsonResponse
    {
        return $this->ok((new \App\Services\EmploymentService($this->ctx()))->detail($employment));
    }

    /** Real estate, assets or debts with value, cost, secured debt and equity per record. */
    public function holdings(string $type): JsonResponse
    {
        return $this->ok((new \App\Services\HoldingsOverviewService($this->ctx()))->build($type));
    }

    /** Headlines for the held securities moving the portfolio most today (chosen server-side), plus the broad market. */
    public function marketNews(PortfolioService $portfolio, \App\Services\MarketQuotes $quotes, \App\Services\MarketNews $news): JsonResponse
    {
        $ctx = $this->ctx();
        if (! $ctx->canAny('portfolio')) {
            throw \App\Support\ApiError::forbidden();
        }
        $positions = $portfolio->summary($ctx)['positions'];
        $symbols = [];
        foreach ($positions as $p) {
            if ($p['symbol']) {
                $symbols[$p['symbol']] = $p['asset_class'] === 'crypto' ? 'crypto' : 'security';
            }
        }
        $live = $quotes->quotes($symbols)['quotes'] ?? [];
        $by = [];
        foreach ($positions as $p) {
            $sym = strtoupper((string) $p['symbol']);
            if (! isset($live[$sym])) {
                continue;
            }
            $by[$sym] ??= ['symbol' => $sym, 'name' => $p['name'], 'change_pct' => $live[$sym]['change_pct'], 'gain' => 0.0];
            $by[$sym]['gain'] += (float) $p['quantity'] * $live[$sym]['change'];
        }
        usort($by, fn ($a, $b) => abs($b['gain']) <=> abs($a['gain']));
        $significant = array_values(array_filter($by, fn ($m) => abs($m['change_pct']) >= 0.01));

        return $this->ok($news->digest(array_map(fn ($m) => $m + ['gain' => round($m['gain'], 2)], $significant ?: array_slice($by, 0, 2))));
    }

    /** Delayed quotes for the securities currently held (the client can't choose symbols). */
    public function quotes(PortfolioService $portfolio, \App\Services\MarketQuotes $svc): JsonResponse
    {
        $ctx = $this->ctx();
        if (! $ctx->canAny('portfolio')) {
            throw \App\Support\ApiError::forbidden();
        }
        $symbols = [];
        foreach ($portfolio->summary($ctx)['positions'] as $p) {
            if ($p['symbol']) {
                $symbols[$p['symbol']] = $p['asset_class'] === 'crypto' ? 'crypto' : 'security';
            }
        }

        return $this->ok($svc->quotes($symbols));
    }

    /** Everything in net worth with who owns it on record (or that no owner is recorded). */
    public function ownershipItems(NetWorthService $svc): JsonResponse
    {
        $ctx = $this->ctx();
        $nw = $svc->compute($ctx);
        $items = collect($nw['categories'])->flatMap(fn ($c) => $c['items'])->filter(fn ($i) => in_array($i['type'], ['account', 'property', 'asset', 'liability', 'policy'], true));
        $recorded = $ctx->constrain(DB::table('ownership_interests'), 'household', 'read')->whereNull('archived_at')->where('basis', 'legal_title')->where('owner_type', 'person')
            ->whereIn('subject_id', $items->pluck('id')->all() ?: ['-'])->get(['subject_type', 'subject_id', 'owner_id', 'fraction'])->groupBy(fn ($r) => $r->subject_type.':'.$r->subject_id);
        $acctOwners = DB::table('accounts')->whereIn('id', $items->where('type', 'account')->pluck('id')->all() ?: ['-'])->pluck('owner_person_id', 'id');

        return $this->ok($items->map(function ($i) use ($recorded, $acctOwners) {
            $rec = $recorded[$i['type'].':'.$i['id']] ?? collect();
            $owners = $rec->map(fn ($r) => ['person_id' => $r->owner_id, 'fraction' => (float) $r->fraction])->values()->all();
            $source = $owners ? 'recorded' : 'none';
            if (! $owners && $i['type'] === 'account' && ($acctOwners[$i['id']] ?? null)) {
                [$owners, $source] = [[['person_id' => $acctOwners[$i['id']], 'fraction' => 1.0]], 'account'];
            }

            return ['type' => $i['type'], 'id' => $i['id'], 'label' => $i['label'], 'category' => $i['category'], 'section' => $i['section'], 'value' => $i['value'], 'owners' => $owners, 'source' => $source];
        })->sortByDesc(fn ($i) => abs((float) $i['value']))->values()->all());
    }

    /** Record who owns an item (legal title), e.g. sole, or joint 50/50. */
    public function assignOwnership(Request $r): JsonResponse
    {
        $in = $this->validated($r, ['subject_type' => ['required', 'in:account,property,asset,liability,policy'], 'subject_id' => ['required', 'ulid'],
            'owners' => ['present', 'array', 'max:6'], 'owners.*.person_id' => ['required', 'ulid'], 'owners.*.fraction' => ['required', 'numeric', 'gt:0', 'lte:1']]);

        return $this->ok(['owners' => \App\Services\OwnershipScope::assign($this->ctx(), $in['subject_type'], $in['subject_id'], $in['owners'])]);
    }

    public function portfolio(Request $r, PortfolioService $svc): JsonResponse
    {
        return $this->ok($svc->summary($this->ctx(), $this->date($r), $this->owners($r)));
    }

    public function accountsOverview(): JsonResponse
    {
        if (! $this->ctx()->canAny('ledger')) {
            throw ApiError::forbidden();
        }

        $range = (string) request()->query('range', '1y');
        [$weeks, $step] = match ($range) {
            '1m' => [5, 'day'], '3y' => [157, 'week'], '5y' => [261, 'week'], 'max' => [-1, 'week'], default => [52, 'week'],
        };

        return $this->ok((new \App\Services\AccountsOverviewService($this->ctx()))->build(null, $weeks, $step));
    }

    /** Intraday prices (1 day at 5-minute bars, 5 days at 30-minute bars) for the securities currently held. */
    public function marketHistory(Request $r, PortfolioService $portfolio, \App\Services\MarketQuotes $svc): JsonResponse
    {
        $ctx = $this->ctx();
        if (! $ctx->canAny('portfolio')) {
            throw ApiError::forbidden();
        }
        $range = $r->query('range') === '5d' ? '5d' : '1d';
        $symbols = [];
        foreach ($portfolio->summary($ctx)['positions'] as $p) {
            if ($p['symbol']) {
                $symbols[$p['symbol']] = $p['asset_class'] === 'crypto' ? 'crypto' : 'security';
            }
        }
        // Benchmark for the intraday "vs S&P 500" view.
        $symbols['SPY'] ??= 'security';

        return $this->ok($svc->history($symbols, $range));
    }

    public function performance(Request $r, PortfolioService $svc, string $account): JsonResponse
    {
        $from = $this->date($r, 'from') ?? now()->subYear()->toDateString();
        $to = $this->date($r, 'to') ?? now()->toDateString();

        return $this->ok($svc->performance($this->ctx(), $account, $from, $to));
    }

    /** One security across accounts: positions, lots, holding history, activity and dividends. */
    public function security(Request $r, string $key): JsonResponse
    {
        return $this->ok((new \App\Services\SecurityService($this->ctx()))->detail($key, $this->owners($r), $this->date($r)));
    }

    /** Held securities that dipped, scored on transparent price checks (and analyst targets for the leaders). */
    public function dips(PortfolioService $portfolio, \App\Services\MarketQuotes $quotes, \App\Services\MarketAnalysts $analysts): JsonResponse
    {
        $ctx = $this->ctx();
        if (! $ctx->canAny('portfolio')) {
            throw ApiError::forbidden();
        }
        $s = $portfolio->summary($ctx);

        return $this->ok((new \App\Services\DipService($quotes, $analysts, $this->instrumentKinds()))->screen($s['positions'], (float) $s['total_value']));
    }

    /** Analyst consensus (stocks only) and the buy-the-dip checklist for one held security. */
    public function securityOutlook(PortfolioService $portfolio, \App\Services\MarketQuotes $quotes, \App\Services\MarketAnalysts $analysts, string $key): JsonResponse
    {
        $i = (new \App\Services\SecurityService($this->ctx()))->instruments($key)->first();
        $stock = in_array($i->kind, ['equity', 'reit'], true);
        $s = $portfolio->summary($this->ctx());

        return $this->ok(['symbol' => $i->symbol, 'analysts' => $stock ? $analysts->forecast((string) $i->symbol) : null, 'covered' => $stock,
            'dip' => (new \App\Services\DipService($quotes, $analysts, $this->instrumentKinds()))->check((string) $i->symbol, $s['positions'], (float) $s['total_value'])]);
    }

    private function instrumentKinds(): array
    {
        return DB::table('instruments')->where('workspace_id', $this->ctx()->workspace->id)->whereNull('archived_at')->whereNotNull('kind')->get(['symbol', 'kind'])
            ->mapWithKeys(fn ($r) => [strtoupper((string) $r->symbol) => $r->kind])->all();
    }

    /** Price history, quote facts and per-share dividends for one held security. */
    public function securityChart(Request $r, \App\Services\MarketQuotes $quotes, string $key): JsonResponse
    {
        $svc = new \App\Services\SecurityService($this->ctx());
        $i = $svc->instruments($key)->first();
        $range = array_key_exists((string) $r->query('range'), \App\Services\MarketQuotes::CHART_RANGES) ? (string) $r->query('range') : '1y';
        $kind = $i->kind === 'crypto' || $i->asset_class === 'crypto' ? 'crypto' : 'security';
        if (in_array($i->kind, ['cash', 'money_market', 'private', 'cd', 'treasury', 'bond', 'other'], true)) {
            return $this->ok(['enabled' => false, 'range' => $range, 'times' => [], 'closes' => [], 'meta' => null, 'dividends' => [], 'stats' => null]);
        }
        $divs = $quotes->dividendHistory([$i->symbol => $kind])[strtoupper(trim((string) $i->symbol))] ?? [];

        return $this->ok($quotes->chart((string) $i->symbol, $kind, $range) + ['dividends' => $divs, 'stats' => $divs ? array_diff_key(\App\Services\SecurityService::dividendStats($divs, now()->getTimestamp()), ['history' => 1]) : null]);
    }

    public function dividends(Request $r): JsonResponse
    {
        return $this->ok((new \App\Services\SecurityService($this->ctx()))->dividends($this->owners($r), $this->date($r)));
    }

    public function ownershipValidation(Request $r): JsonResponse
    {
        if (! $this->ctx()->canAny('household')) {
            throw ApiError::forbidden();
        }

        return $this->ok(OwnershipService::validateAll($this->ctx()->workspace->id, $this->date($r) ?? now()->toDateString()));
    }

    public function search(Request $r): JsonResponse
    {
        return $this->ok((new InsightService($this->ctx()))->search((string) $r->query('q', '')));
    }

    public function links(Request $r): JsonResponse
    {
        return $this->ok((new InsightService($this->ctx()))->links((string) $r->query('type'), (string) $r->query('id')));
    }

    public function createLink(Request $r): JsonResponse
    {
        return $this->ok(['id' => (new InsightService($this->ctx()))->link($r->all())], 201);
    }

    public function tranches(EquityService $svc, string $grant): JsonResponse
    {
        return $this->ok($svc->generateTranches($this->ctx(), $grant));
    }

    public function equityEvent(Request $r, EquityService $svc, string $grant): JsonResponse
    {
        $this->privileged();

        return $this->ok(['event_id' => $svc->recordEvent($this->ctx(), $grant, $r->all())], 201);
    }

    public function equityReconcile(Request $r, EquityService $svc): JsonResponse
    {
        return $this->ok($svc->reconcile($this->ctx(), (int) $r->input('year', now()->year)));
    }

    public function equityModel(Request $r, JobService $jobs): JsonResponse
    {
        $d = $this->validated($r, ['grant_ids' => ['nullable', 'array'], 'price_scenarios' => ['nullable', 'array', 'max:12'], 'exit_values' => ['nullable', 'array', 'max:12'],
            'waterfall' => ['nullable', 'array'], 'ordinary_rate' => ['nullable', 'numeric'], 'ltcg_rate' => ['nullable', 'numeric'], 'amt_rate' => ['nullable', 'numeric']]);

        return $this->accepted($jobs->enqueue($this->ctx(), 'equity.model', $d)->present());
    }

    public function yearClose(Request $r, YearCloseService $svc): JsonResponse
    {
        $d = $this->validated($r, ['year' => ['required', 'integer', 'between:2000,2100'], 'scope_id' => ['required', 'string', 'size:26']]);

        return response()->json(['data' => $svc->request($this->ctx(), (int) $d['year'], $d['scope_id'])], 202);
    }

    public function closeYear(YearCloseService $svc, string $snapshot): JsonResponse
    {
        $this->privileged();
        $svc->close($this->ctx(), $snapshot);

        return $this->ok(['closed' => true]);
    }

    public function reopenYear(Request $r, YearCloseService $svc, string $snapshot): JsonResponse
    {
        $this->privileged();

        return $this->ok(['snapshot_id' => $svc->reopen($this->ctx(), $snapshot, (string) $r->input('reason', ''))], 201);
    }

    public function closePeriod(Request $r, LedgerService $svc): JsonResponse
    {
        $this->privileged();
        $d = $this->validated($r, ['book_id' => ['required', 'string', 'size:26'], 'period_end' => ['required', 'date_format:Y-m-d']]);
        $svc->closePeriod($this->ctx(), $d['book_id'], $d['period_end']);

        return $this->ok(['closed' => true]);
    }

    public function reopenPeriod(Request $r, LedgerService $svc, string $close): JsonResponse
    {
        $this->privileged();
        $svc->reopenPeriod($this->ctx(), $close, (string) $r->input('reason', ''));

        return $this->ok(['reopened' => true]);
    }
}
