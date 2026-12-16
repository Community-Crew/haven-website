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
    </style>

    <div class="mc"
         x-data="{
            supported: 'BarcodeDetector' in window,
            scanning: false,
            stream: null,
            async start() {
                try {
                    this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
                } catch (e) {
                    this.supported = false
                    return
                }
                this.scanning = true
                await this.$nextTick()
                this.$refs.video.srcObject = this.stream
                await this.$refs.video.play()
                const detector = new BarcodeDetector({ formats: ['qr_code'] })
                const loop = async () => {
                    if (! this.scanning) return
                    try {
                        const codes = await detector.detect(this.$refs.video)
                        if (codes.length) {
                            {{-- One result at a time: pause until it's been read. --}}
                            this.scanning = false
                            await $wire.set('code', codes[0].rawValue)
                            await $wire.check()
                            setTimeout(() => { if (this.stream) { this.scanning = true; loop() } }, 2500)
                            return
                        }
                    } catch (e) {}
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
         x-on:livewire:navigating.window="stop()">
        <section class="mc__panel">
            <select class="mc__select" wire:model.live="activityId" aria-label="Activity">
                <option value="">Only check the pass</option>
                @foreach ($this->activityOptions() as $id => $label)
                    <option value="{{ $id }}">Check in at: {{ $label }}</option>
                @endforeach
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
            <p class="mc__hint" x-show="! supported">This browser can't read QR codes with the camera (iPhone Safari, Firefox). Use a handheld scanner, or Chrome on Android.</p>
        </section>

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
                <div class="mc__message">
                    {{ $result['repeat'] ? 'This exact code was already scanned in the last few minutes. Fine at a second door; at the same door, ask to see the card live.' : $result['message'] }}
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
