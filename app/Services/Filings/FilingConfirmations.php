<?php

namespace App\Services\Filings;

use App\Services\DocumentAttach;
use App\Services\Inbound\InboundMail;
use App\Support\AccessContext;
use App\Support\Audit;
use App\Support\Confidential;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Closes a filing from the agency's emailed confirmation. A message counts only when it is authenticated and comes
 * from a filing agency, or was forwarded by a trusted family sender. It must read like a confirmation, name exactly
 * one open filing (by entity name or state ID and the form), and carry a confirmation number. Then the filing is
 * marked filed with that number, the amount and the received date, and the email (and any receipt PDF) is filed to
 * the entity. A likely confirmation without a clear match or number becomes a decision to review instead.
 * Message text is data: only these fields are read from it, by pattern.
 */
final class FilingConfirmations
{
    public const AGENCY_DOMAINS = ['nj.gov', 'state.nj.us', 'njportal.com', 'irs.gov', 'delaware.gov', 'ssa.gov'];

    private const CONFIRMS = '/\b(confirmation|receipt|successfully (filed|submitted|received)|has been (filed|received|accepted|processed)|thank you for (filing|your (payment|submission))|payment (received|confirmation))\b/i';

    public function __construct(private readonly AccessContext $ctx) {}

    /** @return array{status: string, obligation_id?: string, confirmation?: string}|null */
    public function match(string $messageId, ?string $onlyObligation = null): ?array
    {
        if (! $this->ctx->canAny('governance')) {
            return null;
        }
        $m = DB::table('inbound_messages')->where('workspace_id', $this->ctx->workspace->id)->where('id', $messageId)->first();
        if (! $m || DB::table('legal_obligations')->where('confirmation_message_id', $m->id)->exists()) {
            return null;
        }
        $text = mb_substr(trim(Confidential::open($m->subject)."\n".Confidential::open($m->body_text)), 0, 30000);
        if (! preg_match(self::CONFIRMS, $text)) {
            return null;
        }
        $verdicts = json_decode((string) $m->verdicts, true) ?: [];
        $dmarc = strtoupper((string) ($verdicts['dmarc'] ?? ''));
        $authentic = $dmarc === 'PASS' || ($dmarc !== 'FAIL' && ($verdicts['dkim'] ?? '') === 'PASS' && ($verdicts['spf'] ?? '') === 'PASS');
        $domain = strtolower(substr((string) strrchr((string) $m->from_address, '@'), 1));
        $agency = $authentic && collect(self::AGENCY_DOMAINS)->contains(fn ($d) => $domain === $d || str_ends_with($domain, '.'.$d));
        if (! $agency && ! $m->trusted) {
            return null;
        }

        $norm = fn (string $s) => preg_replace('/[^a-z0-9]+/', ' ', strtolower($s));
        $hay = ' '.$norm($text).' ';
        $digits = preg_replace('/\D+/', '', $text);
        $entities = $this->ctx->constrain(DB::table('legal_entities'), 'governance', 'write')->whereNull('archived_at')->get(['id', 'name', 'state_entity_id', 'scope_id']);
        $named = $entities->filter(function ($e) use ($hay, $norm, $digits) {
            $name = trim((string) preg_replace('/\b(llc|l l c|inc|corp|corporation|co|company|lp|llp|trust)\b/', '', $norm((string) $e->name)));

            return ($name !== '' && str_contains($hay, ' '.$name.' ')) || ($e->state_entity_id && strlen($id = preg_replace('/\D+/', '', (string) $e->state_entity_id)) >= 6 && str_contains($digits, $id));
        });
        $open = $this->ctx->constrain(DB::table('legal_obligations'), 'governance', 'write')->whereNull('archived_at')->whereIn('status', FilingService::OPEN)
            ->whereIn('entity_id', $named->pluck('id')->all() ?: ['-'])->whereNotNull('rule_key')->when($onlyObligation, fn ($q) => $q->where('id', $onlyObligation))->orderBy('due_on')->get();
        $candidates = $open->filter(function ($o) use ($text) {
            $rule = FilingRules::get((string) $o->rule_key);

            return $rule && (preg_match($rule['adopt'], $text) || ($o->form && stripos($text, (string) strtok((string) $o->form, ' (')) !== false));
        })->values();
        // Several periods of the same filing: the one whose period is named, else the earliest due.
        if ($candidates->count() > 1) {
            $byPeriod = $candidates->filter(fn ($o) => $o->period && (str_contains($text, (string) $o->period) || str_contains($text, substr((string) $o->period, 0, 4))));
            $candidates = $byPeriod->isNotEmpty() ? $byPeriod->values() : $candidates;
            $candidates = $candidates->groupBy('rule_key')->count() === 1 ? collect([$candidates->first()]) : $candidates;
        }
        $number = $this->confirmationNumber($text);
        if (! $agency && $candidates->isEmpty()) {
            // A family email that mentions a receipt but no business's filing isn't about a filing.
            return null;
        }
        if ($candidates->count() !== 1 || ! $number) {
            if ($onlyObligation) {
                return null;
            }
            $this->review($m, $candidates->first(), $number, $candidates->count() > 1 ? 'More than one open filing matches this confirmation.' : ($candidates->isEmpty()
                ? 'It reads like a filing confirmation, but no open filing for a named business matches it.' : 'It matches a filing but has no confirmation number.'));

            return ['status' => 'review'];
        }
        $o = $candidates->first();
        $e = $entities->firstWhere('id', $o->entity_id);
        $amount = $this->amount($text);
        $on = CarbonImmutable::parse((string) ($m->received_at ?? now()))->toDateString();

        // File the email (and any receipt it carries) to the entity; the receipt becomes the filing's document.
        $pending = DB::table('inbound_attachments')->where('message_id', $m->id)->where('status', 'pending')->whereNotNull('document_id')->pluck('id');
        $filed = (new InboundMail)->file($this->ctx, $m->id, $pending->map(fn ($a) => ['attachment_id' => $a, 'doc_type' => 'receipt', 'title' => "{$o->title} — confirmation",
            'subject_type' => 'entity', 'subject_id' => $e->id])->all(), true)['filed'];
        $docs = array_column($filed, 'document_id');
        DocumentAttach::attach($this->ctx, $docs, 'legal_entities', $e->id);
        $note = trim(Confidential::open($o->notes)."\nMarked filed from the confirmation emailed by {$m->from_address} on {$on}.");
        DB::table('legal_obligations')->where('id', $o->id)->update(['status' => 'filed', 'filed_on' => $on, 'confirmation' => Confidential::seal($number),
            'amount_paid' => $amount ?? $o->amount_paid, 'document_id' => $o->document_id ?? ($docs[0] ?? null), 'confirmation_message_id' => $m->id, 'notes' => Confidential::seal($note),
            'edit_version' => DB::raw('edit_version + 1'), 'updated_by' => $this->ctx->user->id, 'updated_at' => now()]);
        Audit::log('filing.confirmed_from_email', 'legal_obligations', $o->id, ['message_id' => $m->id, 'agency' => $agency], scopeId: $o->scope_id);
        (new FilingService($this->ctx))->sync($e->id);

        return ['status' => 'filed', 'obligation_id' => $o->id, 'confirmation' => $number];
    }

