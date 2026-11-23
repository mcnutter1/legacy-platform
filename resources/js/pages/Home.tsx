import { useMemo, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Notice, PageHeader, Query, StatusBadge } from '../components/ui';
import { color } from '../components/charts';
import { TrendChart } from '../components/trendChart';
import { ActionList, type ActionItem } from '../components/actionItems';
import { PreOpen, futuresImpact, type FuturesQuote, type ImpactPosition } from '../components/futures';
import { intradayHistory, liveDay, quoteTime, useLiveQuotes, type MarketHistory, type QuotedPosition } from '../components/movers';
import { date, money, pct, relative } from '../lib/format';

interface HomeData {
  as_of: string; net_worth: string; total_assets: string; total_liabilities: string; liquid_assets: string;
  categories: { section: string; category: string; value: string }[]; unvalued: number; issues: { code: string; message: string }[];
  tax: { year: number; status: string; balance_due: string | null; refund: string | null; total_tax: string | null; run_id: string; as_of: string;
    net: string | null; federal_net: string | null; state_net: string | null; state: string | null; trend: { at: string; net: string | null }[] } | null;
  due: ActionItem[]; review_open: number;
  sources: { id: string; label: string; provider: string; status: string; last_success_at: string | null; stale: boolean }[];
  methodology: string; prompts: { code: string; message: string }[];
}
interface HistoryPoint { date: string; net_worth: string; assets: string; liabilities: string; liquid: string; categories: Record<string, string> }
type Position = QuotedPosition & ImpactPosition;
interface Futures { active: boolean; quotes: FuturesQuote[]; session: { cash_open: boolean; next_cash_open: string } }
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
function TrendStat({ label, value, change, changeLabel, upIsGood = true, hint, values, to }: {
  label: string; value: ReactNode; change: number | null; changeLabel: string; upIsGood?: boolean; hint?: ReactNode; values: (number | null)[]; to?: string;
}) {
  const { path } = useWorkspace();
  const good = change == null || change === 0 ? null : (change > 0) === upIsGood;
  return (
    <div className="card flex flex-col overflow-hidden">
      <div className="flex-1 px-5 pt-4">
        <div className="flex items-start justify-between gap-2">
          <p className="text-sm text-ink-soft">{label}</p>
          {to && <Link className="text-xs text-muted hover:text-pine" to={path(to)} aria-label={`${label} details`}>Details →</Link>}
        </div>
        <p className="num mt-1 text-2xl font-semibold">{value}</p>
        <p className="mt-0.5 text-xs">{change != null ? <span className={good == null ? 'text-muted' : good ? 'text-positive' : 'text-negative'}>{signedMoney(change)}</span> : <span className="text-muted">No history yet</span>}
          <span className="text-muted"> {changeLabel}</span></p>
        {hint && <div className="mt-1 text-xs text-muted">{hint}</div>}
      </div>
      <div className="mt-2"><Trend values={values} good={good} /></div>
    </div>
  );
}

function Briefing({ items }: { items: { key: string; tone: 'positive' | 'negative' | 'neutral' | 'warning'; text: ReactNode }[] }) {
  const dot = { positive: 'bg-positive', negative: 'bg-negative', neutral: 'bg-line-strong', warning: 'bg-gold' };
  return (
    <section className="card card-pad" aria-labelledby="briefing-h">
      <h2 id="briefing-h" className="eyebrow">Your briefing</h2>
      <ul className="mt-2 space-y-2">
        {items.map((i) => <li key={i.key} className="flex items-start gap-3 text-[15px] leading-snug"><span aria-hidden className={`mt-2 h-2 w-2 shrink-0 rounded-full ${dot[i.tone]}`} /><span>{i.text}</span></li>)}
      </ul>
    </section>
  );
}

