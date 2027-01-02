{{-- Roughly how Teams draws an alert's Adaptive Card, for the template editor's preview only. --}}
@php
    $md = fn (string $text) => Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    $style = fn (array $e) => implode(';', array_filter([
        ($e['weight'] ?? null) === 'Bolder' ? 'font-weight:700' : null,
        ($e['size'] ?? null) === 'Medium' ? 'font-size:17px' : null,
        ($e['isSubtle'] ?? false) ? 'color:#616161' : null,
        ($e['fontType'] ?? null) === 'Monospace' ? 'font-family:Consolas,monospace;font-size:12px' : null,
        ($e['separator'] ?? false) ? 'border-top:1px solid #e0e0e0;padding-top:10px' : null,
    ]));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin: 0; padding: 20px; background: #f5f5f5; color: #242424; font: 14px/1.45 'Segoe UI', -apple-system, Roboto, Helvetica, Arial, sans-serif; }
.card { max-width: 520px; background: #fff; border: 1px solid #e1e1e1; border-radius: 8px; overflow: hidden; }
.head { padding: 12px 16px; }
.attention { background: #fdf3f4; color: #b10e1c; }
.good { background: #f1faf1; color: #0e700e; }
.warning { background: #fff4ce; color: #6b4b00; }
.body { padding: 12px 16px 16px; display: flex; flex-direction: column; gap: 10px; }
p, ul, ol { margin: 0; overflow-wrap: anywhere; }
ul, ol { padding-left: 20px; }
a { color: #5b5fc7; }
img { display: block; width: 100%; height: auto; }
dl { margin: 0; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 3px 14px; }
dt { font-weight: 600; }
dd { margin: 0; }
.actions { display: flex; flex-wrap: wrap; gap: 8px; }
.actions span { border: 1px solid #d1d1d1; border-radius: 4px; padding: 5px 12px; font-weight: 600; }
</style>
</head>
<body>
<div class="card">
@foreach ($card['body'] as $e)
@if ($e['type'] === 'Container')
<div class="head {{ $e['style'] }}">@foreach ($e['items'] as $t)<div style="{{ $style($t) }}">{!! $md($t['text']) !!}</div>@endforeach</div>
<div class="body">
@elseif ($e['type'] === 'TextBlock')
<div style="{{ $style($e) }}">{!! $md($e['text']) !!}</div>
@elseif ($e['type'] === 'FactSet')
<dl style="{{ $style($e) }}">@foreach ($e['facts'] as $f)<dt>{{ $f['title'] }}</dt><dd>{!! $md($f['value']) !!}</dd>@endforeach</dl>
@elseif ($e['type'] === 'Image')
<img src="{{ $e['url'] }}" alt="{{ $e['altText'] }}">
@endif
@endforeach
@if (! empty($card['actions']))
<div class="actions">@foreach ($card['actions'] as $a)<span>{{ $a['title'] }}</span>@endforeach</div>
@endif
</div>
</div>
</body>
</html>
