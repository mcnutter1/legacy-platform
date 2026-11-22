<?php

namespace App\Services\Planning;

/**
 * Social Security retirement benefit estimate from an earnings record (42 U.S.C. 415; POMS RS 00605).
 * Earnings are wage-indexed to the year the worker turns 60; the highest 35 years give the AIME; the bend-point formula
 * gives the PIA; COLAs apply from the year of eligibility. Future earnings and wage levels are held at today's values
 * (the SSA statement convention), so results are in today's dollars.
 */
final class SocialSecurity
{
    /** National average wage index (ssa.gov/oact/cola/AWI.html, published Oct 2026). */
    public const AWI = [
        1951 => 2799.16, 1952 => 2973.32, 1953 => 3139.44, 1954 => 3155.64, 1955 => 3301.44, 1956 => 3532.36, 1957 => 3641.72, 1958 => 3673.80,
        1959 => 3855.80, 1960 => 4007.12, 1961 => 4086.76, 1962 => 4291.40, 1963 => 4396.64, 1964 => 4576.32, 1965 => 4658.72, 1966 => 4938.36,
        1967 => 5213.44, 1968 => 5571.76, 1969 => 5893.76, 1970 => 6186.24, 1971 => 6497.08, 1972 => 7133.80, 1973 => 7580.16, 1974 => 8030.76,
        1975 => 8630.92, 1976 => 9226.48, 1977 => 9779.44, 1978 => 10556.03, 1979 => 11479.46, 1980 => 12513.46, 1981 => 13773.10, 1982 => 14531.34,
        1983 => 15239.24, 1984 => 16135.07, 1985 => 16822.51, 1986 => 17321.82, 1987 => 18426.51, 1988 => 19334.04, 1989 => 20099.55, 1990 => 21027.98,
        1991 => 21811.60, 1992 => 22935.42, 1993 => 23132.67, 1994 => 23753.53, 1995 => 24705.66, 1996 => 25913.90, 1997 => 27426.00, 1998 => 28861.44,
        1999 => 30469.84, 2000 => 32154.82, 2001 => 32921.92, 2002 => 33252.09, 2003 => 34064.95, 2004 => 35648.55, 2005 => 36952.94, 2006 => 38651.41,
        2007 => 40405.48, 2008 => 41334.97, 2009 => 40711.61, 2010 => 41673.83, 2011 => 42979.61, 2012 => 44321.67, 2013 => 44888.16, 2014 => 46481.52,
        2015 => 48098.63, 2016 => 48642.15, 2017 => 50321.89, 2018 => 52145.80, 2019 => 54099.99, 2020 => 55628.60, 2021 => 60575.07, 2022 => 63795.13,
        2023 => 66621.80, 2024 => 69846.57, 2025 => 72800.33,
    ];

    /** PIA bend points by year of eligibility (ssa.gov/oact/cola/bendpoints.html). */
    public const BEND_POINTS = [
        2000 => [531, 3202], 2001 => [561, 3381], 2002 => [592, 3567], 2003 => [606, 3653], 2004 => [612, 3689], 2005 => [627, 3779],
        2006 => [656, 3955], 2007 => [680, 4100], 2008 => [711, 4288], 2009 => [744, 4483], 2010 => [761, 4586], 2011 => [749, 4517],
        2012 => [767, 4624], 2013 => [791, 4768], 2014 => [816, 4917], 2015 => [826, 4980], 2016 => [856, 5157], 2017 => [885, 5336],
        2018 => [895, 5397], 2019 => [926, 5583], 2020 => [960, 5785], 2021 => [996, 6002], 2022 => [1024, 6172], 2023 => [1115, 6721],
        2024 => [1174, 7078], 2025 => [1226, 7391], 2026 => [1286, 7749], 2027 => [1340, 8077],
    ];

    /** Contribution and benefit base (taxable maximum), 1991+ (ssa.gov/oact/cola/cbb.html). Earlier years are taken as recorded. */
    public const TAXABLE_MAX = [
        1991 => 53400, 1992 => 55500, 1993 => 57600, 1994 => 60600, 1995 => 61200, 1996 => 62700, 1997 => 65400, 1998 => 68400, 1999 => 72600,
        2000 => 76200, 2001 => 80400, 2002 => 84900, 2003 => 87000, 2004 => 87900, 2005 => 90000, 2006 => 94200, 2007 => 97500, 2008 => 102000,
        2009 => 106800, 2010 => 106800, 2011 => 106800, 2012 => 110100, 2013 => 113700, 2014 => 117000, 2015 => 118500, 2016 => 118500,
        2017 => 127200, 2018 => 128400, 2019 => 132900, 2020 => 137700, 2021 => 142800, 2022 => 147000, 2023 => 160200, 2024 => 168600,
        2025 => 176100, 2026 => 184500, 2027 => 192300,
    ];

