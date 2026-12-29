@php($blocks = App\Support\PublicPageBlocks::forApi($page->blocks ?? []))
{{-- A banner at the top is the title. --}}
@if (($blocks[0]['type'] ?? null) !== 'hero')
    <h1>{{ $title }}</h1>
    @if ($site->text($page, 'summary') !== '')
        <p class="pre-summary">{{ $site->text($page, 'summary') }}</p>
    @endif
@endif
@foreach ($blocks as $block)
    @php($blockTitle = $site->text($block, 'title'))
    <section class="pre-{{ $block['type'] }}">
        @if ($block['type'] === 'hero' && $loop->first)
            <h1>{{ $blockTitle ?: $title }}</h1>
        @elseif ($blockTitle !== '')
            <h2>{{ $blockTitle }}</h2>
        @endif
        @switch($block['type'])
            @case('rich_text')
                {!! $site->text($block, 'content') !!}
                @break
            @case('hero')
                @if ($site->text($block, 'subtitle') !== '')
                    <p>{{ $site->text($block, 'subtitle') }}</p>
                @endif
                @if ($block['button_url'] && $site->text($block, 'button_label') !== '')
                    <p><a class="pre-button" href="{{ $site->link($block['button_url']) }}">{{ $site->text($block, 'button_label') }}</a></p>
                @endif
                @if ($block['image_url'])
                    <img src="{{ $block['image_url'] }}" alt="">
                @endif
                @break
            @case('image_text')
                @if ($block['image_url'])
                    <img src="{{ $block['image_url'] }}" alt="{{ $site->text($block, 'alt') }}" loading="lazy">
                @endif
                {!! $site->text($block, 'content') !!}
                @break
            @case('gallery')
                <div class="pre-grid">
                    @foreach ($block['image_urls'] as $url)
                        <a href="{{ $url }}"><img src="{{ $url }}" alt="" loading="lazy"></a>
                    @endforeach
                </div>
                @break
            @case('cards')
                <div class="pre-grid">
                    @foreach ($block['items'] as $item)
                        <div class="pre-card">
                            @if ($item['image_url'])
                                <img src="{{ $item['image_url'] }}" alt="" loading="lazy">
                            @endif
                            <h3>{{ $item['icon'] }} @if ($item['url'])<a href="{{ $site->link($item['url']) }}">{{ $site->text($item, 'title') }}</a>@else{{ $site->text($item, 'title') }}@endif</h3>
                            <p>{{ $site->text($item, 'text') }}</p>
                        </div>
                    @endforeach
                </div>
                @break
            @case('buttons')
                @foreach ($block['items'] as $item)
                    <a class="pre-button" href="{{ $site->link($item['url']) }}">{{ $site->text($item, 'label') }}</a>
                @endforeach
                @break
            @case('quote')
                <blockquote>“{{ $site->text($block, 'text') }}”</blockquote>
                <p>{{ $block['author'] }}</p>
                @break
            @case('video')
                @php($video = $block['provider'] === 'vimeo' ? "https://vimeo.com/{$block['video_id']}" : "https://www.youtube.com/watch?v={$block['video_id']}")
                <p><a href="{{ $video }}" rel="noopener noreferrer">▶ {{ $block['provider'] === 'vimeo' ? 'Vimeo' : 'YouTube' }}</a></p>
                @break
            @case('rooms')
                <div class="pre-grid">
                    @foreach ($site->rooms() as $room)
                        <div class="pre-card">
                            <h3>{{ $room->name }}</h3>
                            <p>{{ $room->location }}</p>
                            <p>{{ $room->description }}</p>
                        </div>
                    @endforeach
                </div>
                @break
            @case('agenda')
                <ul>
                    @forelse ($site->activities($block['agenda_id'], $block['limit']) as $item)
                        <li>
                            <strong>{{ $site->date($item->start_date, 'dd D MMMM, HH:mm') }}: {{ $item->title }}</strong>
                            <p>{{ $item->short_description }}</p>
                        </li>
                    @empty
                        <li>{{ __('public.no_activities') }}</li>
                    @endforelse
                </ul>
                @break
            @case('board')
                <div class="pre-grid">
                    @foreach ($site->board($block['show']) as $person)
                        <div class="pre-card">
                            <h3>{{ $person['name'] }}</h3>
                            @foreach ($person['titles'] as $position)
                                <p>{{ $position }}</p>
                            @endforeach
                            <p>{{ $person['organisation'] }}</p>
                        </div>
                    @endforeach
                </div>
                @break
            @case('faq')
                @include('public.html.questions', ['questions' => $site->questions($block['category_id'], $block['limit'])])
                <p><a href="{{ $site->link('/faq') }}">{{ __('public.all_faq') }}</a></p>
                @break
        @endswitch
    </section>
@endforeach
