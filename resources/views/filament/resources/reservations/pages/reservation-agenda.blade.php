@php
    $agenda = $this->getAgenda();
    $span = $agenda['end'] - $agenda['start'];
    $hours = range(intdiv($agenda['start'], 60), intdiv($agenda['end'], 60) - 1);
@endphp

<x-filament-panels::page>
    @include('filament.partials.agenda-grid-styles')

    <div class="agenda">
        <div class="agenda__toolbar">
            <div class="agenda__nav">
                <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" wire:click="previous" :label="$mode === 'day' ? 'Previous day' : 'Previous week'" />
                <x-filament::button size="sm" color="gray" wire:click="today">Today</x-filament::button>
                <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" wire:click="next" :label="$mode === 'day' ? 'Next day' : 'Next week'" />
            </div>

            <input type="date" wire:model.live="date" class="fi-input" style="width: auto; padding: 0.375rem 0.5rem; border: 1px solid var(--ag-border); border-radius: 0.5rem; background: var(--ag-surface); font-size: 0.875rem;" aria-label="Go to date">

            <div class="agenda__seg" role="group" aria-label="View">
                <button type="button" wire:click="$set('mode', 'week')" aria-pressed="{{ $mode === 'week' ? 'true' : 'false' }}">Week</button>
                <button type="button" wire:click="$set('mode', 'day')" aria-pressed="{{ $mode === 'day' ? 'true' : 'false' }}">Day</button>
            </div>

            <div class="agenda__toolbar-end">
                @if ($mode === 'week')
                    <select wire:model.live="room" class="fi-select-input" style="padding: 0.375rem 2rem 0.375rem 0.5rem; border: 1px solid var(--ag-border); border-radius: 0.5rem; background-color: var(--ag-surface); font-size: 0.875rem;" aria-label="Room">
                        <option value="">All rooms</option>
                        @foreach ($this->getRooms() as $option)
                            <option value="{{ $option->id }}">{{ $option->name }}</option>
                        @endforeach
                    </select>
                @endif
                <label class="agenda__toggle">
                    <input type="checkbox" class="fi-checkbox-input" wire:model.live="showCancelled">
                    Show cancelled/rejected
                </label>
            </div>
        </div>

        <div class="agenda__scroll">
            <div class="agenda__grid" style="--cols: {{ count($agenda['columns']) }}">
                <div class="agenda__head-corner"></div>
                @foreach ($agenda['columns'] as $column)
                    <div @class(['agenda__head', 'is-today' => $column['today'] && $mode === 'week'])>
                        @if ($mode === 'week')
                            <button type="button" wire:click="showDay('{{ $column['key'] }}')" title="Open this day">
                                {{ $column['label'] }} <small>{{ $column['sub'] }}</small>
                            </button>
                        @else
                            {{ $column['label'] }}
                        @endif
                    </div>
                @endforeach

                <div class="agenda__hours">
                    @foreach ($hours as $hour)
                        <div class="agenda__hour"><span>{{ $loop->first ? '' : sprintf('%02d:00', $hour) }}</span></div>
                    @endforeach
                </div>

                @foreach ($agenda['columns'] as $column)
                    <div @class(['agenda__col', 'is-today' => $column['today']]) style="height: calc({{ count($hours) }} * var(--ag-row))" wire:key="col-{{ $column['key'] }}">
                        @if ($column['now'] !== null)
                            <div class="agenda__now" style="top: {{ $column['now'] }}%"></div>
                        @endif

                        @foreach ($column['blocks'] as $block)
                            @php($reservation = $block['reservation'])
                            <a href="{{ $block['url'] }}"
                               @class([
                                   'agenda__block',
                                   'is-pending' => $reservation->status === \App\Enums\ReservationStatus::PENDING,
                                   'is-cancelled' => in_array($reservation->status, [\App\Enums\ReservationStatus::CANCELLED, \App\Enums\ReservationStatus::REJECTED], true),
                               ])
                               style="--hue: {{ $block['hue'] }}; top: {{ $block['top'] }}%; height: {{ $block['height'] }}%; left: calc({{ $block['lane'] }} / {{ $block['lanes'] }} * 100% + 2px); width: calc(100% / {{ $block['lanes'] }} - 4px);"
                               title="{{ $block['time'] }} · {{ $reservation->room->name }} · {{ $reservation->name ?: '(no title)' }} · {{ $reservation->user?->name }}{{ $reservation->organisation ? ' for '.$reservation->organisation->name : '' }} · {{ $reservation->status->getLabel() }}{{ $block['fast'] ? ' · ⚡ booked suspiciously fast' : '' }}">
                                <strong>{{ $block['fast'] ? '⚡ ' : '' }}{{ $reservation->name ?: $reservation->room->name }}</strong>
                                <span>{{ $block['time'] }}</span>
                                <span>{{ $mode === 'week' && ! $room ? $reservation->room->name.' · ' : '' }}{{ $reservation->organisation?->name ?? $reservation->user?->name }}</span>
                            </a>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>

        <div class="agenda__legend">
            <span><i style="background: hsl(212 85% 89%); border: 1px dashed hsl(212 60% 60%)"></i>Pending approval</span>
            <span><i style="background: var(--danger-500); height: 2px; vertical-align: middle"></i>Now</span>
            <span>⚡ booked suspiciously fast</span>
            @if ($mode === 'week')
                <span>Click a day to open it</span>
            @endif
        </div>
    </div>
</x-filament-panels::page>
