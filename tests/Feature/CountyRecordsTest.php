<?php

namespace Tests\Feature;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use App\Support\Dec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Monmouth tax-board record card + County Clerk OPRS index, parsed from fictional fixtures. */
class CountyRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const CARD = <<<'HTML'
<table><tr><td nowrap> <font size=2 face=verdana color=BLACK> Taxes: </font> </td> <td nowrap> <font size=2 face=verdana color=FIREBRICK> 20100.50 / 20400.75 </font> </td></tr></table>
<table><tr> <td bgcolor=#3055A3 align=center> <font color=WHITE face=verdana size=2> Sr1a </td> <td> <font> Date </td> <td>Book</td><td>Page</td><td>Price</td><td>NU#</td><td>Ratio</td><td>Grantee</td> </tr>
<tr> <td nowrap> <font> <a href="sr.cgi?x=1"> More Info </a> </font> </td> <td nowrap> <font> 06/14/19 </font> </td> <td nowrap> <font> 9100 </font> </td> <td nowrap> <font> 77 </font> </td> <td nowrap> <font> 690000 </font> </td> <td nowrap> <font> </font> </td> <td nowrap> <font> 92.10 </font> </td> <td nowrap> <font> EXAMPLE, ALEX &amp; EXAMPLE, JORDAN </font> </td> </tr>
<tr> <td nowrap> <font> <a href="sr.cgi?x=2"> More Info </a> </font> </td> <td nowrap> <font> 03/01/12 </font> </td> <td nowrap> <font> 8800 </font> </td> <td nowrap> <font> 12 </font> </td> <td nowrap> <font> 1 </font> </td> <td nowrap> <font> 10 </font> </td> <td nowrap> <font> 0.01 </font> </td> <td nowrap> <font> SAMPLE BUILDER LLC </font> </td> </tr></table>
<table><tr><td colspan=8> <font> TAX-LIST-HISTORY </font> </td></tr>
<tr><td>Year</td><td>Property Location</td><td>Land/Imp/Tot</td><td>Exemption</td><td>Assessed</td><td>Property Class</td></tr>
<tr> <td nowrap> <font>2026</font> </td> <td nowrap><font> &nbsp &nbsp 12 EXAMPLE LANE </font> </td> <td align=right><font> 300000 </font> </td> <td align=right><font> 0 &nbsp</font> </td> <td align=right><font> 900000 </font> </td> <td align=center><font> 2 </font> </td> </tr>
<tr> <td>&nbsp</td> <td>&nbsp</td> <td align=right><font> 600000 </font> </td> <td>&nbsp</td> <td>&nbsp</td> </tr>
<tr> <td>&nbsp</td> <td>&nbsp</td> <td align=right><font> 900000 </font> </td> <td>&nbsp</td> <td>&nbsp</td> </tr>
<tr> <td nowrap> <a href="javascript:taxlist_win(2025);">2025</a> </td> <td nowrap><font> 12 EXAMPLE LANE </font> </td> <td align=right><font> 280000 </font> </td> <td align=right><font> 0 </font> </td> <td align=right><font> 850000 </font> </td> <td align=center><font> 2 </font> </td> </tr>
<tr> <td>&nbsp</td> <td>&nbsp</td> <td align=right><font> 570000 </font> </td> </tr> <tr> <td>&nbsp</td> <td>&nbsp</td> <td align=right><font> 850000 </font> </td> </tr>
</table>
HTML;

    private const OPRS_HOME = '<form><input type="hidden" name="__VIEWSTATE" id="__VIEWSTATE" value="vs1" /><input type="hidden" name="__EVENTVALIDATION" id="__EVENTVALIDATION" value="ev1" /></form>';

    private const OPRS_RESULT = '<table><tr class="itemstyle"><td>DEEDS From 10/01/1996 to Present</td><td> SAMPLE BUILDER LLC </td><td> EXAMPLE ALEX </td><td width="100">2019055501</td><td> 7/2/2019 </td><td>EXAMPLE TOWN</td><td>7</td><td>2</td><td>OR-9100</td><td>77</td><td><input type="image" /></td></tr>'
        .'<tr class="altitemstyle"><td>DEEDS From 10/01/1996 to Present</td><td> SAMPLE BUILDER LLC </td><td> EXAMPLE JORDAN </td><td width="100">2019055501</td><td> 7/2/2019 </td><td>EXAMPLE TOWN</td><td>7</td><td>2</td><td>OR-9100</td><td>77</td><td></td></tr></table>';

    public function test_card_history_taxes_sales_and_oprs_index_are_imported(): void
    {
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'tax1.co.monmouth.nj.us/cgi-bin/m4.cgi')) {
                return Http::response(self::CARD);
            }
            if (str_contains($r->url(), 'oprs.co.monmouth.nj.us')) {
                if ($r->method() === 'GET') {
                    return Http::response(self::OPRS_HOME);
                }
                $d = $r->data();

                return Http::response(($d['ctl00$ContentPlaceHolder1$txtBookNumberTab3'] ?? '') === '9100' && ($d['__VIEWSTATE'] ?? '') === 'vs1' ? self::OPRS_RESULT : '<p>No results found</p>');
            }

            return Http::response('', 404);
        });
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $id = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Home', 'kind' => 'primary'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "properties/{$id}/county-records"))->assertStatus(422);
        DB::table('properties')->where('id', $id)->update(['county' => 'Monmouth', 'mun_code' => '1351', 'block' => '7', 'lot' => '2']);
        $this->send('POST', $this->wsUrl($ws, "properties/{$id}/county-records"))->assertStatus(202);
        $jobs = app(JobService::class);
        while ($job = $jobs->claim('bulk')) {
            $jobs->execute($job, app(RunnerClient::class));
        }
        $this->assertSame('succeeded', DB::table('compute_jobs')->value('status'), (string) DB::table('compute_jobs')->value('error'));

        $y = (int) now()->format('Y');
        $years = DB::table('property_tax_years')->where('property_id', $id)->orderBy('tax_year')->get()->keyBy('tax_year');
        $this->assertEquals([850000, 900000, 600000], [(float) $years[2025]->assessed_total, (float) $years[2026]->assessed_total, (float) $years[2026]->assessed_improvement]);
        $this->assertSame('county_card', $years[2026]->source);
        $this->assertEquals(20400.75, (float) $years[$y]->tax_amount);

        $deeds = DB::table('recorded_instruments')->where('property_id', $id)->orderBy('recorded_on')->get();
        $this->assertCount(2, $deeds);
        $this->assertStringContainsString('NU code 10', $deeds[0]->notes);
        $d = $deeds[1];
        $this->assertSame(['9100', '77', '2019055501', '2019-07-02', 'deed'], [$d->book, $d->page, $d->instrument_number, $d->recorded_on, $d->kind]);
        $this->assertEquals(690000, (float) $d->consideration);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'tax1.co.monmouth.nj.us') && str_starts_with($r->header('User-Agent')[0] ?? '', 'McNuttLegacy/'));

        // Re-running enriches in place; nothing duplicates.
        $this->send('POST', $this->wsUrl($ws, "properties/{$id}/county-records"))->assertStatus(202);
        while ($job = $jobs->claim('bulk')) {
            $jobs->execute($job, app(RunnerClient::class));
        }
        $this->assertSame([2, 2], [DB::table('recorded_instruments')->count(), DB::table('property_tax_years')->where('property_id', $id)->whereIn('tax_year', [2025, 2026])->count()]);
    }

    private const OCEAN_SEARCH = '<form><input type="hidden" name="__VIEWSTATE" id="__VIEWSTATE" value="ovs" /><input type="hidden" name="__EVENTVALIDATION" id="__EVENTVALIDATION" value="oev" /></form>';

    private const OCEAN_RESULTS = '<table><tr><td align="center">INFO</td><td>MUNI</td><td>BLOCK</td><td>LOT</td><td>QUAL</td><td>LOCATION</td><td>PROP CLS</td></tr>'
        .'<tr><td><a href=frmTaxBoardTaxListDetail.aspx?ID=11111111-2222-3333-4444-555555555555 TARGET="_blank"><img src="a.jpg"></a></td><td>EXMPL</td><td>40</td><td>7</td><td>C0001</td><td>12 EXAMPLE AVE</td><td>2</td></tr>'
        .'<tr><td><a href=frmTaxBoardTaxListDetail.aspx?ID=AAAAAAAA-2222-3333-4444-555555555555 TARGET="_blank"><img src="a.jpg"></a></td><td>EXMPL</td><td>40</td><td>7</td><td>n/a</td><td>12 EXAMPLE AVE</td><td>2</td></tr></table>';

    private const OCEAN_DETAIL = '<table><tr><td>Tax List Details - Current Year</td></tr>'
        .'<tr><td>Municipality:</td><td>Exmpl</td><td>Deed date:</td><td>5/1/2021</td></tr><tr><td>Block / Lot:</td><td>40 / 7</td><td>Qual:</td><td>n/a</td></tr>'
        .'<tr><td>Mailing address:</td><td>12 EXAMPLE AVENUE</td><td></td><td></td></tr><tr><td>Prop class:</td><td>2</td><td>Land val:</td><td>200,000</td></tr>'
        .'<tr><td>Bldg desc:</td><td>1SF</td><td>Improvement val:</td><td>150,000</td></tr><tr><td>Year blt:</td><td>1970</td><td>Net value:</td><td>350,000</td></tr>'
        .'<tr><td>Book/page:</td><td>18000/12</td><td>Last yr taxes:</td><td>9100.25</td></tr><tr><td>Sale price:</td><td>600,000</td><td>Prev block:</td><td>00040</td></tr>'
        .'<tr><td>Assessment History</td></tr><tr><td>Year</td><td>Prop cls</td><td>Land Value</td><td>Imprv Val</td><td>Net Val</td></tr>'
        .'<tr><td>2025</td><td>2</td><td>200,000</td><td>150,000</td><td>350,000</td></tr><tr><td>2024</td><td>2</td><td>200,000</td><td>140,000</td><td>340,000</td></tr>'
        .'<tr><td>Property Details</td></tr><tr><td>SFLA:</td><td>1500</td><td># bedrooms:</td><td>3</td></tr>'
        .'<tr><td>Sale History</td></tr><tr><td>Prop loc:</td><td>12 EXAMPLE AVE</td><td>Assessment total</td><td>100000</td></tr><tr><td>Book/page:</td><td>9000/55</td><td>Deed date:</td><td>3/2/2001</td></tr>'
        .'<tr><td>Sales price:</td><td>150,000</td><td>Rec date:</td><td>3/9/2001</td></tr><tr><td>&nbsp</td></tr>'
        .'<tr><td>Prop loc:</td><td>12 EXAMPLE AVE</td><td>Assessment total</td><td>340000</td></tr><tr><td>Book/page:</td><td>18000/12</td><td>Deed date:</td><td>5/1/2021</td></tr>'
        .'<tr><td>Sales price:</td><td>600,000</td><td>Rec date:</td><td>5/4/2021</td></tr></table>';

    public function test_ocean_tax_list_history_sales_and_details_are_imported_without_overwriting_bills(): void
    {
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'tax.co.ocean.nj.us/frmTaxBoardTaxListSearch')) {
                $d = $r->data();

                return Http::response($r->method() === 'GET' ? self::OCEAN_SEARCH
                    : (($d['ctl00$MainContent$cmbDistrict'] ?? '') === '6' && ($d['__VIEWSTATE'] ?? '') === 'ovs' && ($d['ctl00$MainContent$txtBlock'] ?? '') === '40' ? self::OCEAN_RESULTS : '<table></table>'));
            }
            if (str_contains($r->url(), 'tax.co.ocean.nj.us/frmTaxBoardTaxListDetail?ID=AAAAAAAA-2222-3333-4444-555555555555')) {
                return Http::response(self::OCEAN_DETAIL);
            }

            return Http::response('', 404);
        });
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $id = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Shore', 'kind' => 'second_home'])->json('data.id');
        DB::table('properties')->where('id', $id)->update(['county' => 'Ocean', 'mun_code' => '1506', 'block' => '40', 'lot' => '7', 'year_built' => 1968]);
        $this->send('POST', $this->wsUrl($ws, 'r/property_tax_years'), ['scope_id' => $joint->id, 'property_id' => $id, 'tax_year' => 2025, 'tax_amount' => '9000'])->assertCreated();
        DB::table('property_tax_years')->update(['source' => 'tax_bill']);
        $this->send('POST', $this->wsUrl($ws, 'r/recorded_instruments'), ['scope_id' => $joint->id, 'property_id' => $id, 'kind' => 'deed', 'book' => '18000', 'page' => '00012'])->assertCreated();

        $this->send('POST', $this->wsUrl($ws, "properties/{$id}/county-records"))->assertStatus(202);
        $jobs = app(JobService::class);
        while ($job = $jobs->claim('bulk')) {
            $jobs->execute($job, app(RunnerClient::class));
        }
        $job = DB::table('compute_jobs')->first();
        $this->assertSame('succeeded', $job->status, (string) $job->error);

        $years = DB::table('property_tax_years')->where('property_id', $id)->get()->keyBy('tax_year');
        $this->assertSame(['tax_bill', '9000.0000', '350000.0000'], [$years[2025]->source, Dec::norm($years[2025]->tax_amount, 4), Dec::norm($years[2025]->assessed_total, 4)]);
        $this->assertEquals(340000, (float) $years[2024]->assessed_total);
        $deeds = DB::table('recorded_instruments')->where('property_id', $id)->orderBy('book')->get()->keyBy('book');
        $this->assertCount(2, $deeds);
        $this->assertSame(['2001-03-09', 'Ocean'], [$deeds['9000']->recorded_on, $deeds['9000']->county]);
        $this->assertEquals(600000, (float) $deeds['18000']->consideration);
        $p = DB::table('properties')->find($id);
        $this->assertSame([1968, 1500, '350000.00'], [(int) $p->year_built, (int) $p->living_area_sqft, Dec::round($p->assessed_total, 2)]);
    }
}
