<?php

namespace App\Services;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Imports an insurance schedule (policies, coverage lines, premium history) and links each line to the insured
 * property, asset or person, creating assets such as vehicles and boats that are not on file yet.
 * Re-running updates the same records: policies match on carrier + policy number (or name), lines on coverage + item.
 * Every write goes through ResourceService, so the caller's grants, validation and audit apply.
 */
final class InsuranceScheduleImporter
{
    private const SUFFIX = ['CIRCLE' => 'CIR', 'AVENUE' => 'AVE', 'STREET' => 'ST', 'ROAD' => 'RD', 'DRIVE' => 'DR', 'LANE' => 'LN', 'COURT' => 'CT',
        'BOULEVARD' => 'BLVD', 'PLACE' => 'PL', 'TERRACE' => 'TER', 'HIGHWAY' => 'HWY'];

    private ResourceService $rs;

    private array $report = ['assets_created' => [], 'assets_matched' => [], 'policies_created' => [], 'policies_updated' => [], 'coverages_created' => 0,
        'coverages_updated' => 0, 'premiums_recorded' => 0, 'unmatched' => []];

    private array $assets = [];

    public function __construct(private AccessContext $ctx, private string $scopeId)
    {
        $this->rs = new ResourceService($ctx);
    }

    public function import(array $doc): array
    {
        return DB::transaction(function () use ($doc) {
            foreach ($doc['assets'] ?? [] as $a) {
                $this->assets[$a['key']] = $this->asset($a);
            }
            foreach ($doc['policies'] ?? [] as $p) {
                $this->policy($p);
            }

            return $this->report;
        });
    }

    private function asset(array $a): string
    {
        $q = $this->ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at');
        $found = ! empty($a['serial_number']) ? (clone $q)->whereRaw('UPPER(serial_number) = ?', [strtoupper($a['serial_number'])])->first() : null;
        $found ??= (clone $q)->whereRaw('LOWER(name) = ?', [mb_strtolower($a['name'])])->first();
        if ($found) {
            $this->report['assets_matched'][] = $found->name;

            return $found->id;
        }
        [$pattern] = Registry::all()['assets']['variants']['patterns'][$a['kind']]['serial_number'] ?? [null];
        if ($pattern && ! empty($a['serial_number']) && ! preg_match($pattern, (string) $a['serial_number'])) {
            $this->report['unmatched'][] = "{$a['name']}: the serial number is not a valid VIN, left blank";
            unset($a['serial_number']);
        }
        $row = $this->rs->create('assets', array_filter(['scope_id' => $this->scopeId, 'name' => $a['name'], 'kind' => $a['kind'], 'make' => $a['make'] ?? null,
            'model' => $a['model'] ?? null, 'model_year' => $a['model_year'] ?? null, 'serial_number' => $a['serial_number'] ?? null, 'status' => 'owned'], fn ($v) => $v !== null));
        $this->report['assets_created'][] = $a['name'];

        return $row->id;
    }

