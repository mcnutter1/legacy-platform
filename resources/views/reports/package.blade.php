<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $manifest['title'] }}</title>
<style>
  @page { margin: 54px 44px 60px; }
  body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 8.5px; color: #1f2933; line-height: 1.35; }
  .footer { position: fixed; bottom: -40px; left: 0; right: 0; font-size: 7.5px; color: #7b8794; border-top: 1px solid #e4e7eb; padding-top: 5px; }
  .eyebrow { font-size: 8px; letter-spacing: 1px; text-transform: uppercase; color: #486581; }
  h1 { font-size: 21px; margin: 2px 0 2px; color: #102a43; }
  .subtitle { color: #52606d; font-size: 10px; }
  .rule { border-bottom: 2px solid #102a43; margin: 10px 0 12px; }
  .highlights { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 8px; }
  .highlights td { background: #f0f4f8; border-radius: 4px; padding: 7px 9px; vertical-align: top; }
  .highlights .k { font-size: 7.5px; color: #627d98; text-transform: uppercase; letter-spacing: .5px; }
  .highlights .v { font-size: 13px; font-weight: bold; color: #102a43; margin-top: 2px; }
  .method { background: #f8fafc; border-left: 3px solid #bcccdc; padding: 6px 9px; color: #334e68; margin: 6px 0 10px; }
  .contents { margin: 4px 0 6px; }
  .contents td { padding: 1.5px 8px 1.5px 0; color: #334e68; }
  .contents td.n { color: #829ab1; text-align: right; }
  h2 { font-size: 11.5px; color: #102a43; margin: 16px 0 3px; padding-bottom: 3px; border-bottom: 1px solid #bcccdc; page-break-after: avoid; }
  h2 .count { color: #829ab1; font-weight: normal; font-size: 9px; }
  .sub { color: #7b8794; margin: 0 0 4px; }
  table.grid { width: 100%; border-collapse: collapse; }
  table.grid th { text-align: left; font-size: 7px; text-transform: uppercase; letter-spacing: .3px; color: #486581; background: #f0f4f8; padding: 4px 4px; border-bottom: 1px solid #bcccdc; }
  table.grid td { padding: 3px 4px; border-bottom: 1px solid #e4e7eb; vertical-align: top; word-wrap: break-word; }
  table.grid tr { page-break-inside: avoid; }
  table.grid .num { text-align: right; white-space: nowrap; }
  .keep { page-break-inside: avoid; }
  .note { color: #7b8794; font-size: 8px; margin-top: 3px; }
  .empty { color: #9aa5b1; font-style: italic; margin: 2px 0 0; }
</style>
</head>
<body>
<div class="footer">
  McNutt Legacy · {{ $manifest['workspace'] }} · Confidential · Report {{ $manifest['report_id'] }} · Generated {{ \Carbon\Carbon::parse($manifest['generated_at'])->setTimezone(config('app.display_timezone', 'America/New_York'))->format('M j, Y g:i A T') }} by {{ $manifest['generated_by'] }}
</div>

<div class="eyebrow">{{ $label }} · As of {{ \Carbon\Carbon::parse($manifest['as_of'])->format('F j, Y') }}</div>
<h1>{{ $manifest['title'] }}</h1>
<div class="subtitle">{{ $manifest['workspace'] }}@if($blurb) · {{ $blurb }}@endif</div>
@if(!empty($manifest['redactions']))<div class="subtitle">Redacted: {{ implode(', ', array_map(fn ($r) => str_replace('_', ' ', $r), $manifest['redactions'])) }}</div>@endif
<div class="rule"></div>

@if(count($manifest['highlights']))
<table class="highlights"><tr>
  @foreach($manifest['highlights'] as [$k, $v])
  <td style="width: {{ floor(100 / count($manifest['highlights'])) }}%"><div class="k">{{ $k }}</div><div class="v">{{ $v }}</div></td>
  @endforeach
</tr></table>
@endif

@if(!empty($manifest['methodology']))<div class="method">{{ $manifest['methodology'] }}</div>@endif

<table class="contents">
  @foreach($sections as $s)
  <tr><td>{{ $s['title'] }}</td><td class="n">{{ count($s['rows']) }}</td></tr>
  @endforeach
</table>

@foreach($sections as $name => $s)
  <div class="{{ count($s['rows']) <= 12 ? 'keep' : '' }}">
  <h2>{{ $s['title'] }} <span class="count">({{ count($s['rows']) }})</span></h2>
  @if(!empty($s['note']))<p class="sub">{{ $s['note'] }}</p>@endif
  @if(count($s['cells']))
  <table class="grid">
    <thead><tr>@foreach($s['columns'] as $c)<th class="{{ $c['num'] ? 'num' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead>
    <tbody>
      @foreach(array_slice($s['cells'], 0, 1500) as $row)
      <tr>@foreach($row as $i => $v)<td class="{{ $s['columns'][$i]['num'] ? 'num' : '' }}">{{ $v }}</td>@endforeach</tr>
      @endforeach
    </tbody>
  </table>
  @if(count($s['cells']) > 1500)<p class="note">Showing 1,500 of {{ count($s['cells']) }} rows; tables/{{ $name }}.csv has every row.</p>@endif
  @else
  <p class="empty">Nothing on file.</p>
  @endif
  </div>
@endforeach

<p class="note" style="margin-top: 16px;">Every table is also in the package as a CSV (tables/…). Figures are drawn from records in McNutt Legacy as of the date above and may require professional review. Release {{ $manifest['engine_release'] }}.</p>
</body>
</html>
