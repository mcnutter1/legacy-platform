<?php

namespace App\Services\RealEstate;

use App\Resources\Taxonomy;
use App\Support\AccessContext;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Save rules for home systems and their service history: the category follows the kind, a new system that replaces
 * another retires it, and a repair or replacement logged on a system that needed repair puts it back in service.
 */
final class HomeSystems
{
    public const TYPES = ['home_systems', 'home_system_services'];

    /** Fill derived columns before a create or update is written. */
    public static function prepare(string $type, array $data, ?object $row): array
    {
        if ($type !== 'home_systems') {
            return $data;
        }
        $kind = $data['kind'] ?? $row?->kind;
        $explicitClass = ! empty($data['coverage_class']);
        if (! $row || array_key_exists('kind', $data)) {
            $c = Taxonomy::homeSystem($kind);
            $data['category'] = $c['category'] ?? 'other';
            if (! $row && ! $explicitClass) {
                $data['coverage_class'] = $c['coverage_class'] ?? null;
            }
        }
        if (! in_array($kind, Taxonomy::HOME_SYSTEM_INSTALLABLE, true)) {
            if (array_key_exists('kind', $data)) {
                $data['installation'] = null;
            }

            return $data;
        }
        // Built in → Dwelling, freestanding → Personal property. A coverage class set in the same change wins,
        // and setting the class alone keeps the installation in step with it.
        if (! empty($data['installation']) && ! $explicitClass) {
            $data['coverage_class'] = Taxonomy::INSTALLATION_CLASS[$data['installation']] ?? null;
        } elseif ($explicitClass && empty($data['installation'])) {
            $data['installation'] = array_search($data['coverage_class'], Taxonomy::INSTALLATION_CLASS, true) ?: null;
        } elseif (! $row && empty($data['installation'])) {
            $data['installation'] = array_search($data['coverage_class'] ?? null, Taxonomy::INSTALLATION_CLASS, true) ?: null;
        }

        return $data;
    }

    public static function afterSave(AccessContext $ctx, string $type, string $id, bool $created): void
    {
        if ($type === 'home_systems') {
            $s = DB::table('home_systems')->find($id);
            if ($created && $s?->replaces_id) {
                $old = DB::table('home_systems')->where('workspace_id', $ctx->workspace->id)->where('id', $s->replaces_id)->whereIn('status', ['in_service', 'needs_repair'])->first();
                if ($old && $ctx->can('real_estate', 'write', $old->scope_id)) {
                    DB::table('home_systems')->where('id', $old->id)->update(['status' => 'replaced', 'removed_on' => $old->removed_on ?? $s->installed_on ?? now()->toDateString(),
                        'edit_version' => $old->edit_version + 1, 'updated_by' => $ctx->user->id, 'updated_at' => now()]);
                    Audit::log('home_systems.replaced', 'home_systems', $old->id, ['by' => $s->id], scopeId: $old->scope_id);
                }
            }

            return;
        }
        $svc = DB::table('home_system_services')->find($id);
        if (! $created || ! $svc || ! in_array($svc->kind, ['repair', 'replacement'], true)) {
            return;
        }
        $sys = DB::table('home_systems')->where('workspace_id', $ctx->workspace->id)->where('id', $svc->system_id)->where('status', 'needs_repair')->first();
        if ($sys && $ctx->can('real_estate', 'write', $sys->scope_id)) {
            DB::table('home_systems')->where('id', $sys->id)->update(['status' => 'in_service', 'edit_version' => $sys->edit_version + 1, 'updated_by' => $ctx->user->id, 'updated_at' => now()]);
            Audit::log('home_systems.repaired', 'home_systems', $sys->id, ['service_id' => $svc->id], scopeId: $sys->scope_id);
        }
    }
}
