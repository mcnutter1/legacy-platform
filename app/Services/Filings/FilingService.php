<?php

namespace App\Services\Filings;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Services\BusinessService;
use App\Services\Inbound\InboundMail;
use App\Services\Inbound\InboundStore;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Confidential;
use App\Support\Dec;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps each entity's filing calendar current from FilingRules (creating upcoming periods, adopting matching filings
 * entered by hand, rolling forward once one is filed, retiring generated ones that no longer apply) and prepares a
 * filing packet: the rule, a checklist, the entity facts the form asks for and figures from the books. Filing itself
 * happens on the agency's portal; nothing is submitted from here.
 */
final class FilingService
{
    public const TYPES = ['legal_entities', 'legal_obligations'];

    public const OPEN = ['open', 'prepared', 'extended'];

    /** Schedule C expense lines by the books' tax-line keys. */
    private const SCHEDULE_C_LINES = ['advertising' => 'Advertising (line 8)', 'car_truck' => 'Car and truck expenses (line 9)', 'commissions' => 'Commissions and fees (line 10)',
        'contract_labor' => 'Contract labor (line 11)', 'depreciation' => 'Depreciation (line 13)', 'insurance' => 'Insurance, other than health (line 15)', 'interest' => 'Interest (line 16)',
        'legal_professional' => 'Legal and professional services (line 17)', 'office' => 'Office expense (line 18)', 'rent' => 'Rent or lease (line 20)', 'repairs' => 'Repairs and maintenance (line 21)',
        'supplies' => 'Supplies (line 22)', 'taxes_licenses' => 'Taxes and licenses (line 23)', 'travel' => 'Travel (line 24a)', 'meals' => 'Deductible meals (line 24b)',
        'utilities' => 'Utilities (line 25)', 'wages' => 'Wages (line 26)', 'other' => 'Other expenses (line 27a)'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** Save hook: entity facts changed, or a filing was filed → refresh that entity's calendar. */
    public static function afterSave(AccessContext $ctx, string $type, string $id): void
    {
        $entityId = $type === 'legal_entities' ? $id : DB::table('legal_obligations')->where('id', $id)->value('entity_id');
        if ($entityId && $ctx->can('governance', 'write', (string) DB::table('legal_entities')->where('id', $entityId)->value('scope_id'))) {
            (new self($ctx))->sync($entityId);
        }
    }

    private function entity(string $id, string $action = 'read'): object
    {
        if (! $this->ctx->canAny('governance')) {
            throw ApiError::notFound();
        }

        return $this->ctx->constrain(DB::table('legal_entities'), 'governance', $action)->whereNull('archived_at')->where('id', $id)->first() ?? throw ApiError::notFound();
    }

    private function owners(string $entityId): array
    {
        return DB::table('ownership_interests')->where('subject_type', 'entity')->where('subject_id', $entityId)->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', now()->toDateString()))->get(['owner_type', 'owner_id', 'fraction'])->all();
    }

    /** Every rule with whether it applies to this entity and why. */
    public function rules(string $entityId): array
    {
        $e = $this->entity($entityId);
        $owners = $this->owners($e->id);

        return array_map(function ($r) use ($e, $owners) {
            [$ok, $why] = FilingRules::applies($r, $e, $owners);

            return ['key' => $r['key'], 'title' => $r['title'], 'form' => $r['form'], 'authority' => $r['authority'], 'jurisdiction' => $r['jurisdiction'], 'cadence' => $r['cadence'],
                'fee' => is_numeric($r['fee']) ? $r['fee'] : null, 'applies' => $ok, 'reason' => $why, 'note' => $r['note'], 'source' => $r['source'], 'portal' => $r['portal']];
        }, FilingRules::all());
    }

    /**
     * Create the upcoming periods of every applicable rule, adopt matching hand-entered filings and retire generated
     * open ones whose rule no longer applies. Idempotent. Returns counts.
     */
    public function sync(string $entityId, ?CarbonImmutable $today = null): array
    {
        $e = $this->entity($entityId, 'write');
        $today ??= CarbonImmutable::today();
        $stats = ['created' => 0, 'adopted' => 0, 'updated' => 0, 'retired' => 0];
        if (! $e->auto_filings || $e->status === 'dissolved') {
            return $stats;
        }
        $owners = $this->owners($e->id);
        $existing = DB::table('legal_obligations')->where('entity_id', $e->id)->whereNull('archived_at')->get();
        $applicable = [];
        foreach (FilingRules::all() as $r) {
            [$ok] = FilingRules::applies($r, $e, $owners);
            if (! $ok) {
                continue;
            }
            $applicable[] = $r['key'];
            foreach (FilingRules::periods($r, $e, $today) as [$period, $start, $end, $due]) {
                $vals = ['title' => $r['title'].' — '.$period, 'kind' => $r['kind'], 'jurisdiction' => $r['jurisdiction'], 'form' => $r['form'], 'authority' => $r['authority'],
                    'recurrence' => match ($r['cadence']) {
                        'annual' => 'annual', 'quarterly' => 'quarterly', default => 'monthly'
                    }, 'period' => $period, 'period_start' => $start,
                    'period_end' => $end, 'fee' => $this->fee($r, $owners), 'portal_url' => $r['portal'], 'rule_key' => $r['key']];
                $mine = $existing->first(fn ($o) => $o->rule_key === $r['key'] && $o->period === $period);
                if ($mine) {
                    // Keep what the family changed (title, due date after an extension); fill what's missing.
                    $fill = array_filter(['form' => $mine->form ? null : $vals['form'], 'authority' => $mine->authority ? null : $vals['authority'], 'portal_url' => $mine->portal_url ? null : $vals['portal_url'],
                        'period_start' => $mine->period_start ? null : $start, 'period_end' => $mine->period_end ? null : $end]);
                    if ($fill) {
                        $this->write($mine, $fill);
                        $stats['updated']++;
                    }

                    continue;
                }
                $manual = $existing->first(fn ($o) => ! $o->rule_key && preg_match($r['adopt'], (string) $o->title) && $o->jurisdiction && str_contains(strtoupper((string) $o->jurisdiction), $r['jurisdiction'])
                    && abs(CarbonImmutable::parse($o->due_on)->diffInDays(CarbonImmutable::parse($due), false)) <= 45);
                if ($manual) {
                    $this->write($manual, $vals + ['generated' => false, 'due_on' => $manual->due_on]);
                    $manual->rule_key = $r['key'];
                    $manual->period = $period;
                    $stats['adopted']++;

                    continue;
                }
                DB::table('legal_obligations')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $e->workspace_id, 'scope_id' => $e->scope_id, 'entity_id' => $e->id,
                    'due_on' => $due, 'status' => 'open', 'generated' => true, 'responsible_person_id' => $this->responsible($e->id, $owners),
                    'edit_version' => 1, 'created_by' => $this->ctx->user->id, 'updated_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                $stats['created']++;
            }
        }
        foreach ($existing->where('generated', true)->whereIn('status', ['open']) as $o) {
            if ($o->rule_key && ! in_array($o->rule_key, $applicable, true)) {
                $this->write($o, ['status' => 'na', 'notes' => Confidential::seal(trim(Confidential::open($o->notes)."\nNo longer applies to this entity (set to not applicable ".now()->toDateString().').'))]);
                $stats['retired']++;
            }
        }
        if (array_sum($stats)) {
            Audit::log('filings.synced', 'legal_entities', $e->id, $stats + ['rules' => FilingRules::VERSION], scopeId: $e->scope_id);
        }

        return $stats;
    }

    private function write(object $row, array $vals): void
    {
        DB::table('legal_obligations')->where('id', $row->id)->update($vals + ['edit_version' => DB::raw('edit_version + 1'), 'updated_by' => $this->ctx->user->id, 'updated_at' => now()]);
    }

    private function fee(array $rule, array $owners): ?string
    {
        if ($rule['fee'] === 'partnership_fee') {
            return count($owners) > 2 ? Dec::norm((string) min(250000, 150 * count($owners))) : null;
        }

        return $rule['fee'] !== null ? Dec::norm($rule['fee']) : null;
    }

    private function responsible(string $entityId, array $owners): ?string
    {
        $manager = DB::table('control_roles')->where('entity_id', $entityId)->whereIn('role', ['manager', 'officer', 'trustee'])->whereNull('effective_to')->value('person_id');

        return $manager ?? collect($owners)->firstWhere('owner_type', 'person')?->owner_id;
    }

    /** Everything needed to file: the rule, checklist, entity facts, figures from the books and what's missing. */
    public function packet(string $obligationId): array
    {
        $rs = new ResourceService($this->ctx);
        $o = $rs->present(Registry::get('legal_obligations'), $rs->find('legal_obligations', $obligationId));
        $rule = $o['rule_key'] ? FilingRules::get((string) $o['rule_key']) : null;
        $e = $o['entity_id'] ? $this->entity((string) $o['entity_id']) : null;
        $warnings = [];
        $facts = [];
        $figures = [];
        if ($e) {
            $roles = DB::table('control_roles')->where('entity_id', $e->id)->whereNull('effective_to')->whereNull('archived_at')->get(['person_id', 'role'])->groupBy('person_id')
                ->map(fn ($rs, $pid) => $this->person((string) $pid).' ('.$rs->pluck('role')->unique()->map(fn ($r) => str_replace('_', ' ', $r))->implode(', ').')')->implode('; ');
            $owners = collect($this->owners($e->id))->map(fn ($w) => ($w->owner_type === 'person' ? $this->person($w->owner_id) : $this->entityName($w->owner_id)).' — '.rtrim(rtrim(number_format((float) $w->fraction * 100, 2), '0'), '.').'%')->implode(', ');
            $facts = array_values(array_filter([
                ['Legal name', $e->name], ['Entity type', strtoupper((string) $e->kind) === 'LLC' ? 'LLC' : ucfirst(str_replace('_', ' ', (string) $e->kind))],
                ['Tax classification', $e->tax_classification ? ucfirst(str_replace('_', ' ', $e->tax_classification)) : null], ['Formed', $e->formed_on ? CarbonImmutable::parse($e->formed_on)->format('M j, Y').' in '.$e->jurisdiction : null],
                ['State entity ID', $e->state_entity_id], ['EIN', $e->ein_last4 ? '••-•••'.Confidential::open($e->ein_last4) : null], ['NAICS code', $e->naics_code],
                ['Registered agent', $e->registered_agent], ['Principal address', Confidential::open($e->principal_address)], ['Fiscal year end', $e->fiscal_year_end],
                ['Owners', $owners ?: null], ['Managers, members & officers', $roles ?: null],
            ], fn ($p) => $p[1] !== null && $p[1] !== ''));
            $need = match ($rule['packet'] ?? 'none') {
                'annual_report' => ['state_entity_id' => 'State entity ID', 'principal_address' => 'Principal address', 'naics_code' => 'NAICS code', 'registered_agent' => 'Registered agent'],
                'schedule_c', 'entity_return', 'contractors', 'payroll', 'sales_tax' => ['ein_last4' => 'EIN'],
                default => [],
            };
            foreach ($need as $col => $label) {
                if (! $e->{$col}) {
                    $warnings[] = "Add the {$label} on the entity; the form asks for it.";
                }
            }
            $figures = $this->figures($rule['packet'] ?? 'none', $e, $o, $warnings);
        }
        if (in_array($o['status'], self::OPEN, true) && $o['due_on'] < now()->toDateString()) {
            $warnings[] = 'This is past due. File as soon as possible; late fees and interest may apply.';
        }

        $steps = $rule && $e ? $this->steps($rule, $e, $o, $facts, $figures) : [];
        $inbox = collect($steps)->firstWhere('source', 'inbox')['value'] ?? null;

        return ['obligation' => $o, 'entity' => $e ? ['id' => $e->id, 'name' => $e->name] : null, 'facts' => $facts, 'figures' => $figures, 'warnings' => $warnings,
            'steps' => $steps, 'inbox_address' => $inbox,
            'rule' => $rule ? array_intersect_key($rule, array_flip(['key', 'title', 'form', 'authority', 'note', 'source', 'checklist', 'portal'])) + ['version' => FilingRules::VERSION] : null,
            'note' => 'Prepared from the records on file. Filing happens on the agency’s portal; record the confirmation here afterwards.'];
    }

    /**
     * The portal's fields in order with the value to enter (null = enter by hand). The confirmation email step is the
     * family's inbox address, so the agency's receipt comes back here and FilingConfirmations closes the filing.
     */
    private function steps(array $rule, object $e, array $o, array $facts, array $figures): array
    {
        $fact = fn (string $label) => collect($facts)->firstWhere(0, $label)[1] ?? null;
        $line = function (string $re) use ($figures) {
            foreach ($figures as $f) {
                foreach ($f['rows'] as $r) {
                    if (isset($r['line']) && preg_match($re, (string) $r['line'])) {
                        return $r['amount'];
                    }
                }
                if (isset($f['total']) && $re === '/gross/i' && ! isset($f['rows'][0]['line'])) {
                    return $f['total'];
                }
            }

            return null;
        };
        $money = fn ($v) => $v === null ? null : '$'.number_format((float) $v, 2);
        $out = [];
        foreach ($rule['steps'] ?? [] as [$label, $source, $hint]) {
            $value = match (true) {
                $source === null => null,
                str_starts_with($source, 'entity:') => match (substr($source, 7)) {
                    'principal_address' => Confidential::open($e->principal_address),
                    default => $e->{substr($source, 7)} ?? null,
                },
                $source === 'roles' => $fact('Managers, members & officers') ?? $fact('Owners'),
                $source === 'inbox' => $this->inboxAddress($e->scope_id),
                $source === 'fee' => $o['fee'] !== null ? $money($o['fee']) : null,
                $source === 'period_range' => $o['period_start'] ? CarbonImmutable::parse($o['period_start'])->format('M j, Y').' – '.CarbonImmutable::parse($o['period_end'])->format('M j, Y').' ('.$o['period'].')' : $o['period'],
                $source === 'figure:gross' => $money($line('/gross/i')),
                $source === 'figure:net' => $money($line('/net profit/i')),
                default => null,
            };
            $out[] = ['label' => $label, 'value' => $value !== null && $value !== '' ? (string) $value : null, 'hint' => $hint, 'source' => $source,
                'missing' => $source !== null && ($value === null || $value === '')];
        }

        return $out;
    }

    /** The family member's emailed-imports address for this scope (or any of theirs). */
    private function inboxAddress(string $scopeId): ?string
    {
        if (! InboundStore::configured()) {
            return null;
        }
        $rows = DB::table('inbound_addresses')->where('workspace_id', $this->ctx->workspace->id)->where('membership_id', $this->ctx->membership->id)
            ->where('active', true)->whereNull('archived_at')->whereIn('scope_id', $this->ctx->scopeIds('vault', 'write'))->get(['scope_id', 'local_part']);
        $a = $rows->firstWhere('scope_id', $scopeId) ?? $rows->first();

        return $a ? $a->local_part.'@'.InboundMail::domain() : null;
    }

    /** Figures from the books for the filing's period. */
    private function figures(string $packet, object $e, array $o, array &$warnings): array
    {
        if (! in_array($packet, ['schedule_c', 'entity_return', 'contractors', 'payroll', 'sales_tax'], true) || ! $this->ctx->canAny('ledger')) {
            return [];
        }
        $from = $o['period_start'] ?? null;
        $to = $o['period_end'] ?? null;
        if (! $from || ! $to) {
            return [];
        }
        $lines = fn () => $this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger')->where('entity_id', $e->id)->whereNull('archived_at')->whereBetween('posted_on', [$from, $to]);
        $count = $lines()->count();
        if (! $count) {
            $warnings[] = 'No bookkeeping lines for this period yet; connect or import the books before filing.';
        }
        $byAccount = fn (array $types, ?string $re = null) => $lines()->whereIn('account_type', $types)->selectRaw('account_type, MAX(account_name) as account, SUM(amount) as total, COUNT(*) as n')
            ->groupBy('account_type', 'account_ref')->get()->filter(fn ($r) => ! $re || preg_match($re, (string) $r->account))
            ->map(fn ($r) => ['section' => $r->account_type, 'account' => $r->account ?: 'Uncategorized', 'lines' => (int) $r->n, 'amount' => Dec::round(Dec::abs(Dec::norm((string) $r->total)), 2)])->values()->all();
        $sum = fn (array $rows) => Dec::round(Dec::add('0', ...array_map(fn ($r) => (string) $r['amount'], $rows)), 2);

        if (in_array($packet, ['schedule_c', 'entity_return'], true)) {
            $y = (int) substr($to, 0, 4);
            $sc = (new BusinessService($this->ctx))->show($e->id, $y)['schedule_c'];
            $rows = [['line' => 'Gross receipts (line 1)', 'amount' => $sc['gross']], ['line' => 'Returns and allowances (line 2)', 'amount' => $sc['returns']], ['line' => 'Cost of goods sold (line 4)', 'amount' => $sc['cogs']]];
            foreach ($sc['expenses'] as $k => $v) {
                $rows[] = ['line' => self::SCHEDULE_C_LINES[$k] ?? ucfirst(str_replace('_', ' ', (string) $k)), 'amount' => $v];
            }
            $rows[] = ['line' => 'Net profit or (loss) (line 31)', 'amount' => $sc['net']];
            if ($sc['unmapped']) {
                $warnings[] = "{$sc['unmapped']} account(s) aren’t mapped to a tax line yet; map them on the business’s Taxes tab.";
            }

            return [['title' => $packet === 'schedule_c' ? "Schedule C from the books, {$y}" : "Income statement from the books, {$y} (Schedule C lines as a guide)", 'rows' => $rows,
                'note' => 'Cash basis, from categorized bookkeeping lines. Confirm with year-end adjustments before filing.']];
        }
        if ($packet === 'sales_tax') {
            $income = $byAccount(['income']);

            return [['title' => 'Gross receipts for the period', 'rows' => $income, 'total' => $sum($income),
                'note' => 'Separate taxable sales from exempt sales (and resale with certificates) before filing; the books don’t record which sales were taxed.']];
        }
        if ($packet === 'contractors') {
            $paid = $byAccount(['expense', 'cogs'], '/contract|subcontract|freelanc|1099|outside serv|professional|consult|labor/i');
            $paid || $warnings[] = 'No contractor or professional-services accounts found in the books for the year.';

            return [['title' => 'Contractor and professional-services spending', 'rows' => $paid, 'total' => $sum($paid),
                'note' => 'Totals by account; the 1099s need the amount paid to each person. Use W-9s and vendor reports for payees above the threshold.']];
        }
        $payroll = $byAccount(['expense', 'cogs'], '/payroll|wage|salar|officer comp|payroll tax|fica|futa|suta/i');

        return [['title' => 'Payroll in the books for the period', 'rows' => $payroll, 'total' => $sum($payroll),
            'note' => 'From the books; your payroll provider’s quarterly report is the source of truth.']];
    }

    private function person(?string $id): string
    {
        $name = $id && $this->ctx->canAny('household') ? $this->ctx->constrain(DB::table('persons'), 'household')->where('id', $id)->value('display_name') : null;

        return (string) $name ?: 'A family member';
    }

    private function entityName(?string $id): string
    {
        return (string) ($id ? $this->ctx->constrain(DB::table('legal_entities'), 'governance')->where('id', $id)->value('name') : null) ?: 'An entity';
    }
}
