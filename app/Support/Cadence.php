<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Next fire time for an "every N hours, at HH:MM Eastern" schedule. */
final class Cadence
{
    public const TZ = 'America/New_York';

    public const AT = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /** $last is the previous run (or fire time); without a fire time the schedule floats from it. */
    public static function next(int $hours, ?string $at, mixed $last = null, ?Carbon $now = null): Carbon
    {
        $hours = max(1, min(720, $hours));
        $now = ($now ?? now())->copy()->setTimezone(self::TZ);
        $last = $last ? Carbon::parse($last)->setTimezone(self::TZ) : null;
        if (! $at || ! preg_match(self::AT, $at)) {
            return ($last ? $last->copy()->addHours($hours)->max($now) : $now->copy()->addHours($hours))->utc();
        }
        // Some tolerance keeps a run that fired a little late on its slot.
        $earliest = $last ? $last->copy()->addDays(intdiv($hours, 24))->addHours($hours % 24)->subMinutes(min(60, $hours * 15))->max($now) : $now->copy();
        [$h, $m] = array_map('intval', explode(':', $at));
        $t = $earliest->copy()->subDay()->setTime($h, $m);
        while ($t <= $earliest || $t <= $now) {
            $hours >= 24 ? $t->addDay() : $t->addHours($hours);
        }

        return $t->utc();
    }
}
