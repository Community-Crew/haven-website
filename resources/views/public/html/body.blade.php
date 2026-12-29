{{-- Its looks are in the frontend's src/prerendered.css. --}}
<div class="pre-page" lang="{{ $site->language }}">
    <header class="pre-header">
        <a class="pre-brand" href="{{ $site->link('/') }}">🚪 Haven Community</a>
        <nav>
            @foreach ($menu['header'] as $item)
                @if ($item['url'])
                    <a href="{{ $site->link($item['url']) }}">{{ $site->text($item, 'label') }}</a>
                @endif
                @foreach ($item['children'] as $child)
                    <a href="{{ $site->link($child['url']) }}">{{ $site->text($child, 'label') }}</a>
                @endforeach
            @endforeach
            <a href="/dashboard">{{ __('public.login') }}</a>
            <span><a href="{{ $path }}?lang=nl" hreflang="nl" lang="nl">NL</a> | <a href="{{ $path }}?lang=en" hreflang="en" lang="en">EN</a></span>
        </nav>
        <noscript><p>{{ __('public.login_needs_javascript') }}</p></noscript>
    </header>
    <main>
        @include("public.html.{$view}")
    </main>
    <footer class="pre-footer">
        <nav>
            @foreach ($menu['footer'] as $item)
                <a href="{{ $site->link($item['url']) }}">{{ $site->text($item, 'label') }}</a>
            @endforeach
        </nav>
        <p>{{ __('public.association') }} · <a href="mailto:crew@havencommunity.nl">crew@havencommunity.nl</a></p>
        <p>&copy; {{ now()->year }} Haven Community</p>
    </footer>
</div>
