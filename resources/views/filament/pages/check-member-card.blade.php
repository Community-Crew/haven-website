@php
    $result = $this->result;
    $tone = match ($result['result'] ?? null) {
        'valid' => $result['repeat'] ? 'warn' : 'ok',
        null => null,
        default => 'bad',
    };
@endphp

<x-filament-panels::page>
    <style>
        .mc { --mc-border: var(--gray-200); --mc-muted: var(--gray-500); --mc-surface: #fff; --mc-strong: var(--gray-950); max-width: 40rem; }
        html.dark .mc { --mc-border: rgba(255, 255, 255, 0.1); --mc-muted: var(--gray-400); --mc-surface: var(--gray-900); --mc-strong: #fff; }
        .mc__panel { background: var(--mc-surface); border: 1px solid var(--mc-border); border-radius: 0.75rem; padding: 1.25rem; margin-bottom: 1rem; }
        .mc__row { display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap; }
        .mc__row form { flex: 1 1 14rem; display: flex; gap: 0.5rem; }
        .mc__input { flex: 1; min-width: 0; border: 1px solid var(--mc-border); border-radius: 0.5rem; padding: 0.5rem 0.75rem; background: transparent; color: var(--mc-strong); font-family: ui-monospace, monospace; }
        .mc__video { width: 100%; border-radius: 0.75rem; margin-top: 1rem; background: #000; aspect-ratio: 4 / 3; object-fit: cover; }
        .mc__hint { font-size: 0.8125rem; color: var(--mc-muted); margin-top: 0.75rem; }
        .mc__result { border-radius: 1rem; padding: 1.5rem; color: #fff; }
        .mc__result--ok { background: #059669; }
        .mc__result--warn { background: #d97706; }
        .mc__result--bad { background: #dc2626; }
        .mc__verdict { font-size: 2rem; font-weight: 800; line-height: 1.1; }
        .mc__name { font-size: 1.5rem; font-weight: 700; margin-top: 0.75rem; }
        .mc__meta { margin-top: 0.25rem; opacity: 0.9; }
        .mc__message { margin-top: 0.75rem; font-size: 0.9375rem; }
        /* What they are, as big as it gets: the colours match the pass. */
        .mc__kind { display: inline-block; margin-top: 1rem; padding: 0.25rem 1rem; border-radius: 0.75rem; font-size: 3rem; font-weight: 900; letter-spacing: 0.05em; line-height: 1.1; }
        .mc__kind--member { background: #091d4b; color: #ffbf38; }
        .mc__kind--resident { background: #ffbf38; color: #091d4b; }
        .mc__not-resident { display: inline-block; margin-top: 0.5rem; padding: 0.25rem 0.75rem; border: 3px solid #fff; border-radius: 0.75rem; font-size: 1.75rem; font-weight: 900; text-transform: uppercase; line-height: 1.1; }
        .mc__select { width: 100%; border: 1px solid var(--mc-border); border-radius: 0.5rem; padding: 0.5rem 0.75rem; background: transparent; color: var(--mc-strong); margin-bottom: 0.75rem; }
        .mc__select option { color: #000; }
        .mc__checkin { border-radius: 1rem; padding: 1rem 1.5rem; color: #fff; margin-bottom: 1rem; font-size: 1.5rem; font-weight: 800; }
        .mc__answers { margin-top: 0.75rem; font-size: 1.125rem; font-weight: 600; line-height: 1.4; }
        .mc__answers dt { display: inline; opacity: 0.85; }
        .mc__answers dd { display: inline; margin: 0; font-weight: 800; }
        /* The board's photo of them: big enough to compare with the face in front of you. */
        .mc__photo { display: block; width: 10rem; aspect-ratio: 3 / 4; object-fit: cover; border-radius: 0.75rem; border: 3px solid #fff; margin-top: 1rem; background: rgba(0, 0, 0, 0.2); }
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
                        script.src = @js(\Filament\Support\Facades\FilamentAsset::getScriptSrc('jsqr'))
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
        <section class="mc__panel">
            <select class="mc__select" wire:model.live="target" aria-label="Activity or meeting">
                <option value="">Only check the pass</option>
                @if ($this->canOpenHolders())
                    <option value="open">{{ __('Open the person in the admin') }}</option>
                @endif
                @if ($meetings = $this->meetingOptions())
                    <optgroup label="{{ __('General meeting (in and out)') }}">
                        @foreach ($meetings as $id => $label)
                            <option value="meeting:{{ $id }}">ALV: {{ $label }}</option>
                        @endforeach
                    </optgroup>
                @endif
                <optgroup label="Activities">
                    @foreach ($this->activityOptions() as $id => $label)
                        <option value="activity:{{ $id }}">Check in at: {{ $label }}</option>
                    @endforeach
                </optgroup>
            </select>
            <div class="mc__row">
                <template x-if="supported">
                    <div>
                        <x-filament::button icon="heroicon-m-camera" x-show="! stream" x-on:click="start()">Scan with camera</x-filament::button>
                        <x-filament::button color="gray" icon="heroicon-m-stop" x-show="stream" x-on:click="stop()">Stop camera</x-filament::button>
                    </div>
                </template>
                <form wire:submit="check">
                    <input class="mc__input" type="text" wire:model="code" placeholder="HAVEN2:..." autocomplete="off" autofocus aria-label="Card code">
                    <x-filament::button type="submit" color="gray">Check</x-filament::button>
                </form>
            </div>
            <video class="mc__video" x-ref="video" x-show="stream" playsinline muted></video>
            <p class="mc__hint" x-show="! supported">{{ __('The camera can\'t be used here: allow it in the browser, and use the admin over https. Or use a handheld scanner, or type the code.') }}</p>
        </section>

        @if ($meetingScan)
            @php
                $meetingTone = match ($meetingScan['result']) {
                    'arrived' => $meetingScan['capacity'] === 'appeal' || $meetingScan['voted_in_advance'] ? 'warn' : 'ok',
                    'left', 'already_arrived', 'already_left' => 'warn',
                    default => 'bad',
                };
            @endphp
            <section @class(['mc__checkin', "mc__result--{$meetingTone}"]) role="status" wire:key="meeting-{{ $this->checkedCount }}">
                @switch($meetingScan['result'])
                    @case('arrived') {{ __('Arrived at :time', ['time' => now()->format('H:i')]) }} @break
                    @case('left') {{ __('Left at :time', ['time' => now()->format('H:i')]) }} @break
                    @case('already_arrived') {{ __('Just scanned in') }} @break
                    @case('already_left') {{ __('Just scanned out') }} @break
                    @case('not_member') {{ __('Not a member: not recorded') }} @break
                    @case('suspended') {{ __('Suspended member: no access') }} @break
                    @default {{ __('Not recorded') }}
                @endswitch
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
                <div class="mc__answers">
                    {{ __('In the room: :present · votes: :votes', ['present' => $meetingScan['tally']['present'], 'votes' => $meetingScan['tally']['votes']]) }}
                    @if ($meetingScan['tally']['proxy_votes'] || $meetingScan['tally']['advance_votes'])
                        ({{ __(':proxies by proxy, :mail in advance by mail', ['proxies' => $meetingScan['tally']['proxy_votes'], 'mail' => $meetingScan['tally']['advance_votes']]) }})
                    @endif
                </div>
            </section>
        @endif

        @if ($checkIn)
            @php
                $checkInTone = match ($checkIn['result']) {
                    'checked_in' => 'ok',
                    'already_checked_in', 'waitlisted' => 'warn',
                    default => 'bad',
                };
            @endphp
            <section @class(['mc__checkin', "mc__result--{$checkInTone}"]) role="status" wire:key="checkin-{{ $this->checkedCount }}">
                @switch($checkIn['result'])
                    @case('checked_in') Checked in @break
                    @case('already_checked_in') Already checked in @break
                    @case('waitlisted') On the waiting list, not signed up @break
                    @case('not_registered') Not signed up for this activity @break
                    @default Not checked in
                @endswitch
                @if ($checkIn['answers'] ?? [])
                    <dl class="mc__answers">
                        @foreach ($checkIn['answers'] as $answer)
                            <div><dt>{{ $answer['label'] }}:</dt> <dd>{{ is_bool($answer['value']) ? ($answer['value'] ? 'ja' : 'nee') : $answer['value'] }}</dd></div>
                        @endforeach
                    </dl>
                @endif
            </section>
        @endif

        @if ($result)
            <section @class(['mc__result', "mc__result--{$tone}"]) role="status" wire:key="result-{{ $this->checkedCount }}">
                <div class="mc__verdict">
                    @switch($result['result'])
                        @case('valid') {{ $result['repeat'] ? 'Valid - scanned before' : 'Valid' }} @break
                        @case('expired') Code expired @break
                        @case('inactive') No longer a resident or member @break
                        @default Not a Haven pass
                    @endswitch
                </div>
                @if ($result['result'] === 'valid' && $result['member']['kind'])
                    <div @class(['mc__kind', 'mc__kind--'.$result['member']['kind']])>
                        {{ $result['member']['kind'] === 'member' ? 'LID' : 'BEWONER' }}
                    </div>
                    @if ($result['member']['kind'] === 'member' && ! $result['member']['is_resident'])
                        <div><span class="mc__not-resident">Woont niet in Haven</span></div>
                    @endif
                @endif
                @if ($result['member']['photo_url'] ?? null)
                    <img class="mc__photo" src="{{ $result['member']['photo_url'] }}" alt="{{ __('Photo of :name', ['name' => $result['member']['name']]) }}">
                @endif
                @if ($result['member'])
                    <div class="mc__name">{{ $result['member']['name'] }}</div>
                    <div class="mc__meta">
                        @if ($result['member']['is_member'])
                            #{{ $result['member']['member_number'] }}
                            @if ($result['member']['member_type']) · {{ $result['member']['member_type'] }} @endif
                            · {{ $result['member']['has_voting_rights'] ? 'Can vote' : 'No voting rights' }}
                            @if ($result['member']['is_resident']) · Lives at Haven @endif
                        @elseif ($result['member']['is_resident'])
                            Resident, not a member · no voting rights
                        @endif
                    </div>
                @endif
                @if ($url = $this->holderUrl())
                    <div style="margin-top: 1rem">
                        <x-filament::button tag="a" :href="$url" wire:navigate icon="heroicon-m-user" color="gray">
                            {{ __('Open :name', ['name' => $result['member']['name'] ?? '']) }}
                        </x-filament::button>
                    </div>
                @endif
                <div class="mc__message">
                    {{ $result['repeat'] ? 'This exact code was already scanned in the last few minutes. Fine at a second door; at the same door, ask to see the card live.' : $result['message'] }}
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
