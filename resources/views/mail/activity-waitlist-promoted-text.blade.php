{{ __('mail.activity_waitlist_promoted.greeting', ['name' => $registration->user->name]) }}

{{ __('mail.activity_waitlist_promoted.body', ['activity' => $item->title]) }}

{{ __('mail.activity_waitlist_promoted.when') }}: {{ $item->startsAt()->translatedFormat('j M Y, H:i') }} - {{ $item->endsAt()->translatedFormat('H:i') }}

{{ __('mail.activity_waitlist_promoted.cancel_hint') }}

{{ __('mail.footer') }}
