<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Reverse" phone verification over WhatsApp, so there's no per-SMS cost:
 * the app opens WhatsApp with a message holding a one-time code, the
 * resident sends it to Haven's number, and Meta's webhook hands it to
 * handleIncoming(). The number it came from is the one that gets verified
 * - it's the one they've just proven they use, which also corrects a typo
 * in the number they entered. Codes live only in the cache.
 */
class PhoneVerificationService
{
    public const CODE_TTL_MINUTES = 15;

    /**
     * No 0/O/1/I, so a code read off a screen can't be mistyped.
     */
    protected const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected const CODE_LENGTH = 6;

    public function enabled(): bool
    {
        return filled(config('services.whatsapp.number')) && filled(config('services.whatsapp.app_secret'));
    }

    /**
     * @return array{code: string, whatsapp_url: string, expires_at: Carbon}
     */
    public function start(User $user): array
    {
        // One code per user at a time: asking again replaces the old one.
        if ($previous = Cache::pull($this->userKey($user))) {
            Cache::forget($this->codeKey($previous));
        }

        do {
            $code = collect(range(1, self::CODE_LENGTH))
                ->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])
                ->implode('');
        } while (Cache::has($this->codeKey($code)));

        $expiresAt = now()->addMinutes(self::CODE_TTL_MINUTES);
        Cache::put($this->codeKey($code), $user->id, $expiresAt);
        Cache::put($this->userKey($user), $code, $expiresAt);

        $text = $user->locale === 'en'
            ? "My Haven verification code: HAVEN-{$code}"
            : "Mijn Haven-verificatiecode: HAVEN-{$code}";

        return [
            'code' => "HAVEN-{$code}",
            'whatsapp_url' => 'https://wa.me/'.config('services.whatsapp.number').'?text='.rawurlencode($text),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Webhook payload: https://developers.facebook.com/docs/whatsapp/cloud-api/webhooks/components
     * Delivery statuses and anything that isn't a text message are ignored.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleIncoming(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                foreach ($change['value']['messages'] ?? [] as $message) {
                    if (($message['type'] ?? null) === 'text' && isset($message['from'], $message['id'])) {
                        $this->handleMessage((string) $message['id'], (string) $message['from'], (string) ($message['text']['body'] ?? ''));
                    }
                }
            }
        }
    }

    protected function handleMessage(string $id, string $from, string $body): void
    {
        // Meta retries a webhook it thinks failed; the same message must
        // not be handled (or answered) twice.
        if (! Cache::add("whatsapp-message:{$id}", true, now()->addDay())) {
            return;
        }

        if (! preg_match('/HAVEN[\s-]*([A-Z0-9]{'.self::CODE_LENGTH.'})\b/i', $body, $match)) {
            $this->reply($from, "Dit nummer is alleen voor het verifiëren van je telefoonnummer in de Haven-app.\n\nThis number is only for verifying your phone number in the Haven app.");

            return;
        }

        $code = Str::upper($match[1]);
        $user = User::find(Cache::pull($this->codeKey($code)));

        if (! $user) {
            $this->reply($from, "Deze code is onbekend of verlopen. Vraag in de app een nieuwe aan.\n\nThis code is unknown or has expired. Request a new one in the app.");

            return;
        }

        Cache::forget($this->userKey($user));

        $user->update([
            // wa_id: the number in international format without the +.
            'phone' => '+'.preg_replace('/\D/', '', $from),
            'phone_verified_at' => now(),
        ]);

        $this->reply($from, $user->locale === 'en'
            ? 'Thanks! Your phone number is verified. You can go back to the Haven app.'
            : 'Bedankt! Je telefoonnummer is geverifieerd. Je kunt terug naar de Haven-app.');
    }

    /**
     * Free-form text is allowed (and free) because the resident messaged
     * first. Best effort: verification doesn't depend on it.
     */
    protected function reply(string $to, string $text): void
    {
        $token = config('services.whatsapp.access_token');
        $phoneNumberId = config('services.whatsapp.phone_number_id');

        if (blank($token) || blank($phoneNumberId)) {
            return;
        }

        try {
            Http::withToken($token)
                ->acceptJson()
                ->timeout(5)
                ->post(sprintf('https://graph.facebook.com/%s/%s/messages', config('services.whatsapp.graph_version'), $phoneNumberId), [
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                    'type' => 'text',
                    'text' => ['body' => $text],
                ])
                ->throw();
        } catch (Throwable $e) {
            Log::warning('WhatsApp reply failed', ['error' => $e->getMessage()]);
        }
    }

    protected function codeKey(string $code): string
    {
        return "phone-verification:code:{$code}";
    }

    protected function userKey(User $user): string
    {
        return "phone-verification:user:{$user->id}";
    }
}