    private function policy(array $p): void
    {
        $last4 = isset($p['policy_number']) && $p['policy_number'] !== '' ? substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $p['policy_number']), -4) : null;
        $q = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'write')->whereNull('archived_at');
        $existing = $last4
            ? (clone $q)->whereRaw('LOWER(carrier) = ?', [mb_strtolower((string) $p['carrier'])])->where('policy_number_last4', $last4)->where('kind', $p['kind'])->first()
            : (clone $q)->whereRaw('LOWER(name) = ?', [mb_strtolower($p['name'])])->first();
        $owner = isset($p['owner']) ? $this->person($p['owner']) : null;
        $insured = [];
        foreach ($p['insured'] ?? [] as $who) {
            $id = $this->person($who);
            $insured[] = $id ? ['person_id' => $id] : ['name' => $who];
        }
        $fields = array_filter([
            'name' => $p['name'], 'kind' => $p['kind'], 'carrier' => $p['carrier'] ?? null, 'policy_number_last4' => $last4, 'term_start' => $p['term_start'] ?? null,
            'term_end' => $p['term_end'] ?? null, 'extended_term_end' => $p['extended_term_end'] ?? null, 'premium' => $p['premium'] ?? null,
            'premium_frequency' => $p['premium_frequency'] ?? 'annual', 'face_amount' => $p['face_amount'] ?? null, 'deductible' => $p['deductible'] ?? null,
            'employer_sponsored' => $p['employer_sponsored'] ?? null, 'notes' => $p['notes'] ?? null, 'status' => 'active',
            'owner_type' => $owner ? 'person' : null, 'owner_id' => $owner, 'insured' => $insured ?: null,
        ], fn ($v) => $v !== null);
        if ($existing) {
            $policyId = $this->rs->update('insurance_policies', $existing->id, $fields, (int) $existing->edit_version)->id;
            $this->report['policies_updated'][] = $p['name'];
        } else {
            $policyId = $this->rs->create('insurance_policies', $fields + ['scope_id' => $this->scopeId])->id;
            $this->report['policies_created'][] = $p['name'];
        }

        $lines = DB::table('policy_coverages')->where('policy_id', $policyId)->whereNull('archived_at')->get();
        foreach ($p['coverages'] ?? [] as $c) {
            [$type, $subjectId] = $this->subject($c['subject'] ?? null, $p['name']);
            $data = array_filter(['policy_id' => $policyId, 'coverage' => mb_substr($c['coverage'], 0, 64), 'line_kind' => $c['line_kind'] ?? 'coverage',
                'limit_amount' => $c['limit_amount'] ?? null, 'limit_text' => isset($c['limit_text']) ? mb_substr($c['limit_text'], 0, 64) : null, 'deductible' => $c['deductible'] ?? null,
                'premium' => $c['premium'] ?? null, 'valuation_basis' => $c['valuation_basis'] ?? null, 'subject_type' => $type, 'subject_id' => $subjectId], fn ($v) => $v !== null);
            $match = $lines->first(fn ($l) => mb_strtolower($l->coverage) === mb_strtolower($data['coverage']) && $l->subject_id === $subjectId);
            if ($match) {
                $this->rs->update('policy_coverages', $match->id, $data, (int) $match->edit_version);
                $this->report['coverages_updated']++;
            } else {
                $this->rs->create('policy_coverages', $data + ['scope_id' => $this->scopeId]);
                $this->report['coverages_created']++;
            }
        }
        foreach ($p['premiums'] ?? [] as $h) {
            $row = DB::table('policy_premiums')->where('policy_id', $policyId)->where('period_year', (int) $h['year'])->whereNull('archived_at')->first();
            $data = ['policy_id' => $policyId, 'period_year' => (int) $h['year'], 'amount' => (string) $h['amount']] + (isset($h['notes']) ? ['notes' => $h['notes']] : []);
            $row ? $this->rs->update('policy_premiums', $row->id, $data, (int) $row->edit_version) : $this->rs->create('policy_premiums', $data + ['scope_id' => $this->scopeId]);
            $this->report['premiums_recorded']++;
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private function subject(?array $s, string $policy): array
    {
        if (! $s) {
            return [null, null];
        }
        $id = match ($s['type']) {
            'asset' => $this->assets[$s['key']] ?? null,
            'property' => $this->property($s['match']),
            'person' => $this->person($s['match']),
            default => throw new ApiError('validation_failed', "Unknown insured item type {$s['type']}."),
        };
        if (! $id) {
            $this->report['unmatched'][] = "{$policy}: ".($s['match'] ?? $s['key']);

            return [null, null];
        }

        return [$s['type'], $id];
    }

    private function property(string $text): ?string
    {
        $want = self::normalizeAddress($text);
        foreach ($this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->get(['id', 'name', 'address_line', 'normalized_address']) as $p) {
            foreach ([$p->name, $p->address_line, $p->normalized_address] as $cand) {
                $have = self::normalizeAddress((string) $cand);
                if ($have !== '' && ($have === $want || str_starts_with($have, $want.' ') || str_starts_with($want, $have.' '))) {
                    return $p->id;
                }
            }
        }

        return null;
    }

    private function person(string $name): ?string
    {
        $people = $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->get(['id', 'display_name', 'legal_name']);
        $n = mb_strtolower(trim($name));
        $tokens = preg_split('/\s+/', $n);
        $first = $tokens[0];
        $last = end($tokens);
        $hit = $people->first(fn ($p) => mb_strtolower((string) $p->display_name) === $n || mb_strtolower((string) $p->legal_name) === $n)
            ?? $people->first(fn ($p) => collect([$p->display_name, $p->legal_name])->filter()->contains(fn ($v) => str_contains(mb_strtolower($v), $first) && str_contains(mb_strtolower($v), $last)));
        // Last resort: a first name only one person in the household has (maiden vs married surname).
        if (! $hit) {
            $byFirst = $people->filter(fn ($p) => mb_strtolower(strtok((string) $p->display_name, ' ')) === $first);
            $hit = $byFirst->count() === 1 ? $byFirst->first() : null;
        }

        return $hit->id ?? null;
    }

    public static function normalizeAddress(string $s): string
    {
        $words = preg_split('/\s+/', trim(preg_replace('/[^A-Z0-9 ]/', ' ', strtoupper($s))));

        return implode(' ', array_map(fn ($w) => self::SUFFIX[$w] ?? $w, array_filter($words)));
    }
}
