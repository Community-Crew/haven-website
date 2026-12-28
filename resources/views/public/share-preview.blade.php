@php
    $title = $page ? ($page->seo_title ?: $page->title) : ($title ?? 'Haven Community');
    $url = $page?->url() ?? rtrim(config('services.frontend_url'), '/').($path ?? '/');
    $image = $page?->shareImageUrl();
@endphp
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <link rel="canonical" href="{{ $url }}">
    <meta property="og:site_name" content="Haven Community">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:url" content="{{ $url }}">
@if (filled($page?->summary))
    <meta name="description" content="{{ $page->summary }}">
    <meta property="og:description" content="{{ $page->summary }}">
@endif
@if ($image)
    <meta property="og:image" content="{{ $image }}">
    <meta name="twitter:card" content="summary_large_image">
@endif
</head>
<body>
    <h1>{{ $title }}</h1>
    <p>{{ $page?->summary }}</p>
    <p><a href="{{ $url }}">{{ $url }}</a></p>
</body>
</html>
