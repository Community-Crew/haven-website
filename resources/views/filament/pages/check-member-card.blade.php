@php
    $result = $this->result;
    $tone = match ($result['result'] ?? null) {
        'valid' => $result['repeat'] ? 'warn' : 'ok',
        null => null,
        default => 'bad',
    };
    $meetings = $this->meetingOptions();
    $activities = $this->activityOptions();
    $mode = $this->mode();
    $icon = ['ok' => 'heroicon-s-check-circle', 'warn' => 'heroicon-s-exclamation-triangle', 'bad' => 'heroicon-s-x-circle'];
@endphp

<x-filament-panels::page>
    <style>
        .mc { --mc-border: var(--gray-200); --mc-muted: var(--gray-500); --mc-surface: #fff; --mc-sunken: var(--gray-50); --mc-strong: var(--gray-950); max-width: 42rem; display: grid; gap: 1rem; }
        html.dark .mc { --mc-border: rgba(255, 255, 255, 0.1); --mc-muted: var(--gray-400); --mc-surface: var(--gray-900); --mc-sunken: rgba(255, 255, 255, 0.03); --mc-strong: #fff; }
        .mc__card { background: var(--mc-surface); border: 1px solid var(--mc-border); border-radius: 1rem; overflow: hidden; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04); }

        /* What a scan does: one tap, big enough for a thumb. */
        .mc__modes { display: grid; grid-template-columns: repeat(auto-fit, minmax(8.5rem, 1fr)); gap: 0.5rem; }
        .mc__mode { display: flex; align-items: center; gap: 0.5rem; padding: 0.75rem 0.875rem; border: 1px solid var(--mc-border); border-radius: 0.75rem; background: var(--mc-surface); color: var(--mc-strong); font-size: 0.875rem; font-weight: 600; text-align: left; cursor: pointer; transition: border-color 0.15s, box-shadow 0.15s; }
        .mc__mode svg { width: 1.25rem; height: 1.25rem; flex: none; color: var(--mc-muted); }
        .mc__mode:hover { border-color: var(--primary-400); }
        .mc__mode[aria-pressed="true"] { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); background: color-mix(in srgb, var(--primary-500) 8%, var(--mc-surface)); }
        .mc__mode[aria-pressed="true"] svg { color: var(--primary-500); }
        .mc__which { padding: 0.75rem 1rem; border-top: 1px solid var(--mc-border); background: var(--mc-sunken); }
        .mc__select { width: 100%; border: 1px solid var(--mc-border); border-radius: 0.5rem; padding: 0.5rem 0.75rem; background: var(--mc-surface); color: var(--mc-strong); font-size: 0.875rem; }

        /* The camera: the thing you look at. */
        .mc__viewport { position: relative; min-height: 11rem; background: #0b0f19; display: grid; place-items: center; }
        .mc__viewport--live { aspect-ratio: 4 / 3; }
        .mc__viewport video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        /* Where to hold the pass, the rest dimmed. */
        .mc__frame { position: absolute; width: min(60%, 16rem); aspect-ratio: 1; pointer-events: none; border: 3px solid rgba(255, 255, 255, 0.9); border-radius: 1.25rem; box-shadow: 0 0 0 100vmax rgba(0, 0, 0, 0.35); }
        .mc__viewport { overflow: hidden; }
        .mc__idle { position: relative; display: grid; justify-items: center; gap: 0.75rem; padding: 1.5rem; text-align: center; color: rgba(255, 255, 255, 0.75); font-size: 0.875rem; max-width: 22rem; }
        .mc__idle svg { width: 3rem; height: 3rem; color: rgba(255, 255, 255, 0.35); }
        .mc__stop { position: absolute; right: 0.75rem; bottom: 0.75rem; }
        .mc__manual { display: flex; gap: 0.5rem; padding: 0.75rem 1rem; border-top: 1px solid var(--mc-border); }
        .mc__input { flex: 1; min-width: 0; border: 1px solid var(--mc-border); border-radius: 0.5rem; padding: 0.5rem 0.75rem; background: var(--mc-surface); color: var(--mc-strong); font-family: ui-monospace, monospace; font-size: 0.875rem; }

        /* The result: readable at arm's length. */
        .mc__band { display: flex; align-items: center; gap: 0.75rem; padding: 1rem 1.25rem; color: #fff; }
        .mc__band svg { width: 2.25rem; height: 2.25rem; flex: none; }
        .mc--ok { background: #059669; }
        .mc--warn { background: #d97706; }
        .mc--bad { background: #dc2626; }
        .mc__verdict { font-size: 1.75rem; font-weight: 800; line-height: 1.1; flex: 1; }
        /* What they are, as big as it gets: the colours match the pass. */
        .mc__kind { padding: 0.125rem 0.875rem; border-radius: 0.625rem; font-size: 2rem; font-weight: 900; letter-spacing: 0.05em; line-height: 1.2; }
        .mc__kind--member { background: #091d4b; color: #ffbf38; }
        .mc__kind--resident { background: #ffbf38; color: #091d4b; }
        .mc__who { display: flex; gap: 1.25rem; padding: 1.25rem; align-items: flex-start; }
        /* The board's photo of them: big enough to compare with the face in front of you. */
        .mc__photo { width: 9rem; aspect-ratio: 3 / 4; object-fit: cover; border-radius: 0.75rem; flex: none; background: var(--mc-sunken); }
        .mc__name { font-size: 1.625rem; font-weight: 800; line-height: 1.15; color: var(--mc-strong); }
        .mc__meta { margin-top: 0.375rem; display: flex; flex-wrap: wrap; gap: 0.375rem; }
        .mc__chip { padding: 0.125rem 0.5rem; border-radius: 9999px; background: var(--mc-sunken); border: 1px solid var(--mc-border); font-size: 0.8125rem; font-weight: 600; color: var(--mc-strong); }
        .mc__not-resident { display: inline-block; margin-top: 0.625rem; padding: 0.125rem 0.625rem; border: 3px solid #dc2626; color: #dc2626; border-radius: 0.625rem; font-size: 1.25rem; font-weight: 900; text-transform: uppercase; }
        .mc__message { margin-top: 0.75rem; font-size: 0.9375rem; color: var(--mc-muted); }
        .mc__rows { border-top: 1px solid var(--mc-border); }
        .mc__line { display: grid; grid-template-columns: 0.375rem 1fr; gap: 0.875rem; padding: 0.875rem 1.25rem; border-bottom: 1px solid var(--mc-border); }
        .mc__line:last-child { border-bottom: 0; }
        .mc__line > i { border-radius: 9999px; }
        .mc__label { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--mc-muted); }
        .mc__status { font-size: 1.25rem; font-weight: 800; color: var(--mc-strong); line-height: 1.25; }
        .mc__answers { margin-top: 0.25rem; font-size: 0.9375rem; color: var(--mc-strong); line-height: 1.45; }
        .mc__answers dt { display: inline; color: var(--mc-muted); }
        .mc__answers dd { display: inline; margin: 0; font-weight: 700; }
        .mc__foot { padding: 0.75rem 1.25rem; border-top: 1px solid var(--mc-border); background: var(--mc-sunken); }
        @media (max-width: 30rem) {
            .mc__who { flex-direction: column; align-items: stretch; }
            .mc__photo { width: 100%; max-width: 14rem; margin: 0 auto; }
            .mc__viewport--live { aspect-ratio: 1; }
        }
    </style>

    <div class="mc"
         x-data="{
            {{-- Any browser with a camera on a secure page: the reader below
                 falls back to jsQR where there's no BarcodeDetector (iPhone). --}}
            supported: !! navigator.mediaDevices?.getUserMedia,
            scanning: false,
            stream: null,
            {{-- Reads a QR code off the playing video, or null. --}}
            async reader() {
                if ('BarcodeDetector' in window) {
                    try {
                        if ((await BarcodeDetector.getSupportedFormats()).includes('qr_code')) {
                            const detector = new BarcodeDetector({ formats: ['qr_code'] })
                            return async (video) => (await detector.detect(video))[0]?.rawValue ?? null
                        }
                    } catch (e) {}
                }
                if (! window.jsQR) {
                    await new Promise((resolve, reject) => {
                        const script = document.createElement('script')
                        script.src = @js(\Filament\Support\Facades\FilamentAsset::getScriptSrc('jsqr'));
                        script.onload = resolve
                        script.onerror = reject
                        document.head.appendChild(script)
                    })
                }
                const canvas = document.createElement('canvas')
                const context = canvas.getContext('2d', { willReadFrequently: true })
                return async (video) => {
                    if (! video.videoWidth) return null
                    {{-- Downscaled: plenty for a pass held up to the camera, and fast. --}}
                    const scale = Math.min(1, 640 / video.videoWidth)
                    canvas.width = Math.round(video.videoWidth * scale)
                    canvas.height = Math.round(video.videoHeight * scale)
                    context.drawImage(video, 0, 0, canvas.width, canvas.height)
                    const image = context.getImageData(0, 0, canvas.width, canvas.height)
                    return window.jsQR(image.data, image.width, image.height, { inversionAttempts: 'dontInvert' })?.data ?? null
                }
            },
            async start() {
                let read
                try {
                    this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false })
                    read = await this.reader()
                } catch (e) {
                    this.stop()
                    this.supported = false
                    return
                }
                this.scanning = true
                await this.$nextTick()
                this.$refs.video.srcObject = this.stream
                await this.$refs.video.play()
                let last = 0
                const loop = async () => {
                    if (! this.scanning) return
                    {{-- A few reads a second is enough, and spares the battery. --}}
                    if (Date.now() - last > 150) {
                        last = Date.now()
                        try {
                            const code = await read(this.$refs.video)
                            if (code) {
                                {{-- One result at a time: pause until it's been read. --}}
                                this.scanning = false
                                await $wire.set('code', code)
                                await $wire.check()
                                setTimeout(() => { if (this.stream) { this.scanning = true; loop() } }, 2500)
                                return
                            }
                        } catch (e) {}
                    }
                    requestAnimationFrame(loop)
                }
                loop()
            },
            stop() {
                this.scanning = false
                this.stream?.getTracks().forEach((track) => track.stop())
                this.stream = null
            },
         }"
         x-on:livewire:navigating.window="stop()"
         {{-- Looking someone up: the camera is what's needed, straight away. --}}
         @if ($target === 'open') x-init="supported && start()" @endif>

        {{-- What a scan does --}}
        <section class="mc__card">
            <div class="mc__modes" style="padding: 0.75rem" role="group" aria-label="{{ __('What a scan does') }}">
                <button type="button" class="mc__mode" wire:click="setMode('check')" aria-pressed="{{ $mode === 'check' ? 'true' : 'false' }}">
                    <x-filament::icon icon="heroicon-o-shield-check"/> {{ __('Check the pass') }}
                </button>
                @if ($this->canOpenHolders())
                    <button type="button" class="mc__mode" wire:click="setMode('open')" aria-pressed="{{ $mode === 'open' ? 'true' : 'false' }}">
                        <x-filament::icon icon="heroicon-o-user"/> {{ __('Find the person') }}
                    </button>
                @endif
                @if ($meetings)
                    <button type="button" class="mc__mode" wire:click="setMode('meeting')" aria-pressed="{{ $mode === 'meeting' ? 'true' : 'false' }}">
                        <x-filament::icon icon="heroicon-o-building-library"/> {{ __('ALV in and out') }}
                    </button>
                @endif
                @if ($activities)
                    <button type="button" class="mc__mode" wire:click="setMode('activity')" aria-pressed="{{ $mode === 'activity' ? 'true' : 'false' }}">
                        <x-filament::icon icon="heroicon-o-calendar-days"/> {{ __('Check in at an activity') }}
                    </button>
                @endif
            </div>
            @if ($mode === 'meeting' && count($meetings) > 1)
                <div class="mc__which">
                    <select class="mc__select" wire:model.live="target" aria-label="{{ __('Which general meeting') }}">
                        @foreach ($meetings as $id => $label)
                            <option value="meeting:{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            @elseif ($mode === 'activity')
                <div class="mc__which">
                    <select class="mc__select" wire:model.live="target" aria-label="{{ __('Which activity') }}">
                        @foreach ($activities as $id => $label)
                            <option value="activity:{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            @elseif ($mode === 'meeting')
                <div class="mc__which" style="font-size: 0.875rem; font-weight: 600">{{ reset($meetings) }}</div>
            @endif
        </section>

        {{-- The camera --}}
        <section class="mc__card">
            <div class="mc__viewport" :class="stream && 'mc__viewport--live'">
                <video x-ref="video" x-show="stream" playsinline muted></video>
                <div class="mc__frame" x-show="stream" x-cloak></div>
                <div class="mc__idle" x-show="! stream">
                    <x-filament::icon icon="heroicon-o-qr-code"/>
                    <template x-if="supported">
                        <x-filament::button size="lg" icon="heroicon-m-camera" x-on:click="start()">{{ __('Scan with camera') }}</x-filament::button>
                    </template>
                    <p x-show="! supported">{{ __('The camera can\'t be used here: allow it in the browser, and use the admin over https. Or use a handheld scanner, or type the code.') }}</p>
                </div>
                <div class="mc__stop" x-show="stream" x-cloak>
                    <x-filament::button size="sm" color="gray" icon="heroicon-m-stop" x-on:click="stop()">{{ __('Stop camera') }}</x-filament::button>
                </div>
            </div>
            <form class="mc__manual" wire:submit="check">
                <input class="mc__input" type="text" wire:model="code" placeholder="{{ __('Or type or scan the code: HAVEN2:…') }}" autocomplete="off" autofocus aria-label="{{ __('Pass code') }}">
                <x-filament::button type="submit" color="gray">{{ __('Check') }}</x-filament::button>
            </form>
        </section>

        {{-- The result --}}
        @if ($result)
            {{-- In view straight away, also on a phone with the camera above it. --}}
            <section class="mc__card" role="status" wire:key="result-{{ $this->checkedCount }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })">
                <div @class(['mc__band', "mc--{$tone}"])>
                    <x-filament::icon :icon="$icon[$tone]"/>
                    <div class="mc__verdict">
                        @switch($result['result'])
                            @case('valid') {{ $result['repeat'] ? __('Valid - scanned before') : __('Valid') }} @break
                            @case('expired') {{ __('Code expired') }} @break
                            @case('inactive') {{ __('No longer a resident or member') }} @break
                            @default {{ __('Not a Haven pass') }}
                        @endswitch
                    </div>
                    @if ($result['result'] === 'valid' && $result['member']['kind'])
                        <div @class(['mc__kind', 'mc__kind--'.$result['member']['kind']])>
                            {{ $result['member']['kind'] === 'member' ? 'LID' : 'BEWONER' }}
                        </div>
                    @endif
                </div>

                <div class="mc__who">
                    @if ($result['member']['photo_url'] ?? null)
                        <img class="mc__photo" src="{{ $result['member']['photo_url'] }}" alt="{{ __('Photo of :name', ['name' => $result['member']['name']]) }}">
                    @endif
                    <div style="min-width: 0">
                        @if ($result['member'])
                            <div class="mc__name">{{ $result['member']['name'] }}</div>
                            <div class="mc__meta">
                                @if ($result['member']['is_member'])
                                    <span class="mc__chip">#{{ $result['member']['member_number'] }}</span>
                                    @if ($result['member']['member_type'])
                                        <span class="mc__chip">{{ $result['member']['member_type'] }}</span>
                                    @endif
                                    <span class="mc__chip">{{ $result['member']['has_voting_rights'] ? __('Can vote') : __('No voting rights') }}</span>
                                    @if ($result['member']['is_resident'])
                                        <span class="mc__chip">{{ __('Lives at Haven') }}</span>
                                    @endif
                                @elseif ($result['member']['is_resident'])
                                    <span class="mc__chip">{{ __('Resident, not a member') }}</span>
                                    <span class="mc__chip">{{ __('No voting rights') }}</span>
                                @endif
                            </div>
                            @if ($result['result'] === 'valid' && $result['member']['kind'] === 'member' && ! $result['member']['is_resident'])
                                <span class="mc__not-resident">Woont niet in Haven</span>
                            @endif
                        @endif
                        {{-- A plain valid pass says it all in the band above. --}}
                        <div class="mc__message" @if ($result['result'] === 'valid' && ! $result['repeat']) hidden @endif>
                            {{ $result['repeat'] ? __('This exact code was already scanned in the last few minutes. Fine at a second door; at the same door, ask to see the pass live.') : __($result['message']) }}
                        </div>
                    </div>
                </div>

                @if ($meetingScan || $checkIn)
                    <div class="mc__rows">
                        @if ($meetingScan)
                            @php
                                $meetingTone = match ($meetingScan['result']) {
                                    'arrived' => $meetingScan['capacity'] === 'appeal' || $meetingScan['voted_in_advance'] ? 'warn' : 'ok',
                                    'left', 'already_arrived', 'already_left' => 'warn',
                                    default => 'bad',
                                };
                            @endphp
                            <div class="mc__line">
                                <i @class(["mc--{$meetingTone}"])></i>
                                <div>
                                    <div class="mc__label">{{ __('General meeting') }}</div>
                                    <div class="mc__status">
                                        @switch($meetingScan['result'])
                                            @case('arrived') {{ __('Arrived at :time', ['time' => now()->format('H:i')]) }} @break
                                            @case('left') {{ __('Left at :time', ['time' => now()->format('H:i')]) }} @break
                                            @case('already_arrived') {{ __('Just scanned in') }} @break
                                            @case('already_left') {{ __('Just scanned out') }} @break
                                            @case('not_member') {{ __('Not a member: not recorded') }} @break
                                            @case('suspended') {{ __('Suspended member: no access') }} @break
                                            @default {{ __('Not recorded') }}
                                        @endswitch
                                    </div>
                                    @if (in_array($meetingScan['result'], ['arrived', 'already_arrived'], true))
                                        <div class="mc__answers">
                                            @if ($meetingScan['capacity'] === 'appeal')
                                                {{ __('Suspended: only here for their appeal, no vote') }}
                                            @else
                                                {{ $meetingScan['has_voting_rights'] ? __('Can vote') : __('No voting rights') }}
                                                @if ($meetingScan['proxies_for'])
                                                    · {{ __('votes by proxy for :names', ['names' => implode(', ', $meetingScan['proxies_for'])]) }}
                                                @endif
                                            @endif
                                        </div>
                                        @if ($meetingScan['voted_in_advance'])
                                            <div class="mc__answers">
                                                {{ __('Voted in advance by mail: those votes stand.') }}
                                                @if ($meetingScan['advance_items'] ?? [])
                                                    {{ __('Not again on: :items.', ['items' => implode(', ', $meetingScan['advance_items'])]) }}
                                                @else
                                                    {{ __("They don't vote again on the items in their mail.") }}
                                                @endif
                                            </div>
                                        @endif
                                    @endif
                                    <div class="mc__answers" style="color: var(--mc-muted)">
                                        {{ __('In the room: :present · votes: :votes', ['present' => $meetingScan['tally']['present'], 'votes' => $meetingScan['tally']['votes']]) }}
                                        @if ($meetingScan['tally']['proxy_votes'] || $meetingScan['tally']['advance_votes'])
                                            ({{ __(':proxies by proxy, :mail in advance by mail', ['proxies' => $meetingScan['tally']['proxy_votes'], 'mail' => $meetingScan['tally']['advance_votes']]) }})
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endif

                        @if ($checkIn)
                            @php
                                $checkInTone = match ($checkIn['result']) {
                                    'checked_in' => 'ok',
                                    'already_checked_in', 'waitlisted' => 'warn',
                                    default => 'bad',
                                };
                            @endphp
                            <div class="mc__line">
                                <i @class(["mc--{$checkInTone}"])></i>
                                <div>
                                    <div class="mc__label">{{ __('Activity') }}</div>
                                    <div class="mc__status">
                                        @switch($checkIn['result'])
                                            @case('checked_in') {{ __('Checked in') }} @break
                                            @case('already_checked_in') {{ __('Already checked in') }} @break
                                            @case('waitlisted') {{ __('On the waiting list, not signed up') }} @break
                                            @case('not_registered') {{ __('Not signed up for this activity') }} @break
                                            @default {{ __('Not checked in') }}
                                        @endswitch
                                    </div>
                                    @if ($checkIn['answers'] ?? [])
                                        <dl class="mc__answers">
                                            @foreach ($checkIn['answers'] as $answer)
                                                <div><dt>{{ $answer['label'] }}:</dt> <dd>{{ is_bool($answer['value']) ? ($answer['value'] ? __('yes') : __('no')) : $answer['value'] }}</dd></div>
                                            @endforeach
                                        </dl>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>
                @endif

                @if ($url = $this->holderUrl())
                    <div class="mc__foot">
                        <x-filament::button tag="a" :href="$url" wire:navigate icon="heroicon-m-arrow-right" icon-position="after" color="gray">
                            {{ __('Open :name', ['name' => $result['member']['name'] ?? '']) }}
                        </x-filament::button>
                    </div>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