    /** Cost-of-living adjustments effective December of the year (ssa.gov/oact/cola/colaseries.html). */
    public const COLA = [
        2000 => 0.035, 2001 => 0.026, 2002 => 0.014, 2003 => 0.021, 2004 => 0.027, 2005 => 0.041, 2006 => 0.033, 2007 => 0.023, 2008 => 0.058,
        2009 => 0.0, 2010 => 0.0, 2011 => 0.036, 2012 => 0.017, 2013 => 0.015, 2014 => 0.017, 2015 => 0.0, 2016 => 0.003, 2017 => 0.020,
        2018 => 0.028, 2019 => 0.016, 2020 => 0.013, 2021 => 0.059, 2022 => 0.087, 2023 => 0.032, 2024 => 0.025, 2025 => 0.028, 2026 => 0.036,
    ];

    public const SOURCES = [
        'https://www.ssa.gov/oact/cola/AWI.html', 'https://www.ssa.gov/oact/cola/bendpoints.html', 'https://www.ssa.gov/oact/cola/cbb.html',
        'https://www.ssa.gov/oact/cola/colaseries.html', 'https://www.ssa.gov/oact/ProgData/nra.html',
    ];

    /**
     * @param  array<int|string, float|int|string>  $earnings  taxed Social Security earnings by year (as on the SSA record)
     * @param  float  $futureEarnings  annual earnings assumed from the first unrecorded year until retirement (today's dollars)
     * @param  ?int  $retireYear  first year with no earnings
     */
    public static function estimate(string $birthDate, array $earnings, float $futureEarnings = 0.0, ?int $retireYear = null, ?float $statementPia = null, ?int $asOfYear = null): array
    {
        $asOf = $asOfYear ?? (int) now()->format('Y');
        $by = self::effectiveBirthYear($birthDate);
        $elig = $by + 62;
        $latestAwi = max(array_keys(self::AWI));
        $indexYear = $elig - 2;
        $indexAwi = self::AWI[min($indexYear, $latestAwi)];
        $latestMax = self::TAXABLE_MAX[max(array_keys(self::TAXABLE_MAX))];

        $record = [];
        foreach ($earnings as $y => $e) {
            $y = (int) $y;
            if ($y >= 1951 && $y <= $asOf && is_numeric($e)) {
                $record[$y] = max(0.0, (float) $e);
            }
        }
        $rows = [];
        $first = $by + 22;
        $lastRecorded = $record ? max(array_keys($record)) : $asOf - 1;
        $stop = $retireYear ?? ($by + 67);
        for ($y = min($first, $record ? min(array_keys($record)) : $first); $y < max($stop, $lastRecorded + 1); $y++) {
            if (isset($record[$y])) {
                $e = $record[$y];
                $src = 'record';
            } elseif ($y > $lastRecorded && $y < $stop && $futureEarnings > 0) {
                $e = min($futureEarnings, (float) $latestMax);
                $src = 'projected';
            } else {
                $e = 0.0;
                $src = $y > $lastRecorded ? 'none' : 'missing';
            }
            $cap = self::TAXABLE_MAX[$y] ?? ($y > 2027 ? $latestMax : null);
            $capped = $cap !== null && $e > $cap;
            $e = $capped ? (float) $cap : $e;
            $factor = $y < $indexYear ? $indexAwi / (self::AWI[$y] ?? self::AWI[$latestAwi]) : 1.0;
            $rows[$y] = ['year' => $y, 'earnings' => round($e, 2), 'source' => $src, 'capped' => $capped, 'index_factor' => round($factor, 6),
                'indexed' => round($e * $factor, 2), 'counted' => false, 'credits' => self::credits($y, $e)];
        }
        $indexed = array_map(fn ($r) => $r['indexed'], $rows);
        arsort($indexed);
        $top = array_slice($indexed, 0, 35, true);
        foreach (array_keys($top) as $y) {
            $rows[$y]['counted'] = $top[$y] > 0;
        }
        $sum = array_sum($top);
        $aime = (int) floor($sum / 420);
        [$b1, $b2] = self::BEND_POINTS[max(2000, min($elig, max(array_keys(self::BEND_POINTS))))];
        $parts = [round(0.9 * min($aime, $b1), 2), round(0.32 * max(0, min($aime, $b2) - $b1), 2), round(0.15 * max(0, $aime - $b2), 2)];
        $pia = self::dime(array_sum($parts));
        $colas = [];
        for ($y = $elig; $y <= max(array_keys(self::COLA)); $y++) {
            $pia = self::dime($pia * (1 + (self::COLA[$y] ?? 0.0)));
            $colas[] = ['year' => $y, 'cola' => self::COLA[$y] ?? null];
        }
        $credits = min(40, array_sum(array_map(fn ($r) => $r['credits'], $rows)));
        $method = $record ? 'earnings' : ($statementPia ? 'statement' : ($futureEarnings > 0 ? 'projection_only' : 'none'));
        $usedPia = $method === 'statement' ? (float) $statementPia : ($credits >= 40 ? $pia : 0.0);
        $fra = self::fraMonths($by);

        return [
            'method' => $method, 'birth_year' => $by, 'eligibility_year' => $elig, 'indexing_year' => $indexYear,
            'fra' => ['months' => $fra, 'label' => intdiv($fra, 12).($fra % 12 ? ' and '.($fra % 12).' months' : ''), 'year' => $by + intdiv($fra, 12)],
            'aime' => $aime, 'bend_points' => [$b1, $b2], 'formula' => $parts, 'computed_pia' => $pia, 'colas' => $colas,
            'pia' => round($usedPia, 2), 'statement_pia' => $statementPia, 'statement_difference' => $statementPia && $method === 'earnings' ? round($pia - $statementPia, 2) : null,
            'credits' => $credits, 'insured' => $credits >= 40 || $method === 'statement',
            'years_counted' => count(array_filter($top, fn ($v) => $v > 0)), 'zero_years' => 35 - count(array_filter($top, fn ($v) => $v > 0)),
            'missing_years' => array_values(array_map(fn ($r) => $r['year'], array_filter($rows, fn ($r) => $r['source'] === 'missing' && $r['year'] >= $first))),
            'claim_options' => array_map(fn ($age) => ['age' => $age, 'factor' => round(self::claimFactor($by, $age * 12), 6),
                'monthly' => floor($usedPia * self::claimFactor($by, $age * 12)), 'annual' => floor($usedPia * self::claimFactor($by, $age * 12)) * 12], range(62, 70)),
            'years' => array_values($rows),
            'assumptions' => array_values(array_filter([
                $futureEarnings > 0 ? 'Future earnings of '.number_format(min($futureEarnings, $latestMax)).' a year (capped at the '.max(array_keys(self::TAXABLE_MAX)).' taxable maximum) until '.($stop).'.' : null,
                $elig > $latestAwi + 2 ? 'Wage levels and bend points held at '.max(array_keys(self::BEND_POINTS)).' values, so benefits are in today\'s dollars (SSA statement convention).' : null,
                $elig < 2000 ? 'Eligibility before 2000 is outside the bundled tables; use the PIA from the SSA statement.' : null,
                'Retirement benefit only; spousal and survivor benefits are applied in the projection.',
            ])),
            'sources' => self::SOURCES,
        ];
    }

