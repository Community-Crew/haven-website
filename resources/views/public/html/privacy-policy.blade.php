@php($policy = $site->privacyPolicy())
<h1>{{ $title }}</h1>
<p class="pre-summary">{{ __('public.last_updated', ['date' => $site->date($policy['updated_at'], 'D MMMM YYYY')]) }}</p>
@if ($site->language === 'en')
    <p><em>{{ $policy['content_en'] ? __('public.translation_notice') : __('public.no_translation_notice') }}</em></p>
@endif
{!! $site->text($policy, 'content') !!}
