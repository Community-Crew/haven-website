@php
    $items = $this->getItems();
@endphp

<x-filament-widgets::widget class="haven-attention">
    <x-filament::section heading="Needs attention">
        @if (count($items))
            <ul class="haven-list">
                @foreach ($items as $item)
                    <li>
                        <a href="{{ $item['url'] }}" class="haven-list-row">
                            <x-filament::icon :icon="$item['icon']" class="haven-list-icon" />
                            <span class="haven-list-main">
                                <span class="haven-list-label">{{ $item['label'] }}</span>
                                @if ($item['hint'])
                                    <span class="haven-list-hint">{{ $item['hint'] }}</span>
                                @endif
                            </span>
                            <x-filament::badge :color="$item['color']">{{ $item['count'] }}</x-filament::badge>
                        </a>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="haven-empty">
                <x-filament::icon icon="heroicon-o-check-circle" class="haven-empty-icon" />
                <span>All clear - nothing is waiting on you.</span>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
