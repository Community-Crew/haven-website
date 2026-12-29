<h1>{{ $title }}</h1>
@foreach ($site->faq() as $category)
    <section>
        <h2>{{ $site->text($category, 'title') }}</h2>
        @include('public.html.questions', ['questions' => $category['questions']])
        @if ($category['flowchart'])
            <details>
                <summary>{{ __('public.steps') }}</summary>
                @include('public.html.steps', ['steps' => $category['flowchart']])
            </details>
        @endif
    </section>
@endforeach
