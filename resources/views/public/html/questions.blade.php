@foreach ($questions as $question)
    <details>
        <summary>{{ $site->text($question, 'question') }}</summary>
        {!! $site->text($question, 'answer') !!}
    </details>
@endforeach
