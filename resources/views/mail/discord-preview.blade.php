{{-- Roughly how Discord draws an alert, for the template editor's preview only. --}}
@php
    $md = fn (string $text) => Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false, 'renderer' => ['soft_break' => "<br>\n"]]);
    $picture = function (string $url) use ($post): string {
        $png = $post->files[Str::after($url, 'attachment://')] ?? null;

        return $png !== null ? 'data:image/png;base64,'.base64_encode($png) : $url;
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin: 0; padding: 20px; background: #313338; color: #dbdee1; font: 14px/1.4 'gg sans', 'Noto Sans', 'Helvetica Neue', Helvetica, Arial, sans-serif; }
.embed { max-width: 516px; box-sizing: border-box; margin-bottom: 6px; padding: 10px 16px 14px 12px; background: #2b2d31; border-left: 4px solid; border-radius: 4px; display: flex; flex-direction: column; gap: 8px; }
.title { font-size: 16px; font-weight: 600; color: #f2f3f5; }
.title.link, a { color: #00a8fc; text-decoration: none; }
p, ul, ol, h1, h2, h3, pre, blockquote { margin: 0; overflow-wrap: anywhere; }
.text > * + * { margin-top: 8px; }
h1, h2, h3 { font-size: 16px; color: #f2f3f5; }
ul, ol { padding-left: 20px; }
blockquote { border-left: 4px solid #4e5058; padding-left: 10px; }
pre { background: #1e1f22; border-radius: 4px; padding: 8px; white-space: pre-wrap; font-size: 12px; }
.fields { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.wide { grid-column: 1 / -1; }
.name { font-weight: 600; color: #f2f3f5; }
img { display: block; width: 100%; height: auto; border-radius: 4px; }
.footer { font-size: 12px; color: #b5bac1; }
.actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
.actions span { background: #4e5058; color: #fff; border-radius: 4px; padding: 6px 14px; font-weight: 500; }
</style>
</head>
<body>
@foreach ($post->body['embeds'] as $e)
<div class="embed" style="border-color: #{{ sprintf('%06x', $e['color']) }}">
@isset($e['title'])<div class="title{{ isset($e['url']) ? ' link' : '' }}">{!! $md($e['title']) !!}</div>@endisset
@isset($e['description'])<div class="text">{!! $md($e['description']) !!}</div>@endisset
@isset($e['fields'])<div class="fields">@foreach ($e['fields'] as $f)<div class="{{ $f['inline'] ? '' : 'wide' }}"><div class="name">{{ $f['name'] }}</div>{!! $md($f['value']) !!}</div>@endforeach</div>@endisset
@isset($e['image'])<img src="{{ $picture($e['image']['url']) }}" alt="">@endisset
@isset($e['footer'])<div class="footer">{{ $e['footer']['text'] }}</div>@endisset
</div>
@endforeach
@foreach ($post->body['components'] ?? [] as $row)
<div class="actions">@foreach ($row['components'] as $b)<span>{{ $b['label'] }} ↗</span>@endforeach</div>
@endforeach
</body>
</html>
