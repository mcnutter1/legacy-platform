<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $r['title'] }}</title>
<style>
  @page { margin: 54px 48px 60px; }
  body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 9.5px; color: #1f2933; line-height: 1.35; }
  .footer { position: fixed; bottom: -40px; left: 0; right: 0; font-size: 8px; color: #7b8794; border-top: 1px solid #e4e7eb; padding-top: 5px; }
  .eyebrow { font-size: 8.5px; letter-spacing: 1px; text-transform: uppercase; color: #486581; }
  h1 { font-size: 22px; margin: 2px 0 2px; color: #102a43; }
  .subtitle { color: #52606d; font-size: 10.5px; }
  .rule { border-bottom: 2px solid #102a43; margin: 10px 0 12px; }
  .highlights { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 6px; }
  .highlights td { background: #f0f4f8; border-radius: 4px; padding: 7px 9px; vertical-align: top; width: 25%; }
  .highlights .k { font-size: 8px; color: #627d98; text-transform: uppercase; letter-spacing: .5px; }
  .highlights .v { font-size: 13px; font-weight: bold; color: #102a43; margin-top: 2px; }
  h2 { font-size: 11.5px; color: #102a43; margin: 16px 0 5px; padding-bottom: 3px; border-bottom: 1px solid #bcccdc; page-break-after: avoid; }
  h2 .count { color: #829ab1; font-weight: normal; font-size: 9.5px; }
  table.kv { width: 100%; border-collapse: collapse; }
  table.kv td { padding: 3px 6px 3px 0; vertical-align: top; border-bottom: 1px solid #f0f4f8; width: 25%; }
  table.kv td.k { color: #627d98; width: 17%; }
  table.kv td.v { width: 33%; }
  table.grid { width: 100%; border-collapse: collapse; }
  table.grid th { text-align: left; font-size: 8px; text-transform: uppercase; letter-spacing: .4px; color: #486581; background: #f0f4f8; padding: 4px 5px; border-bottom: 1px solid #bcccdc; }
  table.grid td { padding: 3.5px 5px; border-bottom: 1px solid #e4e7eb; vertical-align: top; }
  table.grid tr { page-break-inside: avoid; }
  table.grid .num { text-align: right; white-space: nowrap; }
  table.grid .nowrap { white-space: nowrap; }
  .keep { page-break-inside: avoid; }
  table.grid tr.total td { font-weight: bold; border-top: 1.5px solid #9fb3c8; border-bottom: none; background: #f8fafc; }
  .text { white-space: pre-line; background: #f8fafc; border-left: 3px solid #bcccdc; padding: 6px 9px; }
  .muted { color: #7b8794; }
  .note { color: #7b8794; font-size: 8.5px; margin-top: 3px; }
</style>
</head>
<body>
<div class="footer">
  McNutt Legacy · {{ $r['workspace'] }} · Confidential · Printed {{ $r['printed_at'] }} by {{ $r['printed_by'] }}
</div>

<div class="eyebrow">{{ $r['eyebrow'] }}</div>
<h1>{{ $r['title'] }}</h1>
@if($r['subtitle'])<div class="subtitle">{{ $r['subtitle'] }}</div>@endif
<div class="rule"></div>

@if(count($r['highlights']))
<table class="highlights"><tr>
  @foreach($r['highlights'] as [$k, $v])
  <td><div class="k">{{ $k }}</div><div class="v">{{ $v }}</div></td>
  @endforeach
</tr></table>
@endif

@foreach($r['groups'] as $title => $pairs)
  <h2>{{ $title }}</h2>
  <table class="kv">
    @foreach(array_chunk($pairs, 2) as $line)
    <tr>
      @foreach($line as [$k, $v])<td class="k">{{ $k }}</td><td class="v">{{ $v }}</td>@endforeach
      @if(count($line) === 1)<td class="k"></td><td class="v"></td>@endif
    </tr>
    @endforeach
  </table>
@endforeach

@foreach($r['text'] as $title => $body)
  <h2>{{ $title }}</h2>
  <div class="text">{{ $body }}</div>
@endforeach

@php($empty = [])
@foreach($r['sections'] as $s)
  @if(! count($s['rows']))
    @php($empty[] = $s['title'])
    @continue
  @endif
  {{-- Short tables stay on one page with their heading; long ones repeat the header row. --}}
  <div class="{{ count($s['rows']) <= 15 ? 'keep' : '' }}">
  <h2>{{ $s['title'] }} <span class="count">({{ count($s['rows']) }}{{ $s['more'] ? '+' : '' }})</span></h2>
  <table class="grid">
    <thead><tr>@foreach($s['columns'] as $c)<th class="{{ $c['num'] ? 'num' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead>
    <tbody>
      @foreach($s['rows'] as $row)
      <tr>@foreach($row as $i => $v)<td class="{{ $s['columns'][$i]['num'] ? 'num' : '' }} {{ ($s['columns'][$i]['nowrap'] ?? false) ? 'nowrap' : '' }}">{{ $v }}</td>@endforeach</tr>
      @endforeach
      @if($s['total'])
      <tr class="total">@foreach($s['total'] as $i => $v)<td class="{{ $s['columns'][$i]['num'] ? 'num' : '' }}">{{ $v }}</td>@endforeach</tr>
      @endif
    </tbody>
  </table>
  @if($s['more'])<p class="note">Showing the most recent {{ count($s['rows']) }}; see the app for the full list.</p>@endif
  </div>
@endforeach

@if(count($empty))
  <p class="note" style="margin-top: 16px;">Nothing on file for: {{ implode(', ', $empty) }}.</p>
@endif
</body>
</html>
