<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $title }}</title>
<style>
@page { margin: 18mm 19mm 22mm; }
body { font: 10.5pt/1.4 "DejaVu Sans", sans-serif; color: #193646; }
h1 { font-size: 22pt; margin: 8pt 0; }
h2 { font-size: 14pt; color: #145a70; margin: 14pt 0 5pt; page-break-after: avoid; }
p { margin: 0 0 6pt; overflow-wrap: break-word; }
.meta, .credit { color: #435963; font-size: 9pt; }
table { border-collapse: collapse; width: 100%; table-layout: fixed; margin: 6pt 0; font-size: 9pt; }
thead { display: table-header-group; }
td, th { border: 0.6pt solid #a8b9c1; padding: 4pt; vertical-align: top; text-align: left; overflow-wrap: break-word; }
th { background: #e8f2f4; }
img { max-width: 100%; max-height: 420pt; }
</style></head><body>
<p class="meta">AquaDissect / {{ $category ?? 'Learning module' }}</p><h1>{{ $title }}</h1>
<p class="meta">{{ $edition !== '' ? 'AquaDissect '.$edition.' edition' : '' }} {{ $version !== '' ? 'Version '.$version : '' }} {{ ucfirst($status) }}</p>
@foreach($blocks as $block)
@if($block['heading'] !== '')<h2>{{ $block['heading'] }}</h2>@endif
@foreach(preg_split('/\R/u', $block['body'], -1, PREG_SPLIT_NO_EMPTY) as $line)
<p>{{ $line }}</p>
@endforeach
@foreach($block['tables'] ?? [] as $table)
@if($table['rows'])
<table><thead><tr>@foreach($table['rows'][0] as $cell)<th>{!! nl2br(e($cell)) !!}</th>@endforeach</tr></thead>
<tbody>@foreach(array_slice($table['rows'], 1) as $row)<tr>@foreach($row as $cell)<td>{!! nl2br(e($cell)) !!}</td>@endforeach</tr>@endforeach</tbody></table>
@endif
@endforeach
@foreach($block['images'] ?? [] as $figure)
<div><img src="{{ $figure['dataUrl'] }}" alt="{{ $figure['caption'] }}">
@if($figure['caption'] !== '')<p class="credit">{{ $figure['caption'] }}</p>@endif
@if($figure['source'] !== '')<p class="credit">Source: {{ $figure['source'] }}</p>@endif</div>
@endforeach
@endforeach
</body></html>
