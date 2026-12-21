@extends('mail.layout')

@section('content')
    <p class="mb-4 text-gray-800">{{ __('agenda_export.mail.intro', ['period' => $period]) }}</p>
    <pre class="text-gray-800" style="white-space: pre-wrap; font-family: inherit;">{{ $run->text }}</pre>
@endsection
