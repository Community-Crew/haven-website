@extends('mail.layout')

@section('content')
    <p class="mb-4">{{ __('mail.activity_waitlist_promoted.greeting', ['name' => $registration->user->name]) }}</p>
    <p class="text-gray-800 mb-4">{{ __('mail.activity_waitlist_promoted.body', ['activity' => $item->title]) }}</p>
    <p class="text-sm text-gray-600 mb-4">
        <span class="font-semibold text-haven-blue">{{ __('mail.activity_waitlist_promoted.when') }}:</span>
        {{ $item->startsAt()->translatedFormat('j M Y, H:i') }}
        &ndash;
        {{ $item->endsAt()->translatedFormat('H:i') }}
    </p>
    <p class="text-sm text-gray-600">{{ __('mail.activity_waitlist_promoted.cancel_hint') }}</p>
@endsection
