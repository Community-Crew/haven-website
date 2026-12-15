<?php

use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\EnsureUserIsActivated;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class, EnsureUserIsActivated::class]);

    config([
        'services.whatsapp.number' => '31201234567',
        'services.whatsapp.app_secret' => 'app-secret',
        'services.whatsapp.verify_token' => 'verify-token',
        'services.whatsapp.access_token' => 'access-token',
        'services.whatsapp.phone_number_id' => '1234',
    ]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.reply']]])]);

    $this->user = User::factory()->create([
        'email' => 'verify-'.uniqid().'@example.com',
        'keycloak_id' => 'kc-'.uniqid(),
        'activated_at' => now(),
        'phone' => '+31631415926',
    ]);
    $this->actingAs($this->user);
});

function startVerification(): string
{
    return test()->postJson('/api/v1/user/phone-verification')->assertOk()->json('data.code');
}

function whatsAppMessage(string $from, string $body, string $id = 'wamid.1', string $secret = 'app-secret'): TestResponse
{
    $payload = json_encode([
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => '1',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => '1234'],
                    'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Someone']]],
                    'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $body]]],
                ],
            ]],
        ]],
    ]);

    return test()->call('POST', '/api/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
    ], $payload);
}

it('gives a code and a WhatsApp link with the code filled in', function () {
    $response = $this->postJson('/api/v1/user/phone-verification')->assertOk();

    expect($response->json('data.code'))->toMatch('/^HAVEN-[A-Z2-9]{6}$/')
        ->and($response->json('data.whatsapp_url'))
        ->toStartWith('https://wa.me/31201234567?text=')
        ->toContain(rawurlencode($response->json('data.code')));
});

it('is unavailable while WhatsApp is not set up', function () {
    config(['services.whatsapp.app_secret' => null]);

    $this->postJson('/api/v1/user/phone-verification')
        ->assertStatus(503)
        ->assertJsonPath('errors', 'PHONE_VERIFICATION_UNAVAILABLE');
});

it('verifies the number the code was sent from and confirms it', function () {
    $code = startVerification();

    whatsAppMessage('31631415926', "Mijn Haven-verificatiecode: {$code}")->assertOk();

    $user = $this->user->fresh();
    expect($user->phone_verified_at)->not->toBeNull()
        ->and($user->phone)->toBe('+31631415926');

    Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v23.0/1234/messages'
        && $request['to'] === '31631415926'
        && str_contains($request['text']['body'], 'geverifieerd'));
});

it('stores the sending number when it differs from the one typed in', function () {
    $code = startVerification();

    whatsAppMessage('4915127384910', "my code is {$code}")->assertOk();

    expect($this->user->fresh())
        ->phone->toBe('+4915127384910')
        ->phone_verified_at->not->toBeNull();
});

it('accepts the code in lower case or without the dash', function () {
    $code = str_replace('HAVEN-', '', startVerification());

    whatsAppMessage('31631415926', 'haven '.strtolower($code))->assertOk();

    expect($this->user->fresh()->phone_verified_at)->not->toBeNull();
});

it('uses a code only once', function () {
    $code = startVerification();
    whatsAppMessage('31631415926', $code, 'wamid.1');
    $this->user->fresh()->update(['phone_verified_at' => null]);

    whatsAppMessage('31631415926', $code, 'wamid.2');

    expect($this->user->fresh()->phone_verified_at)->toBeNull();
    Http::assertSent(fn ($request) => str_contains($request['text']['body'], 'onbekend of verlopen'));
});

it('does not accept an expired code', function () {
    $code = startVerification();
    $this->travel(16)->minutes();

    whatsAppMessage('31631415926', $code);

    expect($this->user->fresh()->phone_verified_at)->toBeNull();
});

it('replaces the previous code when a new one is requested', function () {
    $old = startVerification();
    startVerification();

    whatsAppMessage('31631415926', $old);

    expect($this->user->fresh()->phone_verified_at)->toBeNull();
});

it('handles a message Meta delivers twice only once', function () {
    $code = startVerification();

    whatsAppMessage('31631415926', $code, 'wamid.same');
    whatsAppMessage('31631415926', $code, 'wamid.same');

    Http::assertSentCount(1);
});

it('refuses a webhook call with a wrong signature', function () {
    $code = startVerification();

    whatsAppMessage('31631415926', $code, secret: 'wrong')->assertForbidden();

    expect($this->user->fresh()->phone_verified_at)->toBeNull();
});

it('answers the webhook handshake only with the right verify token', function () {
    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-token&hub.challenge=12345')
        ->assertOk()
        ->assertSeeText('12345');

    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=12345')
        ->assertForbidden();
});

it('drops the verification when the number changes', function () {
    $this->user->update(['phone_verified_at' => now()]);

    $this->patchJson('/api/v1/user/contact-details', ['phone' => '06 27182818'])->assertOk();

    expect($this->user->fresh()->phone_verified_at)->toBeNull();
});

it('keeps the verification when the same number is saved again', function () {
    $this->user->update(['phone_verified_at' => now()]);

    $this->patchJson('/api/v1/user/contact-details', ['phone' => '06 31415926'])->assertOk();

    expect($this->user->fresh()->phone_verified_at)->not->toBeNull();
});

it('only counts a verified number once verification is required', function () {
    expect($this->user->hasUsablePhone())->toBeTrue();

    AppSetting::set(AppSetting::PHONE_VERIFICATION_REQUIRED, true);
    expect($this->user->fresh()->hasUsablePhone())->toBeFalse();

    $this->user->update(['phone_verified_at' => now()]);
    expect($this->user->fresh()->hasUsablePhone())->toBeTrue();
});

it('trusts a verified number even if it looks made up', function () {
    $this->user->update(['phone' => '+31612345678', 'phone_verified_at' => now()]);

    expect($this->user->fresh()->hasUsablePhone())->toBeTrue();
});

it('shows the verification state on the profile', function () {
    AppSetting::set(AppSetting::PHONE_VERIFICATION_REQUIRED, true);

    $this->getJson('/api/v1/user')
        ->assertOk()
        ->assertJsonPath('data.phone_verified', false)
        ->assertJsonPath('data.phone_verification_required', true)
        ->assertJsonPath('data.phone_verification_available', true);
});
