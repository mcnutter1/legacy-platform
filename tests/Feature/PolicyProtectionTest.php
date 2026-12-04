<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A policy's Protection view: each limit next to the home inventory, belongings and item values on record. */
class PolicyProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_homeowners_limits_are_set_against_systems_belongings_and_jewelry(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $d) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), ['scope_id' => $joint->id] + $d)->assertCreated()->json('data.id');
        $home = $post('properties', ['name' => 'Example Home', 'kind' => 'primary', 'living_area_sqft' => 3000]);
        $post('home_systems', ['property_id' => $home, 'kind' => 'furnace', 'name' => 'Example furnace', 'replacement_cost' => '9000']);
        $post('home_systems', ['property_id' => $home, 'kind' => 'refrigerator', 'name' => 'Example fridge', 'replacement_cost' => '6000']);
        $ring = $post('assets', ['name' => 'Example ring', 'kind' => 'jewelry', 'cost' => '12000', 'stored_at_property_id' => $home]);
        $post('assets', ['name' => 'Example sofa', 'kind' => 'furnishings', 'cost' => '4000', 'stored_at_property_id' => $home]);
        $val = $post('valuations', ['subject_type' => 'asset', 'subject_id' => $ring, 'purpose' => 'replacement', 'value' => '20000', 'as_of' => '2025-06-01', 'method' => 'appraisal']);
        DB::table('valuations')->where('id', $val)->update(['status' => 'accepted']);

        $ho = $post('insurance_policies', ['name' => 'Example Homeowners', 'kind' => 'homeowners']);
        foreach (['Dwelling' => '600000', 'Other Structures' => '60000', 'Personal Property' => '50000', 'Loss of Use' => '120000', 'Liability to Others' => '300000'] as $c => $l) {
            $post('policy_coverages', ['policy_id' => $ho, 'coverage' => $c, 'limit_amount' => $l, 'subject_type' => 'property', 'subject_id' => $home]);
        }

        $d = $this->getJson($this->wsUrl($ws, "insurance/policies/{$ho}/protection"))->assertOk()->json('data');
        $s = $d['subjects'][0];
        $rows = collect($s['rows'])->keyBy('key');
        $this->assertSame(['property', $home, 'Example Home'], [$s['type'], $s['id'], $s['name']]);
        $this->assertSame(['600000.00', '9000.00', 'info'], [$rows['dwelling']['limit'], $rows['dwelling']['recorded'], $rows['dwelling']['status']]);
        $this->assertSame('real-estate/'.$home.'?tab=systems&system='.DB::table('home_systems')->where('name', 'Example furnace')->value('id'), $rows['dwelling']['items'][0]['link']);
        // Contents: fridge 6,000 + ring 20,000 (replacement appraisal beats cost) + sofa 4,000 = 30,000 of 50,000.
        $this->assertSame(['30000.00', 60, 'tight'], [$rows['contents']['recorded'], $rows['contents']['share_pct'], $rows['contents']['status']]);
        $this->assertSame(['Example ring', 'replacement appraisal', "assets/{$ring}"], [$rows['contents']['items'][0]['name'], $rows['contents']['items'][0]['basis'], $rows['contents']['items'][0]['link']]);
        // The unscheduled ring is over the typical jewelry theft sub-limit.
        $this->assertSame(['1500.00', true, '20000.00', 'short'], [$rows['jewelry']['limit'], $rows['jewelry']['limit_estimated'], $rows['jewelry']['recorded'], $rows['jewelry']['status']]);
        $this->assertSame(['info', 'info'], [$rows['other_structures']['status'], $rows['loss_of_use']['status']]);
        $this->assertStringContainsString('20% of the dwelling limit', $rows['loss_of_use']['note']);
        $this->assertSame('300000.00', $rows['liability']['limit']);

        // Scheduling the ring on a valuables policy takes it out of the sub-limit row; the valuables policy compares its value.
        $jw = $post('insurance_policies', ['name' => 'Example Valuables', 'kind' => 'valuable_articles']);
        $post('policy_coverages', ['policy_id' => $jw, 'coverage' => 'Scheduled jewelry', 'limit_amount' => '15000', 'subject_type' => 'asset', 'subject_id' => $ring]);
        $rows = collect($this->getJson($this->wsUrl($ws, "insurance/policies/{$ho}/protection"))->json('data.subjects.0.rows'))->keyBy('key');
        $this->assertFalse($rows->has('jewelry'));
        $item = $this->getJson($this->wsUrl($ws, "insurance/policies/{$jw}/protection"))->assertOk()->json('data.subjects.0');
        $this->assertSame(['asset', 'Example ring', '15000.00', '20000.00', 'short'], [$item['type'], $item['name'], $item['rows'][0]['limit'], $item['rows'][0]['recorded'], $item['rows'][0]['status']]);

        $this->getJson($this->wsUrl($ws, 'insurance/policies/01ARZ3NDEKTSV4RRFFQ69G5FAV/protection'))->assertStatus(404);
    }
}