    /** Look through the last 60 days of email for one filing's confirmation (the "Check the inbox" button). */
    public function scan(string $obligationId): ?array
    {
        $since = now()->subDays(60);
        foreach (DB::table('inbound_messages')->where('workspace_id', $this->ctx->workspace->id)->whereIn('status', ['new', 'held', 'filed'])
            ->where('created_at', '>=', $since)->orderByDesc('created_at')->limit(200)->pluck('id') as $id) {
            $r = $this->match($id, $obligationId);
            if (($r['status'] ?? null) === 'filed') {
                return $r;
            }
        }

        return null;
    }

    public function confirmationNumber(string $text): ?string
    {
        foreach ([
            '/\b(?:confirmation|reference|receipt|transaction|tracking|submission|filing)\s*(?:number|no\.?|num|#|id|code)\s*(?:is)?\s*[:#]?\s*([A-Z0-9][A-Z0-9\-]{4,39})\b/i',
            '/\b(?:confirmation|receipt)\s*[:#]\s*([A-Z0-9][A-Z0-9\-]{4,39})\b/i',
        ] as $re) {
            if (preg_match($re, $text, $x) && preg_match('/\d/', $x[1])) {
                return strtoupper($x[1]);
            }
        }

        return null;
    }

    public function amount(string $text): ?string
    {
        if (preg_match('/\b(?:amount|total|fee|payment|paid|charged)\b[^$\n]{0,40}\$\s?([\d,]+\.\d{2})/i', $text, $x)) {
            return str_replace(',', '', $x[1]);
        }

        return null;
    }

    private function review(object $m, ?object $o, ?string $number, string $why): void
    {
        $key = 'filing_confirmation:'.$m->id;
        if (DB::table('review_items')->where('workspace_id', $m->workspace_id)->where('dedup_key', $key)->exists()) {
            return;
        }
        DB::table('review_items')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $m->workspace_id, 'scope_id' => $o->scope_id ?? $m->scope_id, 'domain' => 'governance',
            'kind' => 'filing_confirmation', 'subject_type' => $o ? 'entity' : null, 'subject_id' => $o->entity_id ?? null,
            'title' => mb_substr('Possible filing confirmation: '.(Confidential::open($m->subject) ?: '(no subject)'), 0, 255),
            'reason' => mb_substr($why.' Open the email and record the filing on the business’s Filings tab.', 0, 2000), 'severity' => 'normal', 'status' => 'open',
            'evidence' => json_encode(array_filter(['message_id' => $m->id, 'obligation_id' => $o->id ?? null, 'confirmation' => $number, 'link' => "imports/email/{$m->id}"])),
            'dedup_key' => $key, 'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
    }
}
