<?php

namespace App\Services;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Support\AccessContext;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/** Links vault documents to the record a change was about (a key document links to its person, asset or property). */
final class DocumentAttach
{
    private const LINKABLE = ['person', 'entity', 'account', 'property', 'asset', 'policy', 'employment', 'liability', 'improvement', 'home_system', 'claim'];

    /** Records that are documents' subjects themselves and also file them under their parent (an improvement or a home system and its property). */
    private const ALSO_PARENT = ['property_improvements', 'home_systems', 'insurance_claims'];

    /** @return list<array{0: string, 1: string}> [subject_type, subject_id] pairs */
    public static function subjectsFor(string $type, object $row): array
    {
        $out = [];
        $direct = array_search($type, Registry::SUBJECT_MAP, true);
        if ($direct && in_array($direct, self::LINKABLE, true)) {
            $out[] = [$direct, $row->id];
            if (! in_array($type, self::ALSO_PARENT, true)) {
                return $out;
            }
        }
        $def = Registry::get($type);
        $parent = $def['parent'] ?? null;
        $ref = $parent ? Registry::field($def['fields'][$parent])['ref'] : null;
        $subject = $ref ? array_search($ref, Registry::SUBJECT_MAP, true) : false;
        if ($subject && in_array($subject, self::LINKABLE, true) && ! empty($row->{$parent})) {
            $out[] = [$subject, (string) $row->{$parent}];
        }

        return $out;
    }

    /** Attach the documents; records with a document_id field also point at the first one when they have none. */
    public static function attach(AccessContext $ctx, array $documentIds, string $type, string $recordId): int
    {
        $documentIds = array_values(array_unique(array_filter($documentIds, 'is_string')));
        if (! $documentIds) {
            return 0;
        }
        $svc = new ResourceService($ctx);
        $row = DB::table($type)->where('workspace_id', $ctx->workspace->id)->where('id', $recordId)->first() ?? throw ApiError::notFound();
        $subjects = self::subjectsFor($type, $row);
        $n = 0;
        foreach ($documentIds as $docId) {
            $doc = $ctx->constrain(DB::table('documents'), 'vault', 'write')->whereNull('archived_at')->where('id', $docId)->first(['id']);
            if (! $doc) {
                throw new ApiError('validation_failed', 'A document to attach is missing or not yours to file.', 422);
            }
            foreach ($subjects as $subject) {
                if (! DB::table('document_links')->where('document_id', $doc->id)->where('subject_type', $subject[0])->where('subject_id', $subject[1])->whereNull('archived_at')->exists()) {
                    $svc->create('document_links', ['scope_id' => $row->scope_id, 'document_id' => $doc->id, 'subject_type' => $subject[0], 'subject_id' => $subject[1],
                        'role' => isset($row->kind) ? mb_substr((string) $row->kind, 0, 64) : null]);
                    $n++;
                }
            }
        }
        if (isset(Registry::get($type)['fields']['document_id']) && property_exists($row, 'document_id') && ! $row->document_id) {
            $fresh = DB::table($type)->find($recordId);
            $svc->update($type, $recordId, ['document_id' => $documentIds[0]], (int) $fresh->edit_version);
        }

        return $n;
    }
}
