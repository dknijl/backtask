<!doctype html>
<html lang="{{ $boot['locale'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $project['name'] ?? config('app.name') }}</title>
    @if(is_file(public_path('distribution/plane-native-source.tar.gz')))
        <link rel="license" href="/distribution/LICENSE.txt">
        <link rel="alternate" type="application/gzip" title="Backtask source code" href="/distribution/plane-native-source.tar.gz">
    @endif
    @if(in_array($boot['screen'], ['web-not-found','web-forbidden','web-error','web-maintenance'], true))
        <meta name="robots" content="noindex, nofollow">
    @endif
    @if(isset($project))
        <meta name="robots" content="noindex, nofollow">
        <meta name="description" content="{{ $project['description'] }}">
        <meta property="og:type" content="website">
        <meta property="og:title" content="{{ $project['name'] }}">
        <meta property="og:description" content="{{ $project['description'] }}">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $project['name'] }}">
        <meta name="twitter:description" content="{{ $project['description'] }}">
        @if($project['cover_image'])
            <meta property="og:image" content="{{ $project['cover_image'] }}">
            <meta name="twitter:image" content="{{ $project['cover_image'] }}">
        @endif
    @endif
    @vite("resources/js/{$surface}.ts")
</head>
<body>
    @isset($project)
        <main id="plane-public-preview">
            <h1>{{ $project['name'] }}</h1>
            <p>{{ $project['description'] }}</p>
            @if(isset($peek))
                <section><h2>{{ $project['identifier'] }}-{{ $peek->sequence_id }} · {{ $peek->name }}</h2>
                    <p>{{ html_entity_decode(strip_tags($peek->description_html ?? '')) }}</p></section>
            @endif
            <ul>
                @foreach($boot['items'] as $item)
                    <li><a href="{{ request()->fullUrlWithQuery(['peekId' => $item['id']]) }}">{{ $project['identifier'] }}-{{ $item['sequence_id'] }} {{ $item['name'] }}</a></li>
                @endforeach
            </ul>
        </main>
    @endisset
    <div id="plane-app"></div>
    <script type="application/json" id="plane-boot">{!! Illuminate\Support\Js::encode($boot) !!}</script>
</body>
</html>
