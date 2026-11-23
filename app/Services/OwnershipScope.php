<?php

namespace App\Services;

use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whose wealth a summary shows: everyone (100% of what you can see) or a chosen set of people, using recorded legal-title
 * ownership with entity look-through. Items with no recorded owner are treated as held jointly by the adults.
 */
final class OwnershipScope
{
    public readonly bool $all;

    /** @var list<string> */
    public readonly array $people;

    /** @var list<string> */
    private array $adults;

    private OwnershipService $own;

    public int $assumed = 0;

    public function __construct(private readonly AccessContext $ctx, ?array $personIds, string $asOf)
    {
        $household = $ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->whereNull('death_date')->get(['id', 'birth_date']);
        $this->adults = $household->filter(fn ($p) => ! $p->birth_date || Carbon::parse($p->birth_date)->age >= 18)->pluck('id')->values()->all();
        $asked = array_values(array_unique(array_filter((array) $personIds, fn ($x) => is_string($x) && $x !== '')));
        $ids = array_values(array_intersect($asked, $household->pluck('id')->all()));
        if ($asked && count($ids) !== count($asked)) {
            throw ApiError::notFound('Person not found.');
        }
        $this->all = ! $ids || count($ids) === $household->count();
        $this->people = $this->all ? $household->pluck('id')->values()->all() : $ids;
        $this->own = new OwnershipService($ctx->workspace->id, $asOf);
    }

    /** @return array{0: string, 1: bool} fraction of the item in scope, and whether it was assumed (no owner on file) */
    public function share(string $type, string $id, array &$issues = []): array
    {
        if ($this->all) {
            return ['1', false];
        }
        $sum = '0';
        foreach ($this->people as $pid) {
            $f = $this->own->fraction($pid, $type, $id, [], $issues);
            if ($f === null) {
                $adults = array_intersect($this->people, $this->adults);
                $this->assumed++;

                return [$this->adults ? Dec::div((string) count($adults), (string) count($this->adults), 12) : '0', true];
            }
            $sum = bcadd($sum, $f, 12);
        }

        return [bccomp($sum, '1', 12) > 0 ? '1' : $sum, false];
    }

    /**
     * Record who owns an account, property, asset, debt or policy (legal title), replacing what was there.
     *
     * @param  list<array{person_id: string, fraction: float|string}>  $owners
     */
    public static function assign(AccessContext $ctx, string $type, string $id, array $owners): int
    {
        $table = ['account' => 'accounts', 'property' => 'properties', 'asset' => 'assets', 'liability' => 'liabilities', 'policy' => 'insurance_policies'][$type] ?? null;
        $domain = ['account' => 'ledger', 'property' => 'real_estate', 'asset' => 'assets', 'liability' => 'debt', 'policy' => 'insurance'][$type] ?? null;
        if (! $table || ! $ctx->constrain(DB::table($table), $domain, 'write')->where('id', $id)->whereNull('archived_at')->exists()) {
            throw ApiError::notFound();
        }
        $total = array_reduce($owners, fn ($c, $o) => bcadd($c, Dec::norm((string) $o['fraction'], 12), 12), '0');
        if ($owners && abs((float) $total - 1) > 0.0001) {
            throw new ApiError('validation_failed', 'Ownership shares must add up to 100%.');
        }
        $rs = new ResourceService($ctx);

        return DB::transaction(function () use ($ctx, $rs, $type, $id, $owners) {
            foreach ($ctx->constrain(DB::table('ownership_interests'), 'household', 'write')->where('subject_type', $type)->where('subject_id', $id)
                ->where('basis', 'legal_title')->whereNull('archived_at')->get(['id', 'edit_version']) as $old) {
                $rs->archive('ownership_interests', $old->id, (int) $old->edit_version);
            }
            $form = count($owners) > 1 ? 'jtwros' : 'sole';
            foreach ($owners as $o) {
                $scope = $ctx->constrain(DB::table('persons'), 'household', 'read')->where('id', $o['person_id'])->value('scope_id');
                if (! $scope) {
                    throw ApiError::notFound('Person not found.');
                }
                $rs->create('ownership_interests', ['scope_id' => $scope, 'owner_type' => 'person', 'owner_id' => $o['person_id'], 'subject_type' => $type, 'subject_id' => $id,
                    'basis' => 'legal_title', 'fraction' => (float) $o['fraction'], 'title_form' => $form]);
            }

            return count($owners);
        });
    }
}
