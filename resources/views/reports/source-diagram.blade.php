<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $diagram['title'] }}</title>
<style>
@page { margin: 36pt 42pt 42pt; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; color: #183641; }
header { border-top: 5pt solid #116d6b; padding-top: 12pt; }
.brand { font-size: 10pt; color: #286461; font-weight: bold; }
h1 { font-size: 25pt; line-height: 1.13; margin: 6pt 0 8pt; color: #143f4b; }
.summary { line-height: 1.35; margin: 0 0 10pt; }
table { width:100%; border-collapse: collapse; }
tr { page-break-inside: avoid; }
td { vertical-align:top; border-top: 0.75pt solid #b6cfce; padding: 6pt 0; }
.mark { width: 34pt; color: #11716e; font-size: 16pt; font-weight: bold; }
.root { display:block; padding:5pt 9pt; background:#155e5d; color:white; font-weight:bold; width:88pt; }
.tree { margin-left:10pt; width:97%; } .tree .mark { border-top:0; border-left:1.5pt solid #39837e; width:16pt; padding-top:13pt; }
.branch { display:block; width:16pt; border-top:1.5pt solid #39837e; }
h2 { font-size: 12pt; margin: 0 0 3pt; color: #103e49; }
p { margin: 0; line-height: 1.4; }
.path { color: #395969; font-family: "DejaVu Sans Mono", monospace; font-size: 7pt; line-height: 1.1; margin-top: 1pt; }
footer { position: fixed; bottom: -15pt; left: 0; right:0; border-top: 1pt solid #a5c4c3; padding-top: 5pt; font-size: 8pt; }
</style></head><body>
<header><div class="brand">AquaDissect · Source Code Structure</div><h1>{{ $diagram['title'] }}</h1><p class="summary">{{ $diagram['summary'] }}</p></header>
@if($diagram['kind'] === 'components')<div class="root">AquaDissect</div>@endif
<table class="{{ $diagram['kind'] === 'components' ? 'tree' : 'sequence' }}">@foreach($diagram['items'] as $item)<tr>
<td class="mark">@if($diagram['kind'] === 'sequence'){{ $loop->iteration }}@else<div class="branch"></div>@endif</td>
<td><h2>{{ $item['heading'] }}</h2><p>{{ $item['body'] }}</p>
@foreach($item['files'] as $file)<div class="path">{{ $file }}</div>@endforeach
</td></tr>@endforeach</table>
<footer>Prepared source revision &nbsp; {{ $revision }}</footer></body></html>
