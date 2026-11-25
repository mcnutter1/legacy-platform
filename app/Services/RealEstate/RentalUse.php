<?php

namespace App\Services\RealEstate;

use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Day counts and rental income for a property in a tax year, under IRC 280A(d)(2): a night is personal if the owner or a family
 * member uses it (unless family pays fair rent for their main home), if it is donated, or if anyone pays less than fair rent.
 * Nights spent working substantially full time on repairs, and nights merely available or blocked, count as neither.
 */
final class RentalUse
{
    /** Stay kind => [day bucket, counts as rental income]. */
    public const KINDS = [
        'guest' => ['rental', true],
        'family_main_home' => ['rental', true],
        'family_fair_rent' => ['personal', true],
        'below_fair_rent' => ['personal', true],
        'personal' => ['personal', false],
        'family_free' => ['personal', false],
        'donated' => ['personal', false],
        'owner_maintenance' => ['maintenance', false],
        'blocked' => ['blocked', false],
    ];

    public static function year(object $property, int $year): array
    {
        $start = strtotime("{$year}-01-01 UTC");
        $end = strtotime(($year + 1).'-01-01 UTC');
        $nights = [];
        $rents = '0';
        $fees = '0';
        $incomeStays = 0;
        $guestStays = 0;
        $guestNights = 0;
        $stays = DB::table('property_stays')->where('property_id', $property->id)->whereNull('archived_at')->where('cancelled', false)
            ->where('check_out', '>', "{$year}-01-01")->where('check_in', '<=', "{$year}-12-31")->orderBy('check_in')->get();
        // Personal use wins a night claimed twice; then rental, then maintenance.
        $rank = ['personal' => 4, 'rental' => 3, 'maintenance' => 2, 'blocked' => 1];
        foreach ($stays as $s) {
            [$bucket, $income] = self::KINDS[$s->kind] ?? ['blocked', false];
            $count = 0;
            for ($t = max(strtotime(substr((string) $s->check_in, 0, 10).' UTC'), $start); $t < min(strtotime(substr((string) $s->check_out, 0, 10).' UTC'), $end); $t += 86400) {
                $d = gmdate('Y-m-d', $t);
                if (($rank[$nights[$d] ?? ''] ?? 0) < $rank[$bucket]) {
                    $nights[$d] = $bucket;
                }
                $count++;
            }
            if ($income) {
                $incomeStays++;
                $rents = Dec::sub(Dec::add($rents, Dec::norm($s->gross_rent ?? '0'), Dec::norm($s->cleaning_fee ?? '0'), Dec::norm($s->damage_recovery ?? '0')), Dec::norm($s->refund ?? '0'));
                $fees = Dec::add($fees, Dec::norm($s->platform_fee ?? '0'));
            }
            if ($bucket === 'rental') {
                $guestStays++;
                $guestNights += $count;
            }
        }
        $logs = DB::table('property_use_logs')->where('property_id', $property->id)->whereNull('archived_at')->whereIn('kind', ['personal', 'available'])
            ->whereBetween('log_date', ["{$year}-01-01", "{$year}-12-31"])->get(['log_date', 'kind']);
        $available = 0;
        foreach ($logs as $l) {
            $d = substr((string) $l->log_date, 0, 10);
            if ($l->kind === 'personal') {
                $nights[$d] = 'personal';
            } elseif (! isset($nights[$d])) {
                $available++;
            }
        }
        $days = ['rental' => 0, 'personal' => 0, 'maintenance' => 0, 'blocked' => 0];
        foreach ($nights as $b) {
            $days[$b]++;
        }
        $inYear = (int) round(($end - $start) / 86400);

        return ['days' => $days + ['available_unrented' => $available, 'in_year' => $inYear], 'rents' => $rents, 'platform_fees' => $fees,
            'income_stays' => $incomeStays, 'guest_stays' => $guestStays, 'rental_nights' => $guestNights, 'stays' => $stays];
    }
}