/** Today's (or the last session's) move in the investments, with the intraday line and the holdings driving it. */
function MarketsToday({ positions, history }: { positions: Position[]; history: MarketHistory | undefined }) {
  const { path } = useWorkspace();
  const live = useLiveQuotes();
  const q = live.data;
  if (live.isLoading) return <Card title="Investments today"><p className="text-sm text-muted">Loading live quotes…</p></Card>;
  if (!q?.enabled || !Object.keys(q.quotes).length) return null;
  const day = liveDay(positions, q.quotes);
  const base = day.quotedValue - day.gain;
  const intraday = history ? intradayHistory(positions, history) : null;
  const movers = [...day.movers].sort((a, b) => Math.abs(b.gain) - Math.abs(a.gain)).slice(0, 6);
  return (
    <Card title={q.session.cash_open ? 'Investments today' : 'Investments, last session'} subtitle={quoteTime(q) ?? undefined}
      actions={<Link className="btn-ghost btn-sm" to={path('portfolio')}>Investments →</Link>}>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_16rem]">
        <div>
          <p className={`num text-3xl font-semibold ${tone(day.gain)}`}>{signedMoney(day.gain, false)} <span className="text-lg">{base ? signedPct(day.gain / base, 2) : ''}</span></p>
          <p className="text-xs text-muted">On {money(day.quotedValue, { compact: true })} with live quotes{day.unquoted > 1 ? ` · ${money(day.unquoted, { compact: true })} in funds and private holdings priced once a day` : ''}</p>
          {intraday && intraday.values.length > 2 && <div className="mt-3"><TrendChart title="Portfolio value today" summary={money(intraday.values[intraday.values.length - 1] ?? 0)} legend={false} intraday height={170}
            times={intraday.times} lines={[{ label: 'Portfolio value', values: intraday.values, color: day.gain >= 0 ? '#2f7d5b' : '#b4532a' }]} /></div>}
        </div>
        <div>
          <p className="eyebrow">Moving it most</p>
          <ul className="mt-1 divide-y divide-line text-sm">
            {movers.map((m) => (
              <li key={m.symbol} className="flex items-center justify-between gap-2 py-1.5">
                <span className="min-w-0"><span className="font-medium">{m.symbol}</span><span className="block truncate text-xs text-muted">{m.name}</span></span>
                <span className="text-right"><span className={`num block ${tone(m.gain)}`}>{signedMoney(m.gain)}</span><span className={`text-xs ${tone(m.change_pct)}`}>{signedPct(m.change_pct, 2)}</span></span>
              </li>
            ))}
          </ul>
        </div>
      </div>
    </Card>
  );
}

function WhatsMoving({ news }: { news: News | undefined }) {
  if (!news?.enabled || (!news.movers.length && !news.market.length)) return null;
  const item = (h: Headline) => (
    <li key={h.title} className="text-sm leading-snug">
      {h.url ? <a className="link" href={h.url} target="_blank" rel="noopener noreferrer">{h.title}</a> : h.title}
      <span className="block text-xs text-muted">{[h.publisher, h.published_at ? relative(h.published_at) : null].filter(Boolean).join(' · ')}</span>
    </li>
  );
  return (
    <Card title="What's moving" subtitle="Headlines behind your biggest movers and the market">
      <div className="space-y-4">
        {news.movers.map((m) => (
          <div key={m.symbol}>
            <p className="flex items-baseline justify-between gap-2 text-sm"><span className="font-semibold">{m.symbol}</span>
              <span className={`num text-xs ${tone(m.gain)}`}>{signedPct(m.change_pct, 1)} · {signedMoney(m.gain)}</span></p>
            <ul className="mt-1 space-y-1.5">{m.headlines.slice(0, 2).map(item)}</ul>
          </div>
        ))}
        {news.market.length > 0 && <div><p className="eyebrow">Markets</p><ul className="mt-1 space-y-1.5">{news.market.slice(0, 3).map(item)}</ul></div>}
      </div>
      <p className="mt-3 text-xs text-muted">{news.source}.</p>
    </Card>
  );
}

