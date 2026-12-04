import { useMemo, useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { IssueText } from '../components/ownerScope';
import { Card, Notice, PageHeader, Query, StatusBadge } from '../components/ui';
import { color } from '../components/charts';
import { Segmented, TrendChart } from '../components/trendChart';
import { ActionList, type ActionItem } from '../components/actionItems';
import { PreOpen, type ImpactPosition } from '../components/futures';
import { accountHistory, intradayHistory, liveDay, quoteTime, useLiveQuotes, type AccountsOverview, type MarketHistory, type QuotedPosition } from '../components/movers';
import { date, money, pct, relative } from '../lib/format';
import { SecurityLink } from '../components/investments';

interface HomeData {
  as_of: string; net_worth: string; total_assets: string; total_liabilities: string; liquid_assets: string;
  categories: { section: string; category: string; value: string }[]; unvalued: number; issues: { code: string; message: string }[];
  unvalued_items?: { category: string; label: string; type: string; id: string }[];
  tax: { year: number; status: string; balance_due: string | null; refund: string | null; total_tax: string | null; run_id: string; as_of: string;
    net: string | null; federal_net: string | null; state_net: string | null; state: string | null; trend: { at: string; net: string | null }[] } | null;
  due: ActionItem[]; review_open: number;
  sources: { id: string; label: string; provider: string; status: string; last_success_at: string | null; stale: boolean }[];
  methodology: string; prompts: { code: string; message: string }[];
  upcoming: Upcoming[];
}
interface Upcoming { kind: 'vest' | 'payday' | 'payment' | 'stay' | 'birthday'; date: string; title: string; detail: string | null; amount: string | null; link: string | null }
interface HistoryPoint { date: string; net_worth: string; assets: string; liabilities: string; liquid: string; categories: Record<string, string> }
type Position = QuotedPosition & ImpactPosition & { account_id: string; share?: string };
interface News { enabled: boolean; movers: { symbol: string; name: string | null; change_pct: number; gain: number; headlines: Headline[] }[]; market: Headline[]; source?: string }
interface Headline { title: string; publisher: string | null; url: string | null; published_at: string | null }

const n = (v: string | number | null | undefined) => Number(v ?? 0);
const signedMoney = (v: number, compact = true) => `${v >= 0 ? '+' : '−'}${money(Math.abs(v), { compact: compact && Math.abs(v) >= 10000 })}`;
const signedPct = (v: number, d = 1) => `${v >= 0 ? '+' : '−'}${pct(Math.abs(v), d)}`;
const tone = (v: number, good = true) => (v === 0 ? 'text-muted' : (v > 0) === good ? 'text-positive' : 'text-negative');

/** Full-width area sparkline for the bottom of a stat card. */
function Trend({ values, good }: { values: (number | null)[]; good: boolean | null }) {
  const v = values.filter((x): x is number => x != null && Number.isFinite(x));
  if (v.length < 2) return <div className="h-10" aria-hidden />;
  const min = Math.min(...v), max = Math.max(...v), span = max - min || 1;
  const pts = v.map((x, i) => [(i / (v.length - 1)) * 100, 38 - ((x - min) / span) * 34] as const);
  const line = pts.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(2)},${y.toFixed(2)}`).join('');
  const cls = good == null ? 'text-ink-soft' : good ? 'text-positive' : 'text-negative';
  return (
    <svg viewBox="0 0 100 40" preserveAspectRatio="none" className={`h-10 w-full ${cls}`} aria-hidden>
      <path d={`${line}L100,40L0,40Z`} fill="currentColor" opacity={0.1} />
      <path d={line} fill="none" stroke="currentColor" strokeWidth={1.5} vectorEffect="non-scaling-stroke" />
    </svg>
  );
}

/** A headline number with its change and a trend line along the bottom. */
function TrendStat({ label, badge, value, change, changeLabel, upIsGood = true, hint, values, to }: {
  label: string; badge?: ReactNode; value: ReactNode; change: number | null; changeLabel: string; upIsGood?: boolean; hint?: ReactNode; values: (number | null)[]; to?: string;
}) {
  const { path } = useWorkspace();
  const good = change == null || change === 0 ? null : (change > 0) === upIsGood;
  return (
    <div className="card flex flex-col overflow-hidden">
      <div className="flex-1 px-5 pt-4">
        <div className="flex items-start justify-between gap-2">
          <p className="text-sm text-ink-soft">{label}</p>
          {/* The badge hangs below "Details" without pushing the value down, so values line up across cards. */}
          {(to || badge) && <div className="relative shrink-0 text-right">
            {to ? <Link className="whitespace-nowrap text-xs text-muted hover:text-pine" to={path(to)} aria-label={`${label} details`}>Details →</Link> : <span className="text-xs">&nbsp;</span>}
            {badge && <div className="absolute right-0 top-full mt-1">{badge}</div>}
          </div>}
        </div>
        <p className="num mt-1 text-2xl font-semibold">{value}</p>
        <p className="mt-0.5 text-xs">{change != null ? <><span className={good == null ? 'text-muted' : good ? 'text-positive' : 'text-negative'}>{signedMoney(change)}</span>
          <span className="text-muted"> {changeLabel}</span></> : <span className="text-muted">No history yet</span>}</p>
        {hint && <div className="mt-1 text-xs text-muted">{hint}</div>}
      </div>
      <div className="mt-2"><Trend values={values} good={good} /></div>
    </div>
  );
}

const RECORD_PATH: Record<string, string> = { account: 'accounts', property: 'real-estate', asset: 'assets', liability: 'debts', policy: 'insurance' };
const ISSUE_LABEL: Record<string, string> = { stale_valuation: 'Shown at cost', ownership_assumed: 'Owner not recorded' };

/** Items left out of the totals and other data caveats, with a filter to see exactly which records. */
function DataGaps({ unvalued, issues }: { unvalued: NonNullable<HomeData['unvalued_items']>; issues: HomeData['issues'] }) {
  const { path } = useWorkspace();
  const [open, setOpen] = useState(false);
  const [filter, setFilter] = useState('all');
  const groups = [...new Set(unvalued.map((u) => u.category))];
  const issueCodes = [...new Set(issues.map((i) => i.code))];
  const chips = [['all', 'All'], ...groups.map((g) => [`cat:${g}`, `No value · ${g}`]), ...issueCodes.map((c) => [`issue:${c}`, ISSUE_LABEL[c] ?? c.replace(/_/g, ' ')])] as [string, string][];
  const showUnvalued = unvalued.filter((u) => filter === 'all' || filter === `cat:${u.category}`);
  const showIssues = issues.filter((i) => filter === 'all' || filter === `issue:${i.code}`);
  const summary = [unvalued.length ? `${unvalued.length} item${unvalued.length === 1 ? ' has' : 's have'} no current value and ${unvalued.length === 1 ? 'is' : 'are'} excluded from totals` : null,
    issues.length ? `${issues.length} other note${issues.length === 1 ? '' : 's'} on how totals are figured` : null].filter(Boolean).join('; ');
  return (
    <Notice tone="warning">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span>{summary}.</span>
        <button type="button" className="link text-sm" aria-expanded={open} onClick={() => setOpen(!open)}>{open ? 'Hide details' : 'Show details'}</button>
      </div>
      {open && (
        <div className="mt-3 space-y-3">
          {chips.length > 2 && (
            <div className="flex flex-wrap gap-2" role="group" aria-label="Filter">
              {chips.map(([k, l]) => (
                <button key={k} type="button" aria-pressed={filter === k} onClick={() => setFilter(k)}
                  className={`rounded-full border px-3 py-0.5 text-xs ${filter === k ? 'border-pine bg-pine text-white' : 'border-line bg-surface text-ink-soft hover:border-pine/50'}`}>{l}</button>
              ))}
            </div>
          )}
          {showUnvalued.length > 0 && (
            <ul className="divide-y divide-line rounded-lg border border-line bg-surface text-sm">
              {showUnvalued.map((u) => (
                <li key={`${u.type}:${u.id}`} className="flex items-center justify-between gap-3 px-3 py-2">
                  <span className="min-w-0"><span className="block truncate font-medium text-ink">{u.label}</span><span className="text-xs text-muted">{u.category} · no current value</span></span>
                  {RECORD_PATH[u.type] && <Link className="btn-secondary btn-sm shrink-0" to={path(`${RECORD_PATH[u.type]}/${u.id}`)}>Add a value</Link>}
                </li>
              ))}
            </ul>
          )}
          {showIssues.length > 0 && <ul className="list-disc space-y-1 pl-5 text-sm">{showIssues.map((i, k) => <li key={k}><IssueText issue={i} /></li>)}</ul>}
        </div>
      )}
    </Notice>
  );
}

/** A side-column card with a capped height whose body scrolls. */
function FillCard({ title, subtitle, actions, footer, children }: { title: string; subtitle?: ReactNode; actions?: ReactNode; footer?: ReactNode; children: ReactNode }) {
  return (
    <section className="card flex max-h-[32rem] flex-col" aria-label={title}>
      <div className="flex items-start justify-between gap-3 border-b border-line px-5 py-3">
        <div className="min-w-0"><h2 className="text-base">{title}</h2>{subtitle && <p className="text-xs text-muted">{subtitle}</p>}</div>
        {actions}
      </div>
      <div className="min-h-0 flex-1 overflow-y-auto px-5 py-3">{children}</div>
      {footer && <div className="border-t border-line px-5 py-2 text-xs text-muted">{footer}</div>}
    </section>
  );
}

/** Today's (or the last session's) move in the investments, with the intraday line and the holdings driving it. */
function MarketsToday({ positions, history }: { positions: Position[]; history: MarketHistory | undefined }) {
  const { path } = useWorkspace();
  const live = useLiveQuotes();
  const q = live.data;
  const ov = useWsQuery<AccountsOverview>(['accounts-overview', '1m'], 'accounts/overview', { query: { range: '1m' }, staleTime: 300_000 });
  const month = useMemo(() => (ov.data ? accountHistory(positions, ov.data) : null), [ov.data, positions]);
  if (live.isLoading) return <Card title="Investments today"><p className="text-sm text-muted">Loading live quotes…</p></Card>;
  if (!q?.enabled || !Object.keys(q.quotes).length) return null;
  const day = liveDay(positions, q.quotes);
  const base = day.quotedValue - day.gain;
  const intraday = history ? intradayHistory(positions, history) : null;
  const movers = [...day.movers].sort((a, b) => Math.abs(b.gain) - Math.abs(a.gain)).slice(0, 15);
  return (
    <Card title={q.session.cash_open ? 'Investments today' : 'Investments, last session'} subtitle={quoteTime(q) ?? undefined}
      actions={<Link className="btn-ghost btn-sm" to={path('portfolio')}>Investments →</Link>}>
      <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-[1fr_15rem]">
        <div>
          <p className={`num text-3xl font-semibold ${tone(day.gain)}`}>{signedMoney(day.gain, false)} <span className="text-lg">{base ? signedPct(day.gain / base, 2) : ''}</span></p>
          <p className="text-xs text-muted">On {money(day.quotedValue, { compact: true })} with live quotes{day.unquoted > 1 ? ` · ${money(day.unquoted, { compact: true })} in funds and private holdings priced once a day` : ''}</p>
          {intraday && intraday.values.length > 2 && <IntradayChart intraday={intraday} history={history!} up={day.gain >= 0} />}
        </div>
        <div>
          <p className="eyebrow">Moving it most</p>
          <ul className="mt-1 max-h-60 divide-y divide-line overflow-y-auto pr-1 text-sm">
            {movers.map((m) => (
              <li key={m.symbol} className="flex items-center justify-between gap-2 py-1.5">
                <span className="min-w-0"><SecurityLink symbol={m.symbol} logo={22} /><span className="block truncate text-xs text-muted">{m.name}</span></span>
                <span className="text-right"><span className={`num block ${tone(m.gain)}`}>{signedMoney(m.gain)}</span><span className={`text-xs ${tone(m.change_pct)}`}>{signedPct(m.change_pct, 2)}</span></span>
              </li>
            ))}
          </ul>
        </div>
      </div>
      {month && month.values.filter((v) => v != null).length > 1 && (() => {
        const vals = month.values;
        const first = vals.find((v) => v != null) ?? 0, last = vals[vals.length - 1] ?? 0;
        return (
          <div className="mt-5 border-t border-line pt-4">
            <p className="flex flex-wrap items-baseline justify-between gap-2 text-sm"><span className="font-medium">Last 30 days</span>
              <span className={`num text-xs ${tone(last - first)}`}>{signedMoney(last - first)} ({first ? signedPct((last - first) / Math.abs(first), 1) : '—'}) · includes deposits and withdrawals</span></p>
            <div className="mt-2"><TrendChart title="Investment accounts, last 30 days" summary={money(last)} legend={false} height={170} times={month.times}
              lines={[{ label: 'Investment accounts', values: vals, color: last >= first ? '#2f7d5b' : '#b4532a' }]} /></div>
          </div>
        );
      })()}
    </Card>
  );
}

type IntradayView = 'change' | 'pct' | 'value';
const VIEW_KEY = 'legacy.intraday-view';

/**
 * The day's path three ways: dollars gained or lost since the prior close (zero line), percent against the S&P 500
 * (SPY), or total value on an axis fitted to the day's range with the prior close marked.
 */
function IntradayChart({ intraday, history, up }: { intraday: NonNullable<ReturnType<typeof intradayHistory>>; history: MarketHistory; up: boolean }) {
  const [view, setView] = useState<IntradayView>(() => (localStorage.getItem(VIEW_KEY) as IntradayView | null) ?? 'change');
  const pick = (v: IntradayView) => { setView(v); localStorage.setItem(VIEW_KEY, v); };
  const start = intraday.values[0] ?? 0;
  const moving = start - intraday.flat;
  const change = intraday.values.map((v) => (v == null ? null : v - start));
  const pctOf = change.map((v) => (v == null || !moving ? null : v / moving));
  const spy = history.series.SPY;
  let bench: (number | null)[] | null = null;
  if (spy?.previous_close && spy.times.length) {
    let at = -1;
    bench = intraday.times.map((t) => {
      while (at + 1 < spy.times.length && spy.times[at + 1]! * 1000 <= t) at++;
      return at >= 0 ? spy.closes[at]! / spy.previous_close! - 1 : 0;
    });
  }
  const last = (a: (number | null)[]) => a[a.length - 1] ?? 0;
  const tint = up ? '#2f7d5b' : '#b4532a';
  return (
    <div className="mt-3">
      <div className="mb-1 flex justify-end">
        <Segmented label="Chart" value={view} onChange={pick} options={[['change', 'Gain/loss'], ['pct', bench ? '% vs S&P 500' : '%'], ['value', 'Value']]} />
      </div>
      {view === 'change' && <TrendChart title="Gain or loss today" summary={signedMoney(last(change), false)} legend={false} intraday height={170} format="signed"
        times={intraday.times} lines={[{ label: 'Since prior close', values: change, color: tint }]} />}
      {view === 'pct' && <TrendChart title="Percent change today" summary={signedPct(last(pctOf), 2)} intraday height={170} format="pct" times={intraday.times}
        lines={[{ label: 'Your holdings', values: pctOf, color: tint }, ...(bench ? [{ label: 'S&P 500 (SPY)', values: bench, color: '#6b716c', dashed: true }] : [])]} />}
      {view === 'value' && <TrendChart title="Portfolio value today" summary={money(last(intraday.values))} legend={false} intraday height={170}
        reference={{ value: start, label: `Prior close ${money(start, { compact: true })}` }}
        times={intraday.times} lines={[{ label: 'Portfolio value', values: intraday.values, color: tint }]} />}
    </div>
  );
}

const UPCOMING_ICON: Record<Upcoming['kind'], [string, string]> = {
  vest: ['◆', 'bg-pine/10 text-pine'], payday: ['$', 'bg-positive/10 text-positive'], payment: ['↻', 'bg-sunken text-ink-soft'], stay: ['⌂', 'bg-gold-tint text-warning'], birthday: ['★', 'bg-info/10 text-info'],
};

/** Things happening soon that don't need anyone to act, grouped by day. */
function UpcomingCard({ items }: { items: Upcoming[] }) {
  const { path } = useWorkspace();
  if (!items.length) return null;
  const dayLabel = (d: string) => {
    const days = Math.round((new Date(`${d}T12:00:00`).getTime() - new Date(new Date().toDateString()).getTime()) / 86_400_000);
    return days <= 0 ? 'Today' : days === 1 ? 'Tomorrow' : new Date(`${d}T12:00:00`).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
  };
  const byDay = items.reduce<Record<string, Upcoming[]>>((m, i) => ({ ...m, [i.date]: [...(m[i.date] ?? []), i] }), {});
  return (
    <FillCard title="Upcoming" subtitle="Coming up, nothing to do">
      <div className="space-y-3">
        {Object.entries(byDay).map(([day, rows]) => (
          <div key={day}>
            <p className="eyebrow">{dayLabel(day)}</p>
            <ul className="mt-1 space-y-1.5">
              {rows.map((u, k) => {
                const [glyph, cls] = UPCOMING_ICON[u.kind];
                const title = u.link ? <Link className="hover:text-pine" to={path(u.link)}>{u.title}</Link> : u.title;
                return (
                  <li key={k} className="flex items-start gap-2.5 text-sm">
                    <span aria-hidden className={`mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${cls}`}>{glyph}</span>
                    <span className="min-w-0 flex-1"><span className="block truncate font-medium">{title}</span>{u.detail && <span className="block truncate text-xs text-muted">{u.detail}</span>}</span>
                    {u.amount != null && <span className={`num shrink-0 text-sm ${u.kind === 'payment' ? 'text-ink-soft' : 'text-positive'}`}>{u.kind === 'payment' ? '−' : ''}{money(u.amount, { compact: n(u.amount) >= 100_000 })}</span>}
                  </li>
                );
              })}
            </ul>
          </div>
        ))}
      </div>
    </FillCard>
  );
}

function WhatsMoving({ news }: { news: News | undefined }) {
  if (!news?.enabled || (!news.movers.length && !news.market.length)) return null;
  const item = (h: Headline) => (
    <li key={h.title} className="text-[13px] leading-snug">
      {h.url ? <a className="link" href={h.url} target="_blank" rel="noopener noreferrer">{h.title}</a> : h.title}
      <span className="block text-xs text-muted">{[h.publisher, h.published_at ? relative(h.published_at) : null].filter(Boolean).join(' · ')}</span>
    </li>
  );
  return (
    <FillCard title="What's moving" subtitle="Headlines behind your biggest movers" footer={news.source}>
      <div className="space-y-3">
        {news.movers.map((m) => (
          <div key={m.symbol}>
            <p className="flex items-baseline justify-between gap-2 text-sm"><SecurityLink symbol={m.symbol} logo={20} className="font-semibold hover:text-pine hover:underline" />
              <span className={`num text-xs ${tone(m.gain)}`}>{signedPct(m.change_pct, 1)} · {signedMoney(m.gain)}</span></p>
            <ul className="mt-1 space-y-1.5">{m.headlines.slice(0, 2).map(item)}</ul>
          </div>
        ))}
        {news.market.length > 0 && <div><p className="eyebrow">Markets</p><ul className="mt-1 space-y-1.5">{news.market.slice(0, 3).map(item)}</ul></div>}
      </div>
    </FillCard>
  );
}

/** Assets and liabilities by category with what changed over the last 30 days and the last year. */
function BalanceSheet({ d, month, year }: { d: HomeData; month: HistoryPoint | null; year: HistoryPoint | null }) {
  const { path } = useWorkspace();
  const prev = month;
  const assets = d.categories.filter((c) => c.section === 'assets').sort((a, b) => n(b.value) - n(a.value));
  const liabs = d.categories.filter((c) => c.section === 'liabilities').sort((a, b) => n(b.value) - n(a.value));
  const was = (p: HistoryPoint | null, c: { section: string; category: string }) => {
    if (!p) return null;
    const v = p.categories[c.category];
    return v == null ? 0 : c.section === 'liabilities' ? -n(v) : n(v);
  };
  const total = n(d.total_assets) || 1;
  const row = (c: { section: string; category: string; value: string }, i: number) => {
    const m = was(prev, c), y = was(year, c);
    const up = c.section === 'assets';
    return (
      <tr key={c.section + c.category}>
        <td><span className="mr-2 inline-block h-2.5 w-2.5 rounded-sm align-middle" style={{ background: up ? color(i) : '#b4532a', opacity: up ? 1 : 0.4 + 0.6 * (1 - i / Math.max(liabs.length, 1)) }} />{c.category}</td>
        <td className="num text-right">{money(c.value)}</td>
        <td className={`num text-right text-xs ${m == null ? 'text-muted' : tone(n(c.value) - m, up)}`}>{m == null ? '—' : signedMoney(n(c.value) - m)}</td>
        <td className={`num hidden text-right text-xs sm:table-cell ${y == null ? 'text-muted' : tone(n(c.value) - y, up)}`}>{y == null ? '—' : signedMoney(n(c.value) - y)}</td>
      </tr>
    );
  };
  const nwM = prev ? n(d.net_worth) - n(prev.net_worth) : null, nwY = year ? n(d.net_worth) - n(year.net_worth) : null;
  return (
    <Card title="Balance sheet" subtitle={`As of ${date(d.as_of)}`} actions={<Link className="btn-ghost btn-sm" to={path('net-worth')}>Net worth →</Link>}>
      <div className="space-y-1.5" aria-hidden>
        <div className="flex h-3 overflow-hidden rounded-full bg-sunken">{assets.map((c, i) => <div key={c.category} style={{ width: `${(n(c.value) / total) * 100}%`, background: color(i) }} />)}</div>
        <div className="flex h-3 overflow-hidden rounded-full">{liabs.map((c, i) => <div key={c.category} style={{ width: `${(n(c.value) / total) * 100}%`, background: '#b4532a', opacity: 0.4 + 0.6 * (1 - i / Math.max(liabs.length, 1)) }} />)}</div>
        <p className="text-xs text-muted">Top bar: what you own. Bottom bar: what you owe, to the same scale.</p>
      </div>
      <div className="table-wrap mt-4">
        <table className="data-table text-sm">
          <caption className="sr-only">Balance sheet by category with change over one month and one year</caption>
          <thead><tr><th>Category</th><th className="text-right">Value</th><th className="text-right">30 days</th><th className="hidden text-right sm:table-cell">1 year</th></tr></thead>
          <tbody>
            <tr className="bg-sunken/50"><th colSpan={4} scope="colgroup" className="text-left text-xs font-semibold uppercase tracking-wide">Assets · {money(d.total_assets)}</th></tr>
            {assets.map(row)}
            {liabs.length > 0 && <tr className="bg-sunken/50"><th colSpan={4} scope="colgroup" className="text-left text-xs font-semibold uppercase tracking-wide">Liabilities · {money(d.total_liabilities)}</th></tr>}
            {liabs.map(row)}
            <tr className="font-semibold"><th scope="row" className="text-left">Net worth</th><td className="num text-right">{money(d.net_worth)}</td>
              <td className={`num text-right text-xs ${nwM == null ? 'text-muted' : tone(nwM)}`}>{nwM == null ? '—' : signedMoney(nwM)}</td>
              <td className={`num hidden text-right text-xs sm:table-cell ${nwY == null ? 'text-muted' : tone(nwY)}`}>{nwY == null ? '—' : signedMoney(nwY)}</td></tr>
          </tbody>
        </table>
      </div>
    </Card>
  );
}

export default function Home() {
  const { path, me } = useWorkspace();
  const q = useWsQuery<HomeData>(['home'], 'home');
  const recent = useWsQuery<HistoryPoint[]>(['net-worth-history', '30d'], 'net-worth/history', { query: { days: 30, step: 3 }, staleTime: 300_000 });
  const yearly = useWsQuery<HistoryPoint[]>(['net-worth-history', 13], 'net-worth/history', { query: { months: 13 }, staleTime: 300_000 });
  const portfolio = useWsQuery<{ positions: Position[] }>(['portfolio'], 'portfolio', { query: { owners: undefined }, retry: false });
  const mh = useWsQuery<MarketHistory>(['market-history', '1d'], 'market/history', { query: { range: '1d' }, retry: false, refetchInterval: 120_000, enabled: !!portfolio.data });
  const news = useWsQuery<News>(['market-news'], 'market/news', { retry: false, staleTime: 600_000, enabled: !!portfolio.data });
  const positions = portfolio.data?.positions ?? [];
  const h = recent.data ?? [];
  const now = new Date();
  const greeting = `Good ${now.getHours() < 12 ? 'morning' : now.getHours() < 18 ? 'afternoon' : 'evening'}${me.user.name ? `, ${me.user.name.split(' ')[0]}` : ''}`;
  const hasNews = !!news.data?.enabled && (news.data.movers.length > 0 || news.data.market.length > 0);
  return (
    <div>
      <PageHeader eyebrow={now.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })} title={greeting}
        description="Your daily heads-up: how things moved, what's driving it, and what needs you today." />
      {/* The cards wait for their 30-day trend (served from a server cache) so numbers and charts appear together. */}
      <Query q={{ ...q, isLoading: q.isLoading || recent.isLoading }}>
        {(d) => {
          const base = h.length > 1 ? h[0]! : null;
          const window = 'in 30 days';
          const yearAgo = (yearly.data?.length ?? 0) > 1 ? yearly.data![0]! : null;
          const dueNow = d.due.filter((x) => x.urgency === 'now');
          const soon = d.due.filter((x) => x.urgency === 'soon' && (x.days_left ?? 99) <= 14);
          // Tax: the forecasts of the last 30 days, starting from the one in effect 30 days ago.
          const cutoff = Date.now() - 30 * 86_400_000;
          const tr = d.tax?.trend ?? [];
          const before = tr.filter((t) => new Date(t.at.replace(' ', 'T')).getTime() < cutoff);
          const taxPts = [...before.slice(-1), ...tr.filter((t) => new Date(t.at.replace(' ', 'T')).getTime() >= cutoff)];
          const taxNet = n(d.tax?.net);
          const taxBase = taxPts.length > 1 ? n(taxPts[0]!.net) : null;
          const side = (v: string | null) => (v == null ? '—' : n(v) < 0 ? <span className="text-negative">{money(-n(v))} due</span> : <span className="text-positive">{money(v)} refund</span>);
          return (
            <div className="space-y-6">
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <TrendStat label="Net worth" value={money(d.net_worth)} to="net-worth" values={h.map((x) => n(x.net_worth))}
                  change={base ? n(d.net_worth) - n(base.net_worth) : null} changeLabel={window} />
                <TrendStat label="Liquid assets" value={money(d.liquid_assets)} values={h.map((x) => n(x.liquid))} hint="Cash and daily-liquid investments"
                  change={base ? n(d.liquid_assets) - n(base.liquid) : null} changeLabel={window} />
                <TrendStat label="Liabilities" value={money(d.total_liabilities)} to="debts" values={h.map((x) => n(x.liabilities))} upIsGood={false} hint="Mortgages, loans and lines"
                  change={base ? n(d.total_liabilities) - n(base.liabilities) : null} changeLabel={window} />
                <TrendStat label={d.tax ? `${d.tax.year} tax position` : 'Tax position'} to="tax"
                  value={d.tax ? <span className={taxNet < 0 ? 'text-negative' : 'text-positive'}>{money(Math.abs(taxNet))} <span className="text-sm font-normal text-muted">{taxNet < 0 ? 'due' : 'refund'}</span></span> : '—'}
                  values={taxPts.map((t) => (t.net == null ? null : n(t.net)))} change={taxBase != null ? taxNet - taxBase : null} changeLabel={window}
                  badge={d.tax ? <StatusBadge status={d.tax.status} /> : undefined}
                  hint={d.tax ? <>Federal {side(d.tax.federal_net)}{d.tax.state && <> · {d.tax.state} {side(d.tax.state_net)}</>}</> : <Link className="link" to={path('tax')}>Run a tax forecast</Link>} />
              </div>
              {(d.unvalued > 0 || d.issues.length > 0) && <DataGaps unvalued={d.unvalued_items ?? []} issues={d.issues} />}
              <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-3">
                <div className="space-y-6 xl:col-span-2">
                  {positions.length > 0 && <>
                    <PreOpen positions={positions} scopeLabel="your portfolio" />
                    <MarketsToday positions={positions} history={mh.data} />
                  </>}
                  <BalanceSheet d={d} month={base} year={yearAgo} />
                </div>
                <div className="space-y-6">
                  {hasNews && <WhatsMoving news={news.data} />}
                  <UpcomingCard items={d.upcoming ?? []} />
                  <FillCard title="Needs you" subtitle={`${dueNow.length} due now · ${soon.length} in the next two weeks`} actions={<Link className="btn-ghost btn-sm" to={path('actions')}>All →</Link>}
                    footer={d.prompts.length > 0 ? <details><summary className="cursor-pointer">{d.prompts.length} thing{d.prompts.length === 1 ? '' : 's'} to raise with your advisors</summary>
                      <ul className="mt-2 list-disc space-y-1 pl-5">{d.prompts.map((p, i) => <li key={i}>{p.message}</li>)}</ul></details> : undefined}>
                    {dueNow.length + soon.length === 0 ? <p className="text-sm text-muted">Nothing due in the next two weeks.</p> : (
                      <div className="space-y-4">
                        {dueNow.length > 0 && <div><p className="eyebrow mb-1">Due now</p><ActionList items={dueNow} /></div>}
                        {soon.length > 0 && <div><p className="eyebrow mb-1">Next two weeks</p><ActionList items={soon} /></div>}
                      </div>
                    )}
                  </FillCard>
                </div>
              </div>
            </div>
          );
        }}
      </Query>
    </div>
  );
}

