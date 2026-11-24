<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Municipal tax portal (Edmunds WIPP): bills, balances and payments become installments and dated property-tax expenses. */
class PropertyTaxPortalTest extends TestCase
{
    use RefreshDatabase;

    private function q(int $y, array $quarters): array
    {
        $out = [];
        foreach ([1 => '02-01', 2 => '05-01', 3 => '08-01', 4 => '11-01'] as $n => $md) {
            [$amt, $bal, $int] = $quarters[$n] ?? [0, 0, 0];
            $out += ["qtr{$n}OrigBilled" => $amt, "qtr{$n}AdjBilled" => 0.0, "qtr{$n}PrnBal" => $bal, "qtr{$n}IntDue" => $int, "qtr{$n}DueDate" => $amt ? "{$y}-{$md}" : '1000-01-01'];
        }

        return ['NJTAX' => [$out]];
    }

    public function test_portal_bills_payments_and_overdue_quarter_are_filed_and_refreshed_daily(): void
    {
        $y = (int) now()->format('Y');
        $p = $y - 1;
        Http::fake(function (Request $r) use ($y, $p) {
            if (($r->header('x-wipp-id')[0] ?? '') !== '9999' || ! str_contains($r->header('User-Agent')[0] ?? '', 'McNuttLegacy')) {
                return Http::response(['message' => 'Forbidden'], 403);
            }
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/wippTaxes/00000077')) {
                return Http::response(['id' => '00000077', 'propertyInfo' => ['landValue' => 200000, 'imprValue' => 600000, 'netValue' => 800000.00, 'propertyClass' => ' 2 ',
                    'propertyLoc' => '1 EXAMPLE LANE   ', 'lastDatePaid' => "{$y}-08-07", 'taxSaleFlag' => 'N'],
                    'taxYears' => [
                        (string) $p => $this->q($p, [1 => [3000, 0, 0], 2 => [3000, 0, 0], 3 => [3500, 0, 0], 4 => [3500, 0, 0]]),
                        (string) $y => $this->q($y, [1 => [3200, 0, 0], 2 => [3200, 0, 0], 3 => [3300, 0, 0], 4 => [3300, 3300, 40.5]]),
                    ]]);
            }
            if (str_contains($r->url(), '/payments')) {
                return Http::response([
                    ['transactionId' => '1', 'amt' => 6780.00, 'paymentDate' => "{$y}-03-14"],   // last year's Q4 (late) + this year's Q1
                    ['transactionId' => '2', 'amt' => 3200.00, 'paymentDate' => "{$y}-05-08"],
                    ['transactionId' => '3', 'amt' => 3300.00, 'paymentDate' => "{$y}-08-07"],
                ]);
            }

            return Http::response(['message' => 'Not Found'], 404);
        });
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->json('data.id');
        $v = fn () => '"'.DB::table('properties')->where('id', $home)->value('edit_version').'"';
        $this->send('PATCH', $this->wsUrl($ws, "r/properties/{$home}"), ['tax_portal_url' => 'https://evil.example/view/wippTaxes/1?wippId=1'], ['If-Match' => $v()])->assertStatus(422);
        $this->send('PATCH', $this->wsUrl($ws, "r/properties/{$home}"), ['tax_portal_url' => 'https://wipp.edmundsgovtech.cloud/view/wippTaxes/00000077?wippId=9999'], ['If-Match' => $v()])->assertOk();

        $res = $this->send('POST', $this->wsUrl($ws, "properties/{$home}/tax-portal/sync"))->assertOk()->json('data');
        $this->assertSame([8, 8], [$res['installments'], $res['newly_paid'] + 1]);
        $this->assertSame([['year' => $y, 'quarter' => 4]], array_map(fn ($o) => array_intersect_key($o, ['year' => 1, 'quarter' => 1]), $res['overdue']));
        $inst = DB::table('property_tax_installments')->where('property_id', $home)->get()->keyBy(fn ($i) => $i->tax_year.'Q'.$i->quarter);
        $this->assertSame(["{$y}-03-14", "{$y}-03-14", "{$y}-05-08"], [$inst["{$p}Q4"]->paid_on, $inst["{$y}Q1"]->paid_on, $inst["{$y}Q2"]->paid_on], 'late Q4 is paid (and deductible) in the year it was paid');
        $this->assertSame(['billed', 'tax_portal'], [$inst["{$y}Q4"]->status, $inst["{$y}Q4"]->source]);
        $this->assertSame("{$p}-02-01", $inst["{$p}Q1"]->paid_on, 'older than the payment history: due date used');
        $this->assertEquals(80, (float) $res['interest_paid']);
        $this->assertEquals(13200, (float) DB::table('property_expenses')->where('property_id', $home)->where('category', 'property_tax')->whereBetween('incurred_on', ["{$y}-01-01", "{$y}-12-31"])->sum('amount'));
        $prop = DB::table('properties')->find($home);
        $this->assertEquals([13000, 800000, 'ok'], [(float) $prop->annual_property_tax, (float) $prop->assessed_total, $prop->tax_portal_status]);

