<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Permanent life cash value: recorded history, a linked account (e.g. from Monarch) and counting it once in net worth. */
class InsuranceCashValueTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_value_from_history_or_linked_account_is_counted_once(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23'));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data.id');
        $pol = $post('insurance_policies', ['name' => 'Example whole life', 'kind' => 'permanent_life', 'face_amount' => '1000000', 'status' => 'active']);
        $post('policy_values', ['policy_id' => $pol, 'as_of' => '2026-06-30', 'cash_value' => '50000', 'surrender_value' => '45000']);
        $nw = fn () => collect($this->getJson($this->wsUrl($ws, 'net-worth'))->assertOk()->json('data.categories'))->flatMap(fn ($c) => $c['items']);

        $item = $nw()->firstWhere('type', 'policy');
        $this->assertSame(['45000.00', 'surrender value on file'], [$item['value'], $item['method']]);

        // Linking the account that reports the policy (synced from Monarch): the newer balance wins and the account isn't counted again.
        $acct = $post('accounts', ['name' => 'Example Life (Monarch)', 'kind' => 'other']);
        DB::table('balance_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $acct,
            'as_of' => '2026-11-20', 'balance' => '52000', 'source' => 'monarch', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertCount(1, $nw()->where('type', 'account')->where('id', $acct), 'before linking, it is an ordinary account');
        $v = (int) DB::table('insurance_policies')->where('id', $pol)->value('edit_version');
        $this->send('PATCH', $this->wsUrl($ws, "r/insurance_policies/{$pol}"), ['account_id' => $acct], ['If-Match' => "\"{$v}\""])->assertOk();

        $items = $nw();
        $this->assertCount(0, $items->where('type', 'account')->where('id', $acct));
        $this->assertSame(['52000.00', '2026-11-20'], [$items->firstWhere('type', 'policy')['value'], $items->firstWhere('type', 'policy')['as_of']]);

        $p = $this->getJson($this->wsUrl($ws, "insurance/policies/{$pol}"))->assertOk()->json('data');
        $this->assertSame(['account', 2], [$p['cash']['source'], count($p['cash_history'])]);
    }
}
