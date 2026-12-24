{{--
    Takes a member photo with the device's camera, straight in the admin:
    a live preview, cropped to 3:4 like uploaded photos, snapped into the
    field's state as a JPEG data URL. Cameras need a secure page (https or
    localhost); without one, or without permission, it says so.
--}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-data="{
            state: $wire.$entangle(@js($getStatePath())),
            stream: null,
            facing: 'user',
            error: null,
            async start() {
                this.stop();
                this.error = null;
                if (! navigator.mediaDevices?.getUserMedia) {
                    this.error = @js(__('This browser can\'t use a camera here. It needs a secure (https) page.'));
                    return;
                }
                try {
                    this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: this.facing, width: { ideal: 1280 } }, audio: false });
                    this.$refs.video.srcObject = this.stream;
                    await this.$refs.video.play();
                } catch (e) {
                    this.error = e?.name === 'NotAllowedError'
                        ? @js(__('The camera wasn\'t allowed. Allow it in the browser and try again.'))
                        : @js(__('No camera could be started.'));
                }
            },
            stop() {
                this.stream?.getTracks().forEach((track) => track.stop());
                this.stream = null;
            },
            flip() {
                this.facing = this.facing === 'user' ? 'environment' : 'user';
                this.start();
            },
            snap() {
                const video = this.$refs.video;
                const width = video.videoWidth, height = video.videoHeight;
                if (! width || ! height) return;
                // The largest 3:4 portrait out of the middle of the frame.
                const cropWidth = Math.min(width, height * 3 / 4), cropHeight = cropWidth * 4 / 3;
                const canvas = document.createElement('canvas');
                canvas.width = 600;
                canvas.height = 800;
                canvas.getContext('2d').drawImage(video, (width - cropWidth) / 2, (height - cropHeight) / 2, cropWidth, cropHeight, 0, 0, 600, 800);
                this.state = canvas.toDataURL('image/jpeg', 0.9);
                this.stop();
            },
            retake() {
                this.state = null;
                this.start();
            },
            destroy() {
                this.stop();
            },
        }"
        x-init="start()"
        class="flex flex-col items-center gap-3"
    >
        <p x-show="error" x-text="error" class="text-sm text-danger-600 dark:text-danger-400"></p>

        <div class="relative w-60 overflow-hidden rounded-xl bg-gray-950" style="aspect-ratio: 3 / 4">
            <video x-ref="video" x-show="! state" playsinline muted class="h-full w-full object-cover" :style="facing === 'user' ? 'transform: scaleX(-1)' : ''"></video>
            <img x-show="state" :src="state" alt="" class="h-full w-full object-cover">
        </div>

        <div class="flex gap-2">
            <template x-if="! state">
                <div class="flex gap-2">
                    <x-filament::button type="button" icon="heroicon-m-camera" x-on:click="snap()" x-bind:disabled="! stream">
                        {{ __('Take photo') }}
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" icon="heroicon-m-arrow-path" x-on:click="flip()">
                        {{ __('Other camera') }}
                    </x-filament::button>
                </div>
            </template>
            <template x-if="state">
                <x-filament::button type="button" color="gray" icon="heroicon-m-arrow-uturn-left" x-on:click="retake()">
                    {{ __('Retake') }}
                </x-filament::button>
            </template>
        </div>
    </div>
</x-dynamic-component>
