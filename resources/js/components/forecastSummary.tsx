import { Link } from 'react-router';
import { useResourceList, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Stat } from './ui';
import { defaultConfig, effectiveConfig, simulate, stats, type ForecastConfig, type Seed } from '../lib/forecast';
import { money } from '../lib/format';

/** The primary Forecasting scenario at a glance, and whether it reflects this retirement plan. */
export function ForecastSummary({ scenarioId }: { scenarioId?: string | null }) {
  const { path } = useWorkspace();
  const seed = useWsQuery<Seed>(['forecast-seed'], 'planning/forecast/seed');
  const list = useResourceList('forecast_scenarios', { limit: 50 });
  const s = seed.data;
  const sc = list.data?.data.find((x) => x.is_primary) ?? list.data?.data[0];
  if (!s || !list.data) return null;
  if (!sc) {
    return (
      <Card title="Forecasting" subtitle="Net worth year by year with your actual pay, spending, debts, homes and equity">
        <p className="text-sm text-ink-soft">Start a forecast from this plan's ages, Social Security and events, then try home sales, college, windfalls and more on a draggable timeline.</p>
        <Link className="btn-secondary btn-sm mt-3" to={path('forecasting')}>Build a forecast</Link>
      </Card>
    );
  }
  const cfg = effectiveConfig(s, { ...defaultConfig(s), ...(sc.config as Partial<ForecastConfig>) });
  const res = simulate(s, cfg);
  const st = stats(s, cfg, res);
  const synced = cfg.retirement_sync && (!scenarioId || cfg.retirement_sync.scenario_id === scenarioId);
  const current = synced && s.retirement && cfg.retirement_sync!.updated_at === s.retirement.updated_at;
  return (
    <Card title={`Forecasting: ${String(sc.name)}`} subtitle={synced ? (current ? 'Builds on this plan and follows it as it changes' : 'Uses an earlier version of this plan (it stopped following the plan)') : 'Not linked to this plan; turn on “Follow my retirement plan” in its assumptions'}
      actions={<Link className="btn-secondary btn-sm" to={path('forecasting')}>Open Forecasting</Link>}>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Investable at retirement" value={st.nwAtRetirement != null ? money(st.nwAtRetirement, { compact: true }) : '\u2014'} hint={res.retireYear ? `Start of ${res.retireYear}` : undefined} />
        <Stat label="Net worth at end" value={money(st.nwEnd, { compact: true })} tone={st.nwEnd < 0 ? 'negative' : 'neutral'} hint={String(st.endYear)} />
        <Stat label="Runs short" value={st.firstShortfall ? String(st.firstShortfall) : 'Never'} tone={st.firstShortfall ? 'negative' : 'positive'} />
        <Stat label="Life events" value={String(cfg.events.length)} hint="Homes, college, windfalls, equity and more" />
      </div>
      <p className="mt-2 text-xs text-muted">Forecasting is the quick, drag-to-explore view (simple tax rates); this page's projection computes taxes year by year.</p>
    </Card>
  );
}
