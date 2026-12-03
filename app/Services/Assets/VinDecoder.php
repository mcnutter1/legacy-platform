<?php

namespace App\Services\Assets;

use Illuminate\Support\Facades\Http;

/**
 * Vehicle VIN decoding through NHTSA's free vPIC service (US DOT; no key). Only the VIN is sent, and only when a person
 * asks. The result is a proposal the owner reviews before anything is saved.
 */
final class VinDecoder
{
    private const URL = 'https://vpic.nhtsa.dot.gov/api/vehicles/DecodeVinValuesExtended/';

    public static function valid(string $vin): bool
    {
        return (bool) preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $vin);
    }

    /** @return array{core: array<string, mixed>, specs: array<string, mixed>, equipment: list<string>, warnings: list<string>} */
    public function decode(string $vin): array
    {
        $vin = strtoupper(trim($vin));
        if (! self::valid($vin)) {
            throw new \InvalidArgumentException('A VIN is 17 letters and digits (never I, O or Q).');
        }
        $res = Http::timeout(15)->connectTimeout(5)->acceptJson()->withUserAgent('McNuttLegacy/1.0 (+https://legacy.mcnutt.cloud)')
            ->get(self::URL.$vin, ['format' => 'json']);
        $r = $res->successful() ? ($res->json('Results.0') ?? null) : null;
        if (! is_array($r)) {
            throw new \RuntimeException('The NHTSA VIN service did not answer; try again later.');
        }

        return self::map($r);
    }

    /** NHTSA's fields → our make/model/year and specs. */
    public static function map(array $r): array
    {
        $v = fn (string $k) => ($x = trim((string) ($r[$k] ?? ''))) !== '' && ! in_array($x, ['Not Applicable', '0', 'null'], true) ? $x : null;
        $warnings = [];
        $code = (string) ($r['ErrorCode'] ?? '0');
        if ($code !== '' && ! str_starts_with($code, '0')) {
            $warnings[] = mb_substr((string) ($r['ErrorText'] ?? 'The VIN did not decode cleanly.'), 0, 300);
        }
        $body = (string) $v('BodyClass');
        $bodyStyle = match (true) {
            $body === '' => null,
            str_contains($body, 'Pickup') => 'Pickup',
            str_contains($body, 'Sport Utility') || str_contains($body, 'Multi-Purpose') => 'SUV',
            str_contains($body, 'Crossover') => 'Crossover',
            str_contains($body, 'Minivan') => 'Minivan',
            str_contains($body, 'Van') => 'Van',
            str_contains($body, 'Convertible') || str_contains($body, 'Cabriolet') => 'Convertible',
            str_contains($body, 'Coupe') => 'Coupe',
            str_contains($body, 'Wagon') => 'Wagon',
            str_contains($body, 'Hatchback') => 'Hatchback',
            str_contains($body, 'Sedan') => 'Sedan',
            str_contains($body, 'Low Speed') || str_contains($body, 'Golf') => 'Golf cart / LSV',
            default => 'Other',
        };
        $drive = (string) $v('DriveType');
        $drivetrain = match (true) {
            $drive === '' => null,
            str_contains($drive, '4WD') || str_contains($drive, '4x4') || str_contains($drive, '4-Wheel') => '4WD',
            str_contains($drive, 'AWD') || str_contains($drive, 'All') => 'AWD',
            str_contains($drive, 'FWD') || str_contains($drive, 'Front') => 'FWD',
            str_contains($drive, 'RWD') || str_contains($drive, 'Rear') => 'RWD',
            default => null,
        };
        $elec = (string) $v('ElectrificationLevel');
        $fuelPrimary = (string) $v('FuelTypePrimary');
        $fuel = match (true) {
            str_contains($elec, 'BEV') || $fuelPrimary === 'Electric' => 'Electric',
            str_contains($elec, 'PHEV') => 'Plug-in hybrid',
            str_contains($elec, 'HEV') || str_contains($elec, 'Hybrid') => 'Hybrid',
            str_contains($fuelPrimary, 'Diesel') => 'Diesel',
            str_contains($fuelPrimary, 'Flexible') || str_contains($fuelPrimary, 'E85') => 'Flex fuel',
            str_contains($fuelPrimary, 'Gasoline') => 'Gasoline',
            default => null,
        };
        $trans = (string) $v('TransmissionStyle');
        $transmission = match (true) {
            $fuel === 'Electric' => 'Single-speed (EV)',
            str_contains($trans, 'Continuously') || str_contains($trans, 'CVT') => 'CVT',
            str_contains($trans, 'Dual') => 'Dual-clutch',
            str_contains($trans, 'Manual') => 'Manual',
            str_contains($trans, 'Automatic') => 'Automatic',
            default => null,
        };
        $cyl = $v('EngineCylinders');
        $engine = $fuel === 'Electric'
            ? ($v('OtherEngineInfo') ?? 'Electric')
            : trim(implode(' ', array_filter([
                $v('DisplacementL') ? round((float) $v('DisplacementL'), 1).'L' : null,
                $cyl ? (str_contains((string) $v('EngineConfiguration'), 'V') ? 'V'.$cyl : $cyl.'-cyl') : null,
                $v('Turbo') === 'Yes' ? 'turbo' : null,
                $v('EngineHP') ? '· '.round((float) $v('EngineHP')).' hp' : null,
            ])));
        $equipment = [];
        foreach (['AdaptiveCruiseControl' => 'Adaptive cruise control', 'BlindSpotMon' => 'Blind-spot monitoring', 'LaneKeepSystem' => 'Lane keeping assist',
            'ParkAssist' => 'Park assist', 'KeylessIgnition' => 'Keyless ignition', 'RearCrossTrafficAlert' => 'Rear cross-traffic alert',
            'AdaptiveHeadlights' => 'Adaptive headlights'] as $k => $label) {
            if ($v($k) === 'Standard') {
                $equipment[] = $label;
            }
        }
        $title = fn (?string $s) => $s === null ? null : (strtoupper($s) === $s && strlen($s) > 3 ? ucwords(strtolower($s)) : $s);

        return [
            'core' => array_filter(['make' => $title($v('Make')), 'model' => $v('Model'), 'model_year' => $v('ModelYear') ? (int) $v('ModelYear') : null], fn ($x) => $x !== null),
            'specs' => array_filter([
                'trim' => $v('Trim') ?? $v('Series'), 'body_style' => $bodyStyle, 'drivetrain' => $drivetrain, 'engine' => $engine ?: null, 'transmission' => $transmission,
                'fuel' => $fuel, 'doors' => $v('Doors') ? (int) $v('Doors') : null, 'seats' => $v('Seats') ? (int) $v('Seats') : null,
                'battery_kwh' => $v('BatteryKWh') ? (float) $v('BatteryKWh') : null,
                'cab_bed' => trim(implode(' ', array_filter([$v('BodyCabType'), $v('BedType') ? $v('BedType').' bed' : null]))) ?: null,
                'wheels' => $v('WheelSizeFront') ? $v('WheelSizeFront').'" wheels' : null,
            ], fn ($x) => $x !== null && $x !== ''),
            'equipment' => $equipment,
            'warnings' => $warnings,
        ];
    }
}
