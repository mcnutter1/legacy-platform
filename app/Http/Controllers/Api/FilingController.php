<?php

namespace App\Http\Controllers\Api;

use App\Services\Filings\FilingConfirmations;
use App\Services\Filings\FilingService;
use App\Services\Reports\ReportService;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** Business filings: which rules apply to an entity, keeping its calendar current, and the packet for one filing. */
class FilingController extends ApiController
{
    public function rules(string $entity): JsonResponse
    {
        return $this->ok((new FilingService($this->ctx()))->rules($entity));
    }

    public function sync(string $entity): JsonResponse
    {
        return $this->ok((new FilingService($this->ctx()))->sync($entity));
    }

    public function packet(string $filing): JsonResponse
    {
        return $this->ok((new FilingService($this->ctx()))->packet($filing));
    }

    /** Look for the agency's emailed confirmation of this filing (last 60 days of the inbox). */
    public function checkInbox(string $filing): JsonResponse
    {
        (new FilingService($this->ctx()))->packet($filing);
        $r = (new FilingConfirmations($this->ctx()))->scan($filing);

        return $this->ok($r ?? ['status' => 'not_found']);
    }

    /** The packet as a printable worksheet (rendered on request; no process spawn). */
    public function worksheet(string $filing): Response
    {
        $p = (new FilingService($this->ctx()))->packet($filing);
        $o = $p['obligation'];
        $money = fn ($v) => $v === null || $v === '' ? '—' : (str_starts_with((string) $v, '-') ? '−$' : '$').number_format(abs((float) $v), 2);
        $date = fn ($v) => $v ? Carbon::parse((string) $v)->format('M j, Y') : '—';
        $r = [
            'eyebrow' => 'Filing worksheet · '.($p['rule']['authority'] ?? $o['jurisdiction'] ?? ''), 'title' => (string) $o['title'],
            'subtitle' => implode(' · ', array_filter([$p['entity']['name'] ?? null, $o['form'] ?? null, $o['period'] ? 'Period '.$o['period'] : null])),
            'highlights' => array_values(array_filter([['Due', $date($o['due_on'])], ['Fee', $money($o['fee'] ?? null)], ['Status', ucfirst((string) $o['status'])],
                $o['filed_on'] ? ['Filed', $date($o['filed_on'])] : null])),
            'groups' => array_filter(['Entity facts for the form' => $p['facts'], 'Filing' => array_values(array_filter([['Form', $o['form'] ?? null], ['Authority', $p['rule']['authority'] ?? null],
                ['Portal', $o['portal_url'] ?? null], ['Period', $o['period_start'] ? $date($o['period_start']).' – '.$date($o['period_end']) : null], ['Confirmation', $o['confirmation'] ?? null],
                ['Amount paid', $o['amount_paid'] !== null ? $money($o['amount_paid']) : null]], fn ($x) => $x[1] !== null))]),
            'text' => array_filter(['Before you file' => $p['rule'] ? '☐ '.implode("\n☐ ", $p['rule']['checklist']) : null, 'Check first' => $p['warnings'] ? '• '.implode("\n• ", $p['warnings']) : null,
                'About this filing' => $p['rule'] ? $p['rule']['note']."\nSource: ".$p['rule']['source'].' (rules '.$p['rule']['version'].')' : null, 'Notes' => $o['notes'] ?? null]),
            'sections' => array_map(fn ($f) => ['title' => $f['title'], 'more' => false,
                'columns' => array_map(fn ($k) => ['label' => ucfirst(str_replace('_', ' ', $k)), 'num' => in_array($k, ['amount', 'lines'], true), 'nowrap' => false], array_keys($f['rows'][0] ?? ['line' => 1, 'amount' => 1])),
                'rows' => array_map(fn ($row) => array_map(fn ($k, $v) => $k === 'amount' ? $money($v) : (string) $v, array_keys($row), $row), $f['rows']),
                'total' => isset($f['total']) ? array_merge(['Total'], array_fill(0, max(0, count($f['rows'][0] ?? []) - 2), ''), [$money($f['total'])]) : null], $p['figures']),
            'workspace' => $this->ctx()->workspace->name, 'printed_by' => $this->ctx()->user->name, 'printed_at' => now()->format('M j, Y g:i A T'),
        ];
        Audit::log('filing.worksheet_printed', 'legal_obligations', $filing, [], scopeId: $o['scope_id'] ?? null);
        $pdf = app(ReportService::class)->pdf(view('reports.record', ['r' => $r])->render(), true);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.Str::slug((string) $o['title']).'-worksheet.pdf"',
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
