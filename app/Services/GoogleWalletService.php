<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The member card as a Google Wallet "Generic" pass, with a rotating barcode
 * from the same TOTP secret as the in-app card (see MemberCardService), so
 * one scanner checks both.
 *
 * The pass is written to Google over the REST API first, and the save link
 * only names it - the card secret never travels in the link. Later changes
 * (membership ended, secret reset) are pushed to the same object.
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

    public function objectId(Membership $membership): string
    {
        return config('wallet.google.issuer_id').'.'.config('wallet.google.class_suffix').'-'.$membership->getKey();
    }

    /**
     * Creates or refreshes the pass at Google and returns the link that adds
     * it to the member's wallet.
     */
    public function saveUrl(Membership $membership): string
    {
        $this->upsert('genericClass', $this->classId(), $this->genericClass());
        $this->upsert('genericObject', $this->objectId($membership), $this->genericObject($membership));

        $membership->forceFill(['google_wallet_issued_at' => now()])->save();

        $jwt = $this->signJwt([
            'iss' => $this->credentials()['client_email'],
            'aud' => 'google',
            'typ' => 'savetowallet',
            'iat' => time(),
            'origins' => config('wallet.google.origins'),
            'payload' => [
                'genericObjects' => [['id' => $this->objectId($membership), 'classId' => $this->classId()]],
            ],
        ]);

        return "https://pay.google.com/gp/v/save/{$jwt}";
    }

    /**
     * Pushes the membership's current state (and secret) to an issued pass.
     */
    public function sync(Membership $membership): void
    {
        if (! $membership->google_wallet_issued_at || ! $this->isConfigured()) {
            return;
        }

        $response = $this->client()->put(
            self::API.'/genericObject/'.rawurlencode($this->objectId($membership)),
            $this->genericObject($membership),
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
    public function genericObject(Membership $membership): array
    {
        $membership->loadMissing(['user', 'memberType']);
        $active = $membership->status === MembershipStatus::ACTIVE;
        $text = fn (string $value) => ['defaultValue' => ['language' => 'nl', 'value' => $value]];

        return array_filter([
            'id' => $this->objectId($membership),
            'classId' => $this->classId(),
            // Shows the pass as expired; the barcode is then also refused by
            // the scanner, which checks the live membership.
            'state' => $active ? 'ACTIVE' : 'EXPIRED',
            'cardTitle' => $text('Haven Community'),
            'subheader' => $text('Lidmaatschap'),
            'header' => $text($membership->user->name),
            'hexBackgroundColor' => config('wallet.background_color'),
            'logo' => config('wallet.logo_url')
                ? ['sourceUri' => ['uri' => config('wallet.logo_url')], 'contentDescription' => $text('Haven Community')]
                : null,
            'textModulesData' => array_values(array_filter([
                ['id' => 'number', 'header' => 'Lidnummer', 'body' => (string) $membership->member_number],
                $membership->memberType ? ['id' => 'type', 'header' => 'Soort lid', 'body' => $membership->memberType->name] : null,
                $membership->joined_at ? ['id' => 'since', 'header' => 'Lid sinds', 'body' => $membership->joined_at->format('d-m-Y')] : null,
            ])),
            'rotatingBarcode' => [
                'type' => 'QR_CODE',
                'valuePattern' => MemberCardService::PREFIX.':'.$membership->member_number.':{totp_value_0}',
                'alternateText' => 'Lid #'.$membership->member_number,
                'totpDetails' => [
                    'algorithm' => 'TOTP_SHA1',
                    'periodMillis' => (string) (MemberCardService::PERIOD * 1000),
                    'parameters' => [[
                        'key' => bin2hex($this->cards->secretFor($membership)),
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
