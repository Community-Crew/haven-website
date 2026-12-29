{{-- data-prerendered: the website removes these when the visitor goes to another page. --}}
@php($self = $chosen ? "{$url}?lang={$chosen}" : $url)
<title>{{ $title }} - Haven Community</title>
<link rel="canonical" href="{{ $self }}" data-prerendered>
<link rel="alternate" hreflang="nl" href="{{ $url }}?lang=nl" data-prerendered>
<link rel="alternate" hreflang="en" href="{{ $url }}?lang=en" data-prerendered>
<link rel="alternate" hreflang="x-default" href="{{ $url }}" data-prerendered>
<meta property="og:site_name" content="Haven Community" data-prerendered>
<meta property="og:type" content="website" data-prerendered>
<meta property="og:title" content="{{ $title }}" data-prerendered>
<meta property="og:url" content="{{ $self }}" data-prerendered>
@if ($description !== '')
<meta name="description" content="{{ $description }}" data-prerendered>
<meta property="og:description" content="{{ $description }}" data-prerendered>
@endif
@if ($image)
<meta property="og:image" content="{{ $image }}" data-prerendered>
<meta name="twitter:card" content="summary_large_image" data-prerendered>
@endif
