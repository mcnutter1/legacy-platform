<?php

namespace App\Services\Reports;

use App\Jobs\JobService;
use App\Services\VaultService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Domains;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Report packages: a formatted PDF report, CSV tables (formula-escaped) and a JSON manifest, zipped and stored in the
 * vault, with the PDF also stored on its own so it can be opened without unzipping. Contents come from Packages.
 */
final class ReportService
{
    public const KINDS = ['net_worth', 'real_estate_portfolio', 'insurance_review', 'insurer_package', 'cpa_package', 'benefits_summary', 'wealth_bridge',
        'retirement_report', 'beneficiary_report', 'counsel_binder', 'emergency_binder', 'action_plan'];

    public const REDACTIONS = ['account_numbers', 'identity', 'addresses', 'beneficiaries', 'tax'];

    public function request(AccessContext $ctx, string $kind, array $params): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new ApiError('validation_failed', 'Unknown report type.');
        }
        $scopeId = (string) ($params['scope_id'] ?? '');
        if (! $ctx->can('reports', 'write', $scopeId)) {
            throw ApiError::forbidden('You cannot create reports in that scope.');
        }
        foreach (Domains::REPORT_DEPENDENCIES[$kind] ?? [] as $d) {
            if (! $ctx->canAny($d)) {
                throw ApiError::forbidden('This report depends on '.Domains::LABELS[$d].' data you cannot access.');
            }
        }
        $redactions = array_values(array_intersect((array) ($params['redactions'] ?? ($kind === 'insurer_package' ? ['tax', 'beneficiaries', 'identity', 'account_numbers'] : ['account_numbers'])), self::REDACTIONS));
        $id = (string) Str::ulid();
        DB::table('report_manifests')->insert([
            'id' => $id, 'workspace_id' => $ctx->workspace->id, 'scope_id' => $scopeId, 'kind' => $kind,
            'title' => mb_substr((string) ($params['title'] ?? (Packages::KINDS[$kind][0] ?? ucwords(str_replace('_', ' ', $kind))).' — '.($params['as_of'] ?? now()->toDateString())), 0, 255),
            'params' => json_encode(array_diff_key($params, ['scope_id' => 1, 'redactions' => 1])), 'as_of' => $params['as_of'] ?? now()->toDateString(),
            'currency' => $ctx->workspace->base_currency, 'redactions' => json_encode($redactions), 'status' => 'pending',
            'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1,
        ]);
        $job = app(JobService::class)->enqueue($ctx, 'report.build', ['manifest_id' => $id], 'report_manifest', $id, $scopeId);
        DB::table('report_manifests')->where('id', $id)->update(['job_id' => $job->id]);
        Audit::log('report.requested', 'report_manifest', $id, ['kind' => $kind, 'redactions' => $redactions], scopeId: $scopeId);

        return ['manifest_id' => $id, 'job' => $job->present()];
    }

    /** Build the package for a manifest (runs in the worker with the initiator's re-checked context). */
    public function build(AccessContext $ctx, string $manifestId): array
    {
        $m = DB::table('report_manifests')->find($manifestId);
        $params = json_decode((string) $m->params, true) ?: [];
        $red = json_decode((string) $m->redactions, true) ?: [];
        $pkg = (new Packages($ctx, $red))->build($m->kind, $params, (string) $m->as_of);
        $manifest = [
            'report_id' => $m->id, 'kind' => $m->kind, 'title' => $m->title, 'workspace' => $ctx->workspace->name, 'as_of' => $m->as_of,
            'currency' => $m->currency, 'generated_at' => now()->toIso8601String(), 'generated_by' => $ctx->user->name, 'redactions' => $red,
            'source_scope' => ['scope_ids' => array_values(array_unique(array_merge([], ...array_map(fn ($d) => $ctx->scopeIds($d), Domains::REPORT_DEPENDENCIES[$m->kind] ?? ['reports']))))],
            'run_ids' => $pkg['runs'], 'highlights' => $pkg['highlights'], 'files' => [], 'tables' => [], 'methodology' => $pkg['methodology'], 'engine_release' => config('legacy.release'),
        ];
        $slug = Str::slug($m->title);
        $zipPath = tempnam(sys_get_temp_dir(), 'rpt');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);
        foreach ($pkg['sections'] as $name => $sec) {
            $csv = $this->csv($sec['rows']);
            $zip->addFromString("tables/{$name}.csv", $csv);
            $manifest['tables'][] = ['name' => $name, 'title' => $sec['title'], 'rows' => count($sec['rows']), 'file' => "tables/{$name}.csv", 'sha256' => hash('sha256', $csv)];
        }
        $html = view('reports.package', ['manifest' => $manifest, 'label' => Packages::KINDS[$m->kind][0] ?? $m->kind, 'blurb' => Packages::KINDS[$m->kind][1] ?? null,
            'sections' => array_map(fn ($sec) => $sec + PackageFormat::table($sec['rows']), $pkg['sections'])])->render();
        $pdf = $this->pdf($html, true, PackageFormat::landscape($pkg['sections']));
        $zip->addFromString("{$slug}.pdf", $pdf);
        $manifest['files'] = ["{$slug}.pdf", ...array_column($manifest['tables'], 'file'), 'manifest.json'];
        $manifest['pdf_sha256'] = hash('sha256', $pdf);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->close();
        $bytes = file_get_contents($zipPath);
        @unlink($zipPath);
        $vault = app(VaultService::class);
        $stored = $vault->store($ctx, $bytes, ['scope_id' => $m->scope_id, 'filename' => $slug.'.zip', 'title' => $m->title,
            'doc_type' => 'report', 'origin' => 'generated', 'allow_duplicate' => true]);
        $storedPdf = $vault->store($ctx, $pdf, ['scope_id' => $m->scope_id, 'filename' => $slug.'.pdf', 'title' => $m->title.' (PDF)',
            'doc_type' => 'report', 'origin' => 'generated', 'allow_duplicate' => true]);
        // Generated by the application itself: no external content, so they skip quarantine.
        foreach ([$stored, $storedPdf] as $st) {
            DB::table('documents')->where('id', $st['document_id'])->update(['status' => 'ready']);
            DB::table('document_versions')->where('id', $st['version_id'])->update(['scan_status' => 'clean', 'scan_engine' => 'generated']);
        }
        DB::table('report_manifests')->where('id', $m->id)->update(['status' => 'ready', 'document_id' => $stored['document_id'], 'pdf_document_id' => $storedPdf['document_id'],
            'sha256' => $stored['sha256'], 'run_ids' => json_encode($manifest['run_ids']), 'source_scope' => json_encode($manifest['source_scope']), 'updated_at' => now()]);

        return ['manifest_id' => $m->id, 'document_id' => $stored['document_id'], 'pdf_document_id' => $storedPdf['document_id'], 'tables' => count($manifest['tables'])];
    }

    public function csv(array $rows): string
    {
        $fh = fopen('php://temp', 'w+');
        if ($rows) {
            fputcsv($fh, array_keys($rows[0]), ',', '"', '');
            foreach ($rows as $r) {
                fputcsv($fh, array_map([$this, 'cell'], array_values($r)), ',', '"', '');
            }
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    /** Neutralize spreadsheet formula injection while keeping numeric cells numeric. */
    public function cell(mixed $v): string
    {
        if (is_array($v)) {
            $v = json_encode($v);
        }
        $s = (string) ($v ?? '');
        if ($s !== '' && ! preg_match('/^-?\d+(\.\d+)?$/', $s) && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$s;
        }

        return $s;
    }

    public function pdf(string $html, bool $pageNumbers = false, bool $landscape = false): string
    {
        $opts = new Options;
        $opts->set('isRemoteEnabled', false);
        $opts->set('isPhpEnabled', false);
        $opts->set('chroot', resource_path('views/reports'));
        $d = new Dompdf($opts);
        $d->loadHtml($html);
        $d->setPaper('letter', $landscape ? 'landscape' : 'portrait');
        $d->render();
        if ($pageNumbers) {
            $canvas = $d->getCanvas();
            $font = $d->getFontMetrics()->getFont('DejaVu Sans');
            $text = 'Page {PAGE_NUM} of {PAGE_COUNT}';
            $w = $d->getFontMetrics()->getTextWidth('Page 99 of 99', $font, 6);
            $canvas->page_text($canvas->get_width() - 36 - $w, $canvas->get_height() - 27, $text, $font, 6, [0.48, 0.53, 0.58]);
        }

        return (string) $d->output();
    }
}