/** Assets and liabilities by category with what changed over the last month and year. */
function BalanceSheet({ d, history }: { d: HomeData; history: HistoryPoint[] }) {
  const { path } = useWorkspace();
  const prev = history.length > 1 ? history[history.length - 2] ?? null : null;
  const year = history.length > 1 ? history[Math.max(0, history.length - 13)] ?? null : null;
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
          <thead><tr><th>Category</th><th className="text-right">Value</th><th className="text-right">1 month</th><th className="hidden text-right sm:table-cell">1 year</th></tr></thead>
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
  const hist = useWsQuery<HistoryPoint[]>(['net-worth-history', 13], 'net-worth/history', { query: { months: 13 }, staleTime: 300_000 });
  const portfolio = useWsQuery<{ positions: Position[] }>(['portfolio'], 'portfolio', { query: { owners: undefined }, retry: false });
  const live = useLiveQuotes();
  const futures = useWsQuery<Futures>(['market-futures'], 'market/futures', { refetchInterval: 60_000, retry: false, enabled: !!portfolio.data });
  const mh = useWsQuery<MarketHistory>(['market-history', '1d'], 'market/history', { query: { range: '1d' }, retry: false, refetchInterval: 120_000, enabled: !!portfolio.data });
  const news = useWsQuery<News>(['market-news'], 'market/news', { retry: false, staleTime: 600_000, enabled: !!portfolio.data });
  const positions = portfolio.data?.positions ?? [];
  const day = useMemo(() => (live.data?.enabled && Object.keys(live.data.quotes).length ? liveDay(positions, live.data.quotes) : null), [live.data, positions]);
  const h = hist.data ?? [];
  const now = new Date();
  const greeting = `Good ${now.getHours() < 12 ? 'morning' : now.getHours() < 18 ? 'afternoon' : 'evening'}${me.user.name ? `, ${me.user.name.split(' ')[0]}` : ''}`;
  return (
    <div>
      <PageHeader eyebrow={now.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })} title={greeting}
        description="Your daily heads-up: how things moved, what's driving it, and what needs you today." />
      <Query q={q}>
        {(d) => {
          const prev = h.length > 1 ? h[h.length - 2]! : null;
          const since = prev ? `since ${date(prev.date)}` : '';
          const dueNow = d.due.filter((x) => x.urgency === 'now');
          const soon = d.due.filter((x) => x.urgency === 'soon' && (x.days_left ?? 99) <= 14);
          const taxTrend = (d.tax?.trend ?? []).map((t) => (t.net == null ? null : n(t.net)));
          const taxPrev = taxTrend.length > 1 ? taxTrend[taxTrend.length - 2] : null;
          const taxNet = n(d.tax?.net);
          const side = (v: string | null) => (v == null ? '—' : n(v) < 0 ? `${money(-n(v))} due` : `${money(v)} refund`);
          // Briefing: the few things worth knowing today, most time-sensitive first.
          const brief: { key: string; tone: 'positive' | 'negative' | 'neutral' | 'warning'; text: ReactNode }[] = [];
          const fut = futures.data;
          if (fut?.active && fut.quotes.length && positions.length) {
            const im = futuresImpact(positions, fut.quotes);
            brief.push({ key: 'futures', tone: im.impact >= 0 ? 'positive' : 'negative', text: <>Futures point to <strong className={tone(im.impact)}>{signedPct(im.pct, 2)}</strong> at the open, about <strong>{signedMoney(im.impact)}</strong> on your stock holdings.</> });
          } else if (day) {
            const base = day.quotedValue - day.gain;
            brief.push({ key: 'day', tone: day.gain >= 0 ? 'positive' : 'negative', text: <>Your investments are <strong className={tone(day.gain)}>{day.gain >= 0 ? 'up' : 'down'} {money(Math.abs(day.gain))}</strong>{base ? ` (${signedPct(day.gain / base, 2)})` : ''} {live.data?.session.cash_open ? 'so far today' : 'in the last session'}.</> });
          }
          const top = news.data?.movers[0];
          if (top?.headlines[0]) brief.push({ key: 'news', tone: 'neutral', text: <><strong>{top.symbol} {signedPct(top.change_pct, 1)}</strong> ({signedMoney(top.gain)}): {top.headlines[0].url ? <a className="link" href={top.headlines[0].url} target="_blank" rel="noopener noreferrer">{top.headlines[0].title}</a> : top.headlines[0].title}</> });
          if (prev) {
            const ch = n(d.net_worth) - n(prev.net_worth);
            const cats = Object.keys({ ...prev.categories, ...(h[h.length - 1]?.categories ?? {}) }).map((c) => ({ c, v: n(h[h.length - 1]?.categories[c]) - n(prev.categories[c]) })).sort((a, b) => Math.abs(b.v) - Math.abs(a.v));
            brief.push({ key: 'nw', tone: ch >= 0 ? 'positive' : 'negative', text: <>Net worth is <strong>{money(d.net_worth, { compact: true })}</strong>, <span className={tone(ch)}>{signedMoney(ch)}</span> {since}{cats[0] && Math.abs(cats[0].v) > 1 ? <>, mostly {cats[0].c.toLowerCase()} ({signedMoney(cats[0].v)})</> : ''}.</> });
          }
          if (dueNow.length) brief.push({ key: 'due', tone: 'warning', text: <><Link className="link font-medium" to={path('actions')}>{dueNow.length} item{dueNow.length === 1 ? '' : 's'} need{dueNow.length === 1 ? 's' : ''} you now</Link>: {dueNow.slice(0, 2).map((x) => x.title).join('; ')}{dueNow.length > 2 ? '…' : ''}</> });
          else if (soon.length) brief.push({ key: 'soon', tone: 'neutral', text: <>Nothing due today. Next up: {soon[0]!.title}{soon[0]!.due_on ? ` (${date(soon[0]!.due_on)})` : ''}.</> });
          if (d.tax && taxPrev != null && Math.abs(taxNet - taxPrev) >= 50) brief.push({ key: 'tax', tone: taxNet >= taxPrev ? 'positive' : 'negative', text: <>Your {d.tax.year} tax projection moved <span className={tone(taxNet - taxPrev)}>{signedMoney(taxNet - taxPrev)}</span> since the last forecast, to a <Link className="link" to={path('earnings')}>{side(d.tax.net)}</Link>.</> });
          const stale = d.sources.filter((s) => s.stale);
          if (stale.length) brief.push({ key: 'stale', tone: 'warning', text: <>{stale.map((s) => s.label).join(', ')} {stale.length === 1 ? "hasn't" : "haven't"} synced {stale[0]!.last_success_at ? `since ${relative(stale[0]!.last_success_at)}` : 'yet'}; numbers that depend on {stale.length === 1 ? 'it' : 'them'} may be behind. <Link className="link" to={path('schedules')}>Check sources</Link></> });
          return (
            <div className="space-y-6">
              {brief.length > 0 && <Briefing items={brief} />}
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <TrendStat label="Net worth" value={money(d.net_worth)} to="net-worth" values={h.map((x) => n(x.net_worth))}
                  change={prev ? n(d.net_worth) - n(prev.net_worth) : null} changeLabel={since} />
                <TrendStat label="Liquid assets" value={money(d.liquid_assets)} values={h.map((x) => n(x.liquid))} hint="Cash and daily-liquid investments"
                  change={prev ? n(d.liquid_assets) - n(prev.liquid) : null} changeLabel={since} />
                <TrendStat label="Liabilities" value={money(d.total_liabilities)} to="debts" values={h.map((x) => n(x.liabilities))} upIsGood={false} hint="Mortgages, loans and lines"
                  change={prev ? n(d.total_liabilities) - n(prev.liabilities) : null} changeLabel={since} />
                <TrendStat label={d.tax ? `${d.tax.year} tax position` : 'Tax position'} to="earnings"
                  value={d.tax ? <span className={taxNet < 0 ? 'text-negative' : 'text-positive'}>{money(Math.abs(taxNet))} <span className="text-sm font-normal text-muted">{taxNet < 0 ? 'due' : 'refund'}</span></span> : '—'}
                  values={taxTrend} change={taxPrev != null ? taxNet - taxPrev : null} changeLabel="vs the previous forecast"
                  hint={d.tax ? <>Federal {side(d.tax.federal_net)}{d.tax.state && <> · {d.tax.state} {side(d.tax.state_net)}</>} · <StatusBadge status={d.tax.status} /></> : <Link className="link" to={path('tax')}>Run a tax forecast</Link>} />
              </div>
              {(d.unvalued > 0 || d.issues.length > 0) && (
                <Notice tone="warning">
                  {d.unvalued > 0 && <>{d.unvalued} item(s) have no current value and are excluded from totals. </>}
                  {d.issues.slice(0, 2).map((i) => i.message).join(' ')}
                </Notice>
              )}
              {positions.length > 0 && (
                <div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
                  <div className="space-y-6 xl:col-span-2">
                    <PreOpen positions={positions} scopeLabel="your portfolio" />
                    <MarketsToday positions={positions} history={mh.data} />
                  </div>
                  <WhatsMoving news={news.data} />
                </div>
              )}
              <div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
                <div className="xl:col-span-2"><BalanceSheet d={d} history={h} /></div>
                <Card title="Needs you" subtitle={`${dueNow.length} due now · ${soon.length} in the next two weeks`} actions={<Link className="btn-ghost btn-sm" to={path('actions')}>All →</Link>}>
                  {dueNow.length + soon.length === 0 ? <p className="text-sm text-muted">Nothing due in the next two weeks.</p> : (
                    <div className="space-y-4">
                      {dueNow.length > 0 && <div><p className="eyebrow mb-1">Due now</p><ActionList items={dueNow} limit={6} /></div>}
                      {soon.length > 0 && <div><p className="eyebrow mb-1">Next two weeks</p><ActionList items={soon} limit={4} /></div>}
                    </div>
                  )}
                  {d.prompts.length > 0 && (
                    <details className="mt-4 border-t border-line pt-3 text-sm">
                      <summary className="cursor-pointer text-ink-soft">{d.prompts.length} thing{d.prompts.length === 1 ? '' : 's'} to raise with your advisors</summary>
                      <ul className="mt-2 list-disc space-y-1 pl-5 text-ink-soft">{d.prompts.map((p, i) => <li key={i}>{p.message}</li>)}</ul>
                    </details>
                  )}
                </Card>
              </div>
            </div>
          );
        }}
      </Query>
    </div>
  );
}