    /** SSA treats people born on January 1 as attaining ages in the prior year. */
    public static function effectiveBirthYear(string $birthDate): int
    {
        $y = (int) substr($birthDate, 0, 4);

        return substr($birthDate, 5, 5) === '01-01' ? $y - 1 : $y;
    }

    public static function fraMonths(int $birthYear): int
    {
        return match (true) {
            $birthYear <= 1954 => 792, $birthYear >= 1960 => 804, default => 792 + ($birthYear - 1954) * 2,
        };
    }

    /** Fraction of PIA: 5/9% per month for the first 36 months early, 5/12% beyond; 2/3% per month delayed to 70. */
    public static function claimFactor(int $birthYear, int $claimMonths): float
    {
        $fra = self::fraMonths($birthYear);
        $c = max(744, min(840, $claimMonths));
        if ($c < $fra) {
            $early = $fra - $c;

            return 1 - min($early, 36) * 5 / 900 - max(0, $early - 36) * 5 / 1200;
        }

        return 1 + ($c - $fra) * 2 / 300;
    }

    /** Quarters of coverage: one per (250 x AWI(y-2) / AWI(1976)), rounded to $10, up to four a year (42 U.S.C. 413(d)). */
    private static function credits(int $year, float $earnings): int
    {
        if ($earnings <= 0 || $year < 1978) {
            return $earnings > 0 ? 4 : 0;
        }
        $awi = self::AWI[min($year - 2, max(array_keys(self::AWI)))];
        $qc = round(250 * $awi / self::AWI[1976] / 10) * 10;

        return (int) min(4, floor($earnings / $qc));
    }

    private static function dime(float $v): float
    {
        return floor(round($v * 10, 6)) / 10;
    }
}
