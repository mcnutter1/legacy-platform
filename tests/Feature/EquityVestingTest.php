<?php

namespace Tests\Feature;

use App\Services\EquityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EquityVestingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_time_tranches_vest_on_their_date_and_others_wait_for_a_decision(): void
    {
        Carbon::setTestNow('2026-06-15 14:00:00');
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $job = fn (?string $end) => $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp',
            'start_on' => '2024-01-01', 'end_on' => $end])->json('data.id');
        $grant = fn (string $type, string $jobId) => $this->send('POST', $this->wsUrl($ws, 'r/equity_grants'), ['scope_id' => $joint->id, 'person_id' => $person, 'employment_id' => $jobId,
            'company_name' => 'Example Corp', 'grant_type' => $type, 'grant_date' => '2024-01-01', 'units' => '400', 'status' => 'active'])->json('data.id');
        $tranche = fn (string $g, string $date, string $condition = 'time') => $this->send('POST', $this->wsUrl($ws, 'r/equity_tranches'), ['scope_id' => $joint->id, 'grant_id' => $g,
            'vest_date' => $date, 'units' => '100', 'condition' => $condition, 'status' => 'scheduled'])->json('data.id');
        $status = fn (string $id) => DB::table('equity_tranches')->where('id', $id)->value('status');

        $rsu = $grant('rsu', $job(null));
        [$past, $today, $future] = [$tranche($rsu, '2026-03-01'), $tranche($rsu, '2026-06-15'), $tranche($rsu, '2026-09-01')];
        $psu = $grant('psu', $job(null));
        $perf = $tranche($psu, '2026-01-01', 'performance');
        $left = $grant('rsu', $job('2026-02-15'));
        [$beforeEnd, $afterEnd] = [$tranche($left, '2026-02-01'), $tranche($left, '2026-05-01')];

        $this->artisan('legacy:tick equity_vesting')->assertSuccessful();
        $this->assertSame(['vested', 'vested', 'scheduled'], [$status($past), $status($today), $status($future)], 'vests on the vest date, not before');
        $this->assertSame('scheduled', $status($perf), 'performance conditions are confirmed by a person');
        $this->assertSame(['vested', 'scheduled'], [$status($beforeEnd), $status($afterEnd)], 'nothing vests after the job ended');
        $this->assertSame('active', DB::table('equity_grants')->where('id', $rsu)->value('status'));
        $this->assertTrue(DB::table('audit_events')->where('action', 'equity.tranches_vested')->where('subject_id', $rsu)->exists());

        // Idempotent: a second run changes nothing.
        $versions = DB::table('equity_tranches')->orderBy('id')->pluck('edit_version')->all();
        $this->artisan('legacy:tick equity_vesting')->assertSuccessful();
        $this->assertSame($versions, DB::table('equity_tranches')->orderBy('id')->pluck('edit_version')->all());

        // The undecided tranches are action items with a quick "vested / forfeited" decision.
        $items = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->where('kind', 'vest_confirm')->keyBy(fn ($i) => $i['record']['id']);
        $this->assertEqualsCanonicalizing([$perf, $afterEnd], $items->keys()->all());
        $this->assertStringContainsString('Performance condition', $items[$perf]['detail']);
        $this->assertStringContainsString('the job ended Feb 15, 2026', $items[$afterEnd]['detail']);
        $this->send('PATCH', $this->wsUrl($ws, "r/equity_tranches/{$afterEnd}"), ['status' => 'forfeited'], ['If-Match' => '1'])->assertOk();

        // Once nothing is left to vest, the grant is fully vested.
        Carbon::setTestNow('2026-09-01 09:00:00');
        $this->artisan('legacy:tick equity_vesting')->assertSuccessful();
        $this->assertSame(['vested', 'fully_vested', 'fully_vested'], [$status($future), DB::table('equity_grants')->where('id', $rsu)->value('status'),
            DB::table('equity_grants')->where('id', $left)->value('status')]);
        $this->assertSame('active', DB::table('equity_grants')->where('id', $psu)->value('status'));

        // Past valuations still count a tranche only from its vest date (net-worth history).
        $g = DB::table('equity_grants')->find($rsu);
        $tr = DB::table('equity_tranches')->where('grant_id', $rsu)->get();
        $this->assertSame('100', rtrim(rtrim(EquityService::grantValue($g, $tr, 10.0, '2026-04-01')['vested_units'], '0'), '.'));
        $this->assertSame('300', rtrim(rtrim(EquityService::grantValue($g, $tr, 10.0, '2026-09-01')['vested_units'], '0'), '.'));
    }

    public function test_regenerating_a_schedule_replaces_vested_tranches_instead_of_duplicating_them(): void
    {
        Carbon::setTestNow('2026-06-15 14:00:00');
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $g = $this->send('POST', $this->wsUrl($ws, 'r/equity_grants'), ['scope_id' => $joint->id, 'person_id' => $person, 'company_name' => 'Example Corp', 'grant_type' => 'rsu',
            'grant_date' => '2025-01-01', 'units' => '480', 'status' => 'active', 'vesting' => ['cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 3]])->json('data.id');

        $r = $this->send('POST', $this->wsUrl($ws, "equity/grants/{$g}/tranches"))->assertOk()->json('data');
        $this->assertSame(['tranches' => 13, 'vested' => 2], $r, 'Jan 1 and Apr 1, 2026 have passed and vest right away');
        $this->send('POST', $this->wsUrl($ws, "equity/grants/{$g}/tranches"))->assertOk();
        $this->assertSame(13, DB::table('equity_tranches')->where('grant_id', $g)->whereNull('archived_at')->count());
        $this->assertSame(2, DB::table('equity_tranches')->where('grant_id', $g)->where('status', 'vested')->count());
    }
}
