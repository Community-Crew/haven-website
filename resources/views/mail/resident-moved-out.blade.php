@extends('mail.layout')

@section('content')
    <p class="mb-4">{{ __($key.'.greeting', ['name' => $user->name]) }}</p>
    <p class="text-gray-800 mb-4">{{ __($key.'.body') }}</p>
    <p class="text-gray-800 mb-4">{{ __($key.'.deletion', ['date' => $date]) }}</p>
    @unless ($requestedByUser)
        <p class="text-gray-800 mb-4">{{ __($key.'.beneficiary', ['date' => $date]) }}</p>
    @endunless
    <p class="text-sm text-gray-600">{{ __($key.'.mistake', ['date' => $date]) }}</p>
@endsection
