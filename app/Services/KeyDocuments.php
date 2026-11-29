<?php

namespace App\Services;

use App\Models\Record;
use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Special documents on people, assets and properties (passport, registration, title, deed…): one current record per
 * kind where the taxonomy says so, renewals that keep the previous details as history, and values that flow into the
 * record they belong to (a registration's expiry and plate onto the vehicle).
 */
final class KeyDocuments
{
    public const TYPES = [
        'person_documents' => ['parent' => 'person_id', 'table' => 'persons', 'number' => 'number_last4', 'resource' => null],
        'asset_documents' => ['parent' => 'asset_id', 'table' => 'assets', 'number' => 'number', 'resource' => 'assets'],
        'property_documents' => ['parent' => 'property_id', 'table' => 'properties', 'number' => 'number', 'resource' => 'properties'],
    ];

    private const ACTIVE = ['current', 'renewing', 'expired'];

    public static function taxonomy(string $type): array
    {
        return Registry::get($type)['variants'] ?? [];
    }

    public static function beforeCreate(AccessContext $ctx, string $type, array $data): void
    {
        $kind = $data['kind'] ?? null;
        if (! in_array($kind, self::taxonomy($type)['single'] ?? [], true) || ! in_array($data['status'] ?? 'current', self::ACTIVE, true)) {
            return;
        }
        $parent = self::TYPES[$type]['parent'];
        $existing = DB::table($type)->where('workspace_id', $ctx->workspace->id)->where($parent, $data[$parent] ?? '')->where('kind', $kind)
            ->whereNull('archived_at')->whereIn('status', self::ACTIVE)->value('id');
        if ($existing) {
            throw new ApiError('already_on_file', ucfirst(str_replace('_', ' ', $kind)).' is already on file. Renew it to record the new one; the current details move to its history.',
                409, ['existing_id' => $existing]);
        }
    }

    /** Copy the values the taxonomy says this document keeps current onto its asset or property. */
    public static function afterSave(AccessContext $ctx, string $type, string $id): void
    {
        $t = self::TYPES[$type];
        $flows = self::taxonomy($type)['flows'] ?? [];
        $doc = DB::table($type)->find($id);
        if (! $t['resource'] || ! $doc || $doc->archived_at || ! isset($flows[$doc->kind]) || ! in_array($doc->status, ['current', 'renewing'], true)) {
            return;
        }
        $rs = new ResourceService($ctx);
        $rec = $rs->find($type, $id);
        $subject = DB::table($t['table'])->where('id', $doc->{$t['parent']})->first();
        if (! $subject || ! $ctx->can(Registry::get($t['resource'])['domain'], 'write', $subject->scope_id)) {
            return;
        }
        $details = self::details($rec->details);
        $changes = [];
        foreach ($flows[$doc->kind] as $from => $to) {
            $to = is_array($to) ? ($to[$subject->kind] ?? null) : $to;
            $value = str_starts_with($from, 'details.') ? ($details[substr($from, 8)] ?? null) : $rec->getAttribute($from);
            if (! $to || $value === null || $value === '') {
                continue;
            }
            $value = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value;
            if (str_ends_with($to, '_on')) {
                $value = substr($value, 0, 10);
                // An older document never rolls the record's date back.
                if ($subject->{$to} && substr((string) $subject->{$to}, 0, 10) > $value) {
                    continue;
                }
            }
            if ((string) ($subject->{$to} ?? '') !== $value) {
                $changes[$to] = $value;
            }
        }
        if ($changes) {
            try {
                $rs->update($t['resource'], $subject->id, $changes, (int) $subject->edit_version);
            } catch (ApiError) {
                // A value the record doesn't accept (e.g. a non-state issuer) is left on the document only.
            }
        }
    }

    /** Record a renewal or replacement: the current details move to history and the new ones take their place. */
    public static function renew(AccessContext $ctx, string $type, string $id, array $input, ?int $ifMatch): Record
    {
        if (! isset(self::TYPES[$type])) {
            throw ApiError::notFound();
        }
        $t = self::TYPES[$type];
        $rs = new ResourceService($ctx);
        $doc = $rs->find($type, $id, 'write');
        $number = (string) ($doc->getAttribute($t['number']) ?? '');
        $snapshot = array_filter([
            'number_hint' => $number !== '' ? '••'.substr($number, -2) : null,
            'issuing_authority' => $doc->issuing_authority, 'issued_on' => $doc->issued_on ? substr((string) $doc->issued_on, 0, 10) : null,
            'expires_on' => $doc->expires_on ? substr((string) $doc->expires_on, 0, 10) : null, 'details' => self::details($doc->details) ?: null, 'status' => $doc->status,
            'document_id' => $doc->document_id, 'version_id' => $doc->document_id ? DB::table('documents')->where('id', $doc->document_id)->value('current_version_id') : null,
            'replaced_at' => now()->toIso8601String(), 'replaced_by' => $ctx->user->name ?? null,
        ], fn ($v) => $v !== null);
        $allowed = [$t['number'], 'issuing_authority', 'issued_on', 'expires_on', 'details', 'document_id', 'label', 'notes', 'original_location', 'renew_reminder_days'];
        $data = array_intersect_key($input, array_flip($allowed)) + ['status' => 'current'];

        return DB::transaction(function () use ($rs, $type, $id, $data, $ifMatch, $doc, $snapshot) {
            $rs->update($type, $id, $data, $ifMatch);
            $history = self::details($doc->history);
            $history[] = $snapshot;
            DB::table($type)->where('id', $id)->update(['history' => \App\Support\Confidential::sealJson(array_values($history))]);
            Audit::log("{$type}.renewed", $type, $id, ['previous_expires_on' => $snapshot['expires_on'] ?? null], scopeId: $doc->scope_id);

            return $rs->find($type, $id);
        });
    }

    private static function details(mixed $v): array
    {
        return is_array($v) ? $v : (json_decode((string) $v, true) ?: []);
    }
}
