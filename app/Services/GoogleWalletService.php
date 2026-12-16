<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The Haven pass as a Google Wallet "Generic" pass, with a rotating barcode
 * from the same TOTP secret as the in-app pass (see MemberCardService), so
 * one scanner checks both. Members and residents get a different colour
 * and a big LID or BEWONER, so the difference shows at a glance.
 *
 * The pass is written to Google over the REST API first, and the save link
 * only names it - the card secret never travels in the link. Later changes
 * (moved out, membership ended, secret reset) are pushed to the same object.
 *
 * https://developers.google.com/wallet/generic/resources/rotating-barcodes
 */
class GoogleWalletService
{
    private const API = 'https://walletobjects.googleapis.com/walletobjects/v1';

    private const SCOPE = 'https://www.googleapis.com/auth/wallet_object.issuer';

    public function __construct(private MemberCardService $cards) {}

    public function isConfigured(): bool
    {
        return filled(config('wallet.google.issuer_id')) && is_readable((string) config('wallet.google.service_account'));
    }

    public function classId(): string
    {
        return config('wallet.google.issuer_id').'.'.config('wallet.google.class_suffix');
    }

    public function objectId(User $user): string
    {
        return config('wallet.google.issuer_id').'.'.config('wallet.google.class_suffix').'-user-'.$user->getKey();
    }

    /**
     * Creates or refreshes the pass at Google and returns the link that adds
     * it to the holder's wallet.
     */
    public function saveUrl(User $user): string
    {
        $this->upsert('genericClass', $this->classId(), $this->genericClass());
        $this->upsert('genericObject', $this->objectId($user), $this->genericObject($user));

        $user->forceFill(['google_wallet_issued_at' => now()])->saveQuietly();

        $jwt = $this->signJwt([
            'iss' => $this->credentials()['client_email'],
            'aud' => 'google',
            'typ' => 'savetowallet',
            'iat' => time(),
            'origins' => config('wallet.google.origins'),
            'payload' => [
                'genericObjects' => [['id' => $this->objectId($user), 'classId' => $this->classId()]],
            ],
        ]);

        return "https://pay.google.com/gp/v/save/{$jwt}";
    }

    /**
     * Pushes the holder's current state (and secret) to an issued pass.
     */
    public function sync(User $user): void
    {
        if (! $user->google_wallet_issued_at || ! $this->isConfigured()) {
            return;
        }

        $response = $this->client()->put(
            self::API.'/genericObject/'.rawurlencode($this->objectId($user)),
            $this->genericObject($user),
        );

        // Deleted at Google's side: nothing left to update.
        if ($response->status() !== 404) {
            $response->throw();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function genericClass(): array
    {
        return ['id' => $this->classId()];
    }

    /**
     * @return array<string, mixed>
     */
    public function genericObject(User $user): array
    {
        $holder = $this->cards->holder($user);
        $isMember = $holder['kind'] === 'member';
        $text = fn (string $value) => ['defaultValue' => ['language' => 'nl', 'value' => $value]];
        $since = $holder['member_since'] ? date('d-m-Y', strtotime($holder['member_since'])) : null;

        return array_filter([
            'id' => $this->objectId($user),
            'classId' => $this->classId(),
            // Shows the pass as expired; the barcode is then also refused by
            // the scanner, which checks the live situation.
            'state' => $holder['kind'] ? 'ACTIVE' : 'EXPIRED',
            'cardTitle' => $text('Haven Community'),
            // The header is the big line: what they are, not who.
            'subheader' => $text($user->name),
            'header' => $text($isMember ? ($holder['is_resident'] ? 'LID' : 'LID · WOONT NIET IN HAVEN') : 'BEWONER'),
            'hexBackgroundColor' => $isMember ? config('wallet.background_color') : config('wallet.resident_background_color'),
            'logo' => config('wallet.logo_url')
                ? ['sourceUri' => ['uri' => config('wallet.logo_url')], 'contentDescription' => $text('Haven Community')]
                : null,
            'textModulesData' => array_values(array_filter([
                $isMember ? ['id' => 'number', 'header' => 'Lidnummer', 'body' => (string) $holder['member_number']] : null,
                $isMember && $holder['member_type'] ? ['id' => 'type', 'header' => 'Soort lid', 'body' => $holder['member_type']] : null,
                $isMember && $since ? ['id' => 'since', 'header' => 'Lid sinds', 'body' => $since] : null,
                $isMember ? ['id' => 'resident', 'header' => 'Woont in Haven', 'body' => $holder['is_resident'] ? 'Ja' : 'Nee'] : null,
            ])),
            'rotatingBarcode' => [
                'type' => 'QR_CODE',
                'valuePattern' => str_replace('{totp}', '{totp_value_0}', $this->cards->pattern($user)),
                'alternateText' => $isMember ? 'Lid #'.$holder['member_number'] : 'Bewoner',
                'totpDetails' => [
                    'algorithm' => 'TOTP_SHA1',
                    'periodMillis' => (string) (MemberCardService::PERIOD * 1000),
                    'parameters' => [[
                        'key' => bin2hex($this->cards->secretFor($user)),
                        'valueLength' => (string) MemberCardService::DIGITS,
                    ]],
                ],
            ],
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function upsert(string $type, string $id, array $body): void
    {
        $response = $this->client()->post(self::API."/{$type}", $body);

        if ($response->status() === 409) {
            $response = $this->client()->put(self::API."/{$type}/".rawurlencode($id), $body);
        }

        $response->throw();
    }

    private function client(): PendingRequest
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(10);
    }

    /**
     * OAuth token for the service account (JWT bearer grant), cached a bit
     * short of its hour.
     */
    private function accessToken(): string
    {
        return Cache::remember('google-wallet-token', now()->addMinutes(50), function () {
            $credentials = $this->credentials();

            return Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->signJwt([
                    'iss' => $credentials['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => 'https://oauth2.googleapis.com/token',
                    'iat' => time(),
                    'exp' => time() + 3600,
                ]),
            ])->throw()->json('access_token');
        });
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signJwt(array $claims): string
    {
        $encode = fn (string $data) => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $input = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode(json_encode($claims, JSON_UNESCAPED_SLASHES));

        if (! openssl_sign($input, $signature, $this->credentials()['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the Google Wallet JWT.');
        }

        return $input.'.'.$encode($signature);
    }

    /**
     * @return array{client_email: string, private_key: string}
     */
    private function credentials(): array
    {
        $credentials = json_decode((string) file_get_contents((string) config('wallet.google.service_account')), true);

        if (! isset($credentials['client_email'], $credentials['private_key'])) {
            throw new RuntimeException('The Google Wallet service account key is missing or invalid.');
        }

        return $credentials;
    }
}
