<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Home › Upcoming: vests, paydays, loan payments, stays and birthdays that need no action. */
class UpcomingTest extends TestCase
{
    use RefreshDatabase;

    public function test_upcoming_lists_informational_events_in_date_order(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 09:00'));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data.id');
        $alex = $post('persons', ['display_name' => 'Alex Example', 'birth_date' => '1980-12-01']);
        $grant = $post('equity_grants', ['person_id' => $alex, 'company_name' => 'Example Co', 'grant_type' => 'rsu', 'grant_date' => '2025-01-01', 'units' => '400']);
        $post('equity_tranches', ['grant_id' => $grant, 'vest_date' => '2026-12-15', 'units' => '100', 'status' => 'scheduled']);
        $post('equity_tranches', ['grant_id' => $grant, 'vest_date' => '2027-06-15', 'units' => '100', 'status' => 'scheduled']);
        $job = $post('employments', ['person_id' => $alex, 'employer_name' => 'Example Corp', 'pay_frequency' => 'biweekly']);
        $post('payroll_snapshots', ['employment_id' => $job, 'person_id' => $alex, 'pay_date' => '2026-11-13', 'run_kind' => 'regular', 'gross' => '5000', 'net' => '3500', 'current' => ['gross' => '5000']]);
        $post('liabilities', ['name' => 'Example Mortgage', 'kind' => 'mortgage', 'current_balance' => '300000', 'payment_amount' => '2000', 'escrow_amount' => '500',
            'payment_frequency' => 'monthly', 'first_payment_on' => '2020-02-01', 'status' => 'active']);
        $shore = $post('properties', ['name' => 'Example Shore', 'kind' => 'rental_str']);
        $post('property_stays', ['property_id' => $shore, 'check_in' => '2026-11-27', 'check_out' => '2026-11-30', 'kind' => 'guest', 'payout' => '900']);

        $items = $this->getJson($this->wsUrl($ws, 'home'))->assertOk()->json('data.upcoming');
        $this->assertSame([['2026-11-27', 'payday'], ['2026-11-27', 'stay'], ['2026-12-01', 'birthday'], ['2026-12-01', 'payment'], ['2026-12-15', 'vest']],
            array_map(fn ($i) => [$i['date'], $i['kind']], $items));
        $this->assertSame(['3500.00', '2500.00', 'Turns 46'], [$items[0]['amount'], $items[3]['amount'], $items[2]['detail']]);
    }
}
