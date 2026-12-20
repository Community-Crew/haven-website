@php
    $canCreate = $this->canCreate();
    $createUrl = $this->createUrl();
    $organisations = $this->getOrganisations();
@endphp

<x-filament-panels::page>
    @include('filament.partials.agenda-grid-styles')

    {{-- Additions for activities: clickable empty slots and the month grid. --}}
    <style>
        .agenda__col.is-creatable { cursor: copy; }
        .agenda__col.is-creatable:hover { background-color: color-mix(in oklab, var(--primary-500) 3%, transparent); }
        .agenda__block small { display: inline-block; margin-left: 0.25rem; padding: 0 0.3rem; border-radius: 999px; font-size: 0.6875rem; font-weight: 600; background: hsl(var(--hue) 60% 45% / 0.15); }

        .month { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border: 1px solid var(--ag-border); border-radius: 0.75rem; overflow: hidden; background: var(--ag-surface); }
        .month__head { padding: 0.5rem; font-size: 0.75rem; font-weight: 600; text-align: center; color: var(--ag-muted); border-bottom: 1px solid var(--ag-border); }
        .month__day { min-height: 7rem; padding: 0.25rem; border-top: 1px solid var(--ag-border); border-left: 1px solid var(--ag-border); display: flex; flex-direction: column; gap: 0.2rem; min-width: 0; }
        .month__day:nth-child(7n + 1) { border-left: 0; }
        .month__day.is-out { background: var(--ag-subtle); }
        .month__day.is-out .month__num { opacity: 0.5; }
        .month__top { display: flex; align-items: center; justify-content: space-between; }
        .month__num { font-size: 0.8125rem; font-weight: 600; background: none; border: 0; padding: 0.125rem 0.375rem; border-radius: 999px; color: inherit; cursor: pointer; }
        .month__day.is-today .month__num { background: var(--primary-600); color: #fff; }
        .month__add { opacity: 0; font-size: 1rem; line-height: 1; padding: 0 0.375rem; border-radius: 0.375rem; color: var(--ag-muted); text-decoration: none; }
        .month__day:hover .month__add { opacity: 1; }
        .month__add:hover { background: var(--ag-subtle); color: var(--primary-600); }
        .month__item { display: block; padding: 0.125rem 0.375rem; border-radius: 0.25rem; font-size: 0.75rem; line-height: 1.3; text-decoration: none; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            color: hsl(var(--hue) 60% 20%); background: hsl(var(--hue) 85% 92%); border-left: 3px solid hsl(var(--hue) 65% 45%); }
        html.dark .month__item { color: hsl(var(--hue) 70% 88%); background: hsl(var(--hue) 35% 22%); border-left-color: hsl(var(--hue) 65% 55%); }
        .month__item:hover { filter: brightness(0.97); }
        .month__item b { font-weight: 600; margin-right: 0.25rem; }
        @media (max-width: 640px) {
            .month__day { min-height: 4.5rem; }
            .month__item b { display: none; }
        }
    </style>

    <div class="agenda">
        <div class="agenda__toolbar">
            <div class="agenda__nav">
                <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" wire:click="previous" :label="$mode === 'month' ? 'Previous month' : 'Previous week'" />
                <x-filament::button size="sm" color="gray" wire:click="today">Today</x-filament::button>
                <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" wire:click="next" :label="$mode === 'month' ? 'Next month' : 'Next week'" />
            </div>

            <input type="date" wire:model.live="date" class="fi-input" style="width: auto; padding: 0.375rem 0.5rem; border: 1px solid var(--ag-border); border-radius: 0.5rem; background: var(--ag-surface); font-size: 0.875rem;" aria-label="Go to date">

            <div class="agenda__seg" role="group" aria-label="View">
                <button type="button" wire:click="$set('mode', 'week')" aria-pressed="{{ $mode === 'week' ? 'true' : 'false' }}">Week</button>
                <button type="button" wire:click="$set('mode', 'month')" aria-pressed="{{ $mode === 'month' ? 'true' : 'false' }}">Month</button>
            </div>

            @if ($organisations->count() > 1)
                <div class="agenda__toolbar-end">
                    <select wire:model.live="organisation" class="fi-select-input" style="padding: 0.375rem 2rem 0.375rem 0.5rem; border: 1px solid var(--ag-border); border-radius: 0.5rem; background-color: var(--ag-surface); font-size: 0.875rem;" aria-label="Organisation">
                        <option value="">All organisations</option>
                        @foreach ($organisations as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        </div>

        @if ($mode === 'week')
            @php
                $week = $this->getWeek();
                $hours = range(intdiv($week['start'], 60), intdiv($week['end'], 60) - 1);
            @endphp

            <div class="agenda__scroll">
                <div class="agenda__grid" style="--cols: 7">
                    <div class="agenda__head-corner"></div>
                    @foreach ($week['columns'] as $column)
                        <div @class(['agenda__head', 'is-today' => $column['today']])>
                            {{ $column['label'] }} <small>{{ $column['sub'] }}</small>
                        </div>
                    @endforeach

                    <div class="agenda__hours">
                        @foreach ($hours as $hour)
                            <div class="agenda__hour"><span>{{ $loop->first ? '' : sprintf('%02d:00', $hour) }}</span></div>
                        @endforeach
                    </div>

                    @foreach ($week['columns'] as $column)
                        <div @class(['agenda__col', 'is-today' => $column['today'], 'is-creatable' => $canCreate])
                             style="height: calc({{ count($hours) }} * var(--ag-row))"
                             wire:key="col-{{ $column['key'] }}"
                             @if ($canCreate)
                                 title="Click to add an activity here"
                                 x-data
                                 x-on:click="if ($event.target !== $el) return;
                                     const minutes = {{ $week['start'] }} + Math.floor($event.offsetY / $el.clientHeight * {{ $week['end'] - $week['start'] }} / 30) * 30;
                                     const time = String(Math.floor(minutes / 60) % 24).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0');
                                     window.location.href = @js($createUrl) + '?start=' + encodeURIComponent(@js($column['key']) + ' ' + time);"
                             @endif>
                            @if ($column['now'] !== null)
                                <div class="agenda__now" style="top: {{ $column['now'] }}%"></div>
                            @endif

                            @foreach ($column['blocks'] as $block)
                                @php($item = $block['item'])
                                <a href="{{ $block['url'] }}"
                                   class="agenda__block"
                                   style="--hue: {{ $block['hue'] }}; top: {{ $block['top'] }}%; height: {{ $block['height'] }}%; left: calc({{ $block['lane'] }} / {{ $block['lanes'] }} * 100% + 2px); width: calc(100% / {{ $block['lanes'] }} - 4px);"
                                   title="{{ $block['time'] }} · {{ $item->title }} · {{ $item->organisation?->name }} · {{ $item->agenda?->name }}{{ $block['signups'] !== null ? ' · '.$block['signups'].' signed up' : '' }}{{ $block['series'] ? ' · part of a series' : '' }}">
                                    <strong>{{ $block['series'] ? '↻ ' : '' }}{{ $item->title }}</strong>
                                    <span>{{ $block['time'] }}@if ($block['signups'] !== null)<small>{{ $block['signups'] }}</small>@endif</span>
                                    <span>{{ $item->organisation?->name }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            </div>
        @else
            <div class="month">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
                    <div class="month__head">{{ $name }}</div>
                @endforeach

                @foreach ($this->getMonth() as $week)
                    @foreach ($week as $day)
                        <div @class(['month__day', 'is-out' => ! $day['inMonth'], 'is-today' => $day['today']]) wire:key="day-{{ $day['key'] }}">
                            <div class="month__top">
                                <button type="button" class="month__num" wire:click="showWeek('{{ $day['key'] }}')" title="Open this week">{{ $day['date']->format('j') }}</button>
                                @if ($canCreate)
                                    <a class="month__add" href="{{ $createUrl }}?start={{ urlencode($day['key'].' 20:00') }}" title="Add an activity on {{ $day['date']->translatedFormat('j F') }}" aria-label="Add an activity on {{ $day['date']->translatedFormat('j F') }}">+</a>
                                @endif
                            </div>
                            @foreach ($day['items'] as $block)
                                <a class="month__item" href="{{ $block['url'] }}" style="--hue: {{ $block['hue'] }}" title="{{ $block['time'] }} · {{ $block['item']->title }} · {{ $block['item']->organisation?->name }}">
                                    <b>{{ $block['item']->startsAt()->isSameDay($day['date']) ? $block['item']->startsAt()->format('H:i') : '…' }}</b>{{ $block['series'] ? '↻ ' : '' }}{{ $block['item']->title }}
                                </a>
                            @endforeach
                        </div>
                    @endforeach
                @endforeach
            </div>
        @endif

        <div class="agenda__legend">
            @foreach ($organisations as $id => $name)
                <span><i style="background: hsl({{ $this->hueFor($id) }} 65% 55%)"></i>{{ $name }}</span>
            @endforeach
            <span>↻ part of a series</span>
            @if ($canCreate)
                <span>{{ $mode === 'week' ? 'Click an empty spot to add an activity there' : 'Hover a day and click + to add an activity' }}</span>
            @endif
        </div>
    </div>
</x-filament-panels::page>
