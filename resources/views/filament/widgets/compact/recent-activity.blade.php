@php
    $entries = $this->getEntries();
@endphp

<x-filament-widgets::widget class="haven-recent">
    <x-filament::section heading="Recent activity">
        <x-slot name="afterHeader">
            <x-filament::link :href="$this->getIndexUrl()" size="sm">All</x-filament::link>
        </x-slot>

        @if ($entries->isNotEmpty())
            <ul class="haven-list">
                @foreach ($entries as $entry)
                    <li>
                        <a href="{{ $this->getEntryUrl($entry) }}" class="haven-list-row">
                            <span class="haven-list-main">
                                <span class="haven-list-label">{{ \Illuminate\Support\Str::limit($entry->description, 60) }}</span>
                                <span class="haven-list-hint">
                                    {{ $entry->causer?->name ?? 'System' }}@if ($entry->subject_type) · {{ class_basename($entry->subject_type) }}@endif
                                </span>
                            </span>
                            <time class="haven-list-time" datetime="{{ $entry->created_at?->toIso8601String() }}" title="{{ $entry->created_at?->setTimezone(\Filament\Support\Facades\FilamentTimezone::get())->format('d/m/Y H:i') }}">
                                {{ $entry->created_at?->diffForHumans(short: true) }}
                            </time>
                        </a>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="haven-empty">
                <span>No activity logged yet.</span>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