        // Refreshing again adds nothing; the scheduled task runs as the member who refreshed it.
        $this->send('POST', $this->wsUrl($ws, "properties/{$home}/tax-portal/sync"))->assertOk();
        $this->assertSame(7, DB::table('property_expenses')->where('property_id', $home)->count());
        $this->artisan('legacy:tick property_taxes')->assertSuccessful();
        $this->artisan('legacy:tick property_taxes')->assertSuccessful();
        $jobs = app(\App\Jobs\JobService::class);
        $this->assertSame(1, DB::table('compute_jobs')->where('type', 'property.tax_portal')->where('status', 'queued')->count(), 'due portal queued once');
        while ($job = $jobs->claim('bulk')) {
            $jobs->execute($job, app(\App\Jobs\RunnerClient::class));
        }
        $this->assertSame(7, DB::table('property_expenses')->where('property_id', $home)->count());

        // Schedules lists the portal with each run's changes; editing sets the fire time and pausing stops the scheduler.
        $sched = $this->getJson($this->wsUrl($ws, 'schedules'))->assertOk()->json('data.tax_portals.0');
        $runs = collect($sched['runs']);
        $this->assertSame([$home, 24, '06:00', 3], [$sched['id'], $sched['interval_hours'], $sched['at'], $runs->count()]);
        $this->assertSame(['succeeded', 8], [$runs->firstWhere('trigger', 'scheduled')['status'], $runs->firstWhere('trigger', 'scheduled')['changes']['installments']]);
        $this->assertSame(1, $runs->where('trigger', 'manual')->filter(fn ($r) => ($r['changes']['newly_paid'] ?? 0) === 7)->count());
        $this->assertSame('06:00', now()->parse($sched['next_run_at'])->setTimezone('America/New_York')->format('H:i'));
        $this->send('PATCH', $this->wsUrl($ws, "schedules/tax-portals/{$home}"), ['interval_hours' => 48, 'at' => '07:30', 'paused' => true], ['If-Match' => '"1"'])->assertStatus(409);
        $res = $this->send('PATCH', $this->wsUrl($ws, "schedules/tax-portals/{$home}"), ['interval_hours' => 48, 'at' => '07:30', 'paused' => true], ['If-Match' => $v()])->assertOk()->json('data');
        $this->assertSame('07:30', now()->parse($res['next_run_at'])->setTimezone('America/New_York')->format('H:i'));
        DB::table('properties')->where('id', $home)->update(['tax_portal_next_at' => now()->subMinute()]);
        $this->artisan('legacy:tick property_taxes')->assertSuccessful();
        $this->assertSame(0, DB::table('compute_jobs')->where('type', 'property.tax_portal')->where('status', 'queued')->count(), 'paused');
        $this->assertSame([null, true], [$this->getJson($this->wsUrl($ws, 'schedules'))->json('data.tax_portals.0.next_run_at'), $this->getJson($this->wsUrl($ws, 'schedules'))->json('data.tax_portals.0.paused')]);
        $this->send('POST', $this->wsUrl($ws, "schedules/tax-portals/{$home}/run"))->assertStatus(202);
        $this->assertSame(1, DB::table('compute_jobs')->where('type', 'property.tax_portal')->where('status', 'queued')->count(), 'run now still works while paused');
        while ($job = $jobs->claim('bulk')) {
            $jobs->execute($job, app(\App\Jobs\RunnerClient::class));
        }

        // Paid by hand before the portal posts it: the payment stays, the overdue warning stops.
        $this->send('POST', $this->wsUrl($ws, "property-tax-installments/{$inst["{$y}Q4"]->id}/pay"), ['paid_on' => "{$y}-11-20", 'amount' => '3340.50'])->assertOk();
        $res = $this->send('POST', $this->wsUrl($ws, "properties/{$home}/tax-portal/sync"))->assertOk()->json('data');
        $q4 = DB::table('property_tax_installments')->find($inst["{$y}Q4"]->id);
        $this->assertSame([[], 'paid', "{$y}-11-20"], [$res['overdue'], $q4->status, $q4->paid_on]);
        $this->assertStringContainsString('does not show the payment yet', $q4->notes);
    }
}
