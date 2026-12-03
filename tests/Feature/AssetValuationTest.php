<?php

namespace Tests\Feature;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use App\Services\Valuation\AssetCurves;
use App\Services\Valuation\AssetValuer;
use App\Services\Valuation\BedrockValuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Asset valuation engine: baseline curves, AI estimates (faked), precedence, privacy, projections, forecast and estate. */
class AssetValuationTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> what the fake valuer was sent */
    private array $sent = [];

    private ?array $answer = ['value' => 61000.0, 'low' => 55000.0, 'high' => 66000.0, 'annual_rate' => -0.11, 'confidence' => 0.7, 'rationale' => 'Example rationale.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 3));
        config(['legacy.asset_valuation.ai_enabled' => true]);
        $test = $this;
        $this->app->instance(AssetValuer::class, new class($test) implements AssetValuer
        {
            public function __construct(private readonly AssetValuationTest $t) {}

            public function available(): bool
            {
                return (bool) config('legacy.asset_valuation.ai_enabled');
            }

            public function name(): string
            {
                return 'bedrock:example-model';
            }

            public function estimate(array $facts): ?array
            {
                return $this->t->record($facts);
            }
        });
    }

    public function record(array $facts): ?array
    {
        $this->sent[] = $facts;

        return $this->answer;
    }

    private function work(): void
    {
        $jobs = app(JobService::class);
        foreach (['interactive', 'bulk'] as $q) {
            while ($job = $jobs->claim($q)) {
                $jobs->execute($job, app(RunnerClient::class));
            }
        }
    }

    private function setup2(): array
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $add = fn (array $a) => $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'status' => 'owned'] + $a)->assertCreated()->json('data');

        return [$ws, $joint, $add];
    }

    public function test_baseline_curves_depreciate_cars_and_appreciate_valuables(): void
    {
        $car = AssetCurves::baseline('vehicle', '50000', '2024-12-03', '2026-12-03');
        $this->assertEqualsWithDelta(34000, (float) $car['value'], 15, '−20% the first year, then −15%');
        $this->assertSame('5000.00', AssetCurves::baseline('vehicle', '50000', '2000-01-01', '2026-12-03')['value'], 'never below 10% of cost');
        $bag = AssetCurves::baseline('handbag', '10000', '2025-12-03', '2026-12-03');
        $this->assertEqualsWithDelta(8000, (float) $bag['value'], 5, 'retail markup lost in the first year');
        $this->assertSame('10000.00', AssetCurves::baseline('jewelry', '10000', null)['value'], 'no purchase date: cost stands');
        $this->assertNull(AssetCurves::baseline('business_interest', '10000', '2020-01-01'));
        $p = AssetCurves::project(10000, 0.05, 2);
        $this->assertSame([10000.0, 10500.0, 11025.0], array_column($p, 'value'));
    }

    public function test_ai_estimate_is_accepted_sets_the_rate_and_sends_no_identifying_details(): void
    {
        [$ws, , $add] = $this->setup2();
        $car = $add(['name' => 'Example family car', 'kind' => 'vehicle', 'make' => 'Example Motors', 'model' => 'Roadster', 'model_year' => 2022, 'cost' => '70000',
            'acquired_on' => '2022-05-01', 'serial_number' => '1HGCM82633A004352', 'license_plate' => 'EXMPL1', 'location' => 'Example garage', 'odometer' => 21000,
            'description' => 'Example private note']);
        $before = $this->getJson($this->wsUrl($ws, "assets/{$car['id']}/value"))->assertOk()->json('data');
        $this->assertSame(['baseline', 'default', -0.15], [$before['basis'], $before['rate']['source'], $before['rate']['rate']]);

        $this->send('POST', $this->wsUrl($ws, "assets/{$car['id']}/revalue"))->assertStatus(202);
        $this->work();

        $sent = json_encode($this->sent);
        foreach (['Example family car', '1HGCM82633A004352', 'EXMPL1', 'Example garage', 'Example private note', $ws->id] as $secret) {
            $this->assertStringNotContainsString($secret, $sent, "{$secret} must not leave the system");
        }
        $this->assertSame(['vehicle', 'Example Motors', 'Roadster', 2022, 70000.0, '2022-05', 21000], [$this->sent[0]['kind'], $this->sent[0]['Make'], $this->sent[0]['Model'],
            $this->sent[0]['Year'], $this->sent[0]['purchase price (USD)'], $this->sent[0]['purchased'], $this->sent[0]['Odometer (miles)']]);

        $v = $this->getJson($this->wsUrl($ws, "assets/{$car['id']}/value"))->assertOk()->json('data');
        $this->assertSame(['61000.0000', 'ai_estimate', '55000.0000', '66000.0000', 'ai', -0.11, 'Example rationale.'],
            [$v['value'], $v['basis'], $v['low'], $v['high'], $v['rate']['source'], $v['rate']['rate'], $v['rationale']]);
        $this->assertCount(21, $v['projection']);
        $this->assertEqualsWithDelta(61000 * 0.89, $v['projection'][1]['value'], 0.01);
        $this->assertNotSame('Example rationale.', DB::table('valuations')->where('subject_id', $car['id'])->value('rationale'), 'rationale sealed at rest');

        // It flows into net worth like any accepted valuation.
        $item = collect($this->getJson($this->wsUrl($ws, 'net-worth'))->assertOk()->json('data.categories'))->flatMap(fn ($c) => $c['items'])->firstWhere('id', $car['id']);
        $this->assertEquals(61000, (float) $item['value']);
    }

    public function test_recent_appraisal_and_owner_rate_take_precedence(): void
    {
        [$ws, $joint, $add] = $this->setup2();
        $ring = $add(['name' => 'Example ring', 'kind' => 'jewelry', 'make' => 'Example Jeweler', 'materials' => 'Platinum, 1.5 ct diamond', 'cost' => '20000']);
        $id = $this->send('POST', $this->wsUrl($ws, 'r/valuations'), ['scope_id' => $joint->id, 'subject_type' => 'asset', 'subject_id' => $ring['id'], 'purpose' => 'market',
            'value' => '24000', 'as_of' => '2026-06-01', 'method' => 'appraisal'])->assertCreated()->json('data.id');
        DB::table('valuations')->where('id', $id)->update(['status' => 'accepted']);
        $this->send('PUT', $this->wsUrl($ws, "assets/{$ring['id']}/value-rate"), ['rate' => 0.025, 'note' => 'Platinum prices'])->assertOk();

        $this->send('POST', $this->wsUrl($ws, "assets/{$ring['id']}/revalue"))->assertStatus(202);
        $this->work();

        $v = $this->getJson($this->wsUrl($ws, "assets/{$ring['id']}/value"))->assertOk()->json('data');
        $this->assertSame(['24000.0000', 'appraisal'], [$v['value'], $v['basis']], 'the appraisal stands');
        $this->assertSame(['owner', 0.025], [$v['rate']['source'], $v['rate']['rate']], "the owner's rate is kept");
        $this->assertSame('61000.0000', $v['proposed']['value']);

        $this->send('POST', $this->wsUrl($ws, "assets/{$ring['id']}/valuations/{$v['proposed']['id']}/accept"))->assertOk();
        $this->assertSame('ai_estimate', $this->getJson($this->wsUrl($ws, "assets/{$ring['id']}/value"))->json('data.basis'));
        $this->send('PUT', $this->wsUrl($ws, "assets/{$ring['id']}/value-rate"), ['rate' => 0.9])->assertStatus(422);
    }

    public function test_thin_details_and_disabled_ai_are_reported_not_guessed(): void
    {
        [$ws, , $add] = $this->setup2();
        $bag = $add(['name' => 'Example bag', 'kind' => 'handbag', 'cost' => '3000']);
        $this->answer = null;
        $this->send('POST', $this->wsUrl($ws, "assets/{$bag['id']}/revalue"))->assertStatus(202);
        $this->work();
        $v = $this->getJson($this->wsUrl($ws, "assets/{$bag['id']}/value"))->json('data');
        $this->assertSame(['baseline', 'Add the make, model, year or materials so it can be valued.'], [$v['basis'], $v['ai']['error']]);
        $this->assertSame(0, DB::table('valuations')->where('subject_id', $bag['id'])->count());

        config(['legacy.asset_valuation.ai_enabled' => false]);
        $this->sent = [];
        $this->artisan('legacy:tick asset_values')->assertSuccessful();
        $this->work();
        $this->assertSame([], $this->sent);
    }

    public function test_monthly_tick_values_due_assets_once(): void
    {
        [$ws, , $add] = $this->setup2();
        $add(['name' => 'Example boat', 'kind' => 'boat', 'make' => 'Example Marine', 'model' => '25', 'model_year' => 2025, 'cost' => '90000']);
        $add(['name' => 'Example fund', 'kind' => 'private_fund', 'cost' => '50000']);
        $this->artisan('legacy:tick asset_values')->assertSuccessful();
        $this->work();
        $this->assertCount(1, $this->sent, 'only kinds the engine values');
        $this->artisan('legacy:tick asset_values')->assertSuccessful();
        $this->work();
        $this->assertCount(1, $this->sent, 'not again within 30 days');
        $this->travel(31)->days();
        $this->artisan('legacy:tick asset_values')->assertSuccessful();
        $this->work();
        $this->assertCount(2, $this->sent);
    }

    public function test_assets_join_the_forecast_with_their_own_rates(): void
    {
        [$ws, , $add] = $this->setup2();
        $ring = $add(['name' => 'Example ring', 'kind' => 'jewelry', 'cost' => '10000']);
        $car = $add(['name' => 'Example car', 'kind' => 'vehicle', 'cost' => '40000', 'acquired_on' => '2025-12-03']);
        $add(['name' => 'Example receivable', 'kind' => 'receivable', 'cost' => '5000']);
        $this->send('PUT', $this->wsUrl($ws, "assets/{$ring['id']}/value-rate"), ['rate' => 0.04])->assertOk();
        $seed = collect($this->getJson($this->wsUrl($ws, 'planning/forecast/seed'))->assertOk()->json('data.property'))->keyBy('id');
        $this->assertSame(['personal', 10000, 0.04], [$seed[$ring['id']]['class'], (int) $seed[$ring['id']]['balance'], $seed[$ring['id']]['growth']]);
        $this->assertSame(['vehicle', -0.15], [$seed[$car['id']]['class'], $seed[$car['id']]['growth']]);
        $this->assertEqualsWithDelta(32000, $seed[$car['id']]['balance'], 10, 'baseline value one year on');
        $this->assertCount(2, $seed->filter(fn ($p) => in_array($p['class'], ['vehicle', 'personal'], true)));
    }

    public function test_model_answers_are_validated(): void
    {
        $ok = ['can_value' => true, 'value' => 100, 'low' => 80, 'high' => 120, 'annual_rate' => -0.1, 'confidence' => 0.5, 'rationale' => '<b>Fine</b>'];
        $this->assertSame('Fine', BedrockValuer::validate($ok)['rationale']);
        $this->assertNull(BedrockValuer::validate(['can_value' => false] + $ok));
        $this->assertSame(100.0, BedrockValuer::fromContent([['toolUse' => ['name' => 'record_valuation', 'input' => $ok]]])['value']);
        $this->assertSame(100.0, BedrockValuer::fromContent([['text' => 'Here it is: '.json_encode($ok).' done']])['value'], 'JSON in text is accepted');
        foreach ([['low' => 150], ['high' => 90], ['high' => 1000], ['annual_rate' => 2], ['value' => -5], ['confidence' => 3], ['value' => 'lots']] as $bad) {
            try {
                BedrockValuer::validate($bad + $ok);
                $this->fail('accepted '.json_encode($bad));
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\RuntimeException::class);
        BedrockValuer::fromContent([['text' => 'no idea']]);
    }
}
