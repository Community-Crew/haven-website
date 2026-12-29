<ol>
    @foreach ($steps as $step)
        <li>
            @if ($step['url'])<a href="{{ $site->link($step['url']) }}">{{ $site->text($step, 'title') }}</a>@else{{ $site->text($step, 'title') }}@endif

            @if ($site->text($step, 'detail') !== '')
                <p>{{ $site->text($step, 'detail') }}</p>
            @endif
            @foreach ($step['branches'] as $branch)
                <p><strong>{{ $site->text($branch, 'label') }}</strong></p>
                @if ($branch['steps'])
                    @include('public.html.steps', ['steps' => $branch['steps']])
                @endif
            @endforeach
        </li>
    @endforeach
</ol>
