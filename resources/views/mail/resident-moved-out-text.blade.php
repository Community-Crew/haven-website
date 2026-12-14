{{ __($key.'.greeting', ['name' => $user->name]) }}

{{ __($key.'.body') }}

{{ __($key.'.deletion', ['date' => $date]) }}

@unless ($requestedByUser)
{{ __($key.'.beneficiary', ['date' => $date]) }}

@endunless
{{ __($key.'.mistake', ['date' => $date]) }}

{{ __('mail.footer') }}
