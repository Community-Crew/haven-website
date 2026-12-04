<?php

use App\Enums\MembershipStatus;
use App\Filament\Pages\CheckMemberCard;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Jobs\SyncGoogleWalletPass;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\GoogleWalletService;
use App\Services\MemberCardService;
use App\Support\Totp;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Mail::fake();
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);
    $this->type = MemberType::create(['name' => 'Gewoon lid', 'has_voting_rights' => true]);
});

function cardUser(array $attributes = []): User
{
    $id = Str::random(8);

    return User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now(), ...$attributes]);
}

function activeMember(?User $user = null): Membership
{
    return Membership::create([
        'user_id' => ($user ?? cardUser())->id,
        'member_type_id' => MemberType::where('name', 'Gewoon lid')->value('id'),
        'status' => MembershipStatus::ACTIVE,
        'has_voting_rights' => true,
        'joined_at' => '2026-09-01',
    ])->fresh();
}

function cardChecker(): User
{
    $user = cardUser();
    $user->givePermissionTo(Permission::findOrCreate('View:CheckMemberCard', 'web'));

    return $user;
}

it('matches the RFC 6238 test vectors', function (int $time, string $code) {
    expect(Totp::code('12345678901234567890', $time, 30, 8))->toBe($code);
})->with([
    [59, '94287082'],
    [1111111109, '07081804'],
    [1234567890, '89005924'],
    [2000000000, '69279037'],
]);

it('numbers memberships as they become active, and never twice', function () {
    $first = activeMember();
    $pending = Membership::create(['user_id' => cardUser()->id, 'status' => MembershipStatus::PENDING]);
    $second = activeMember();

    expect($first->member_number)->toBe(1)
        ->and($second->member_number)->toBe(2)
        ->and($pending->fresh()->member_number)->toBeNull();

    $pending->update(['member_type_id' => $this->type->id, 'status' => MembershipStatus::ACTIVE]);
    $first->update(['status' => MembershipStatus::ENDED]);

    expect($pending->fresh()->member_number)->toBe(3)
        ->and($first->fresh()->member_number)->toBe(1);
});

it('gives an active member their card with what the app needs for the code', function () {
    $membership = activeMember();
    $this->actingAs($membership->user);

    $card = $this->getJson('/api/v1/user/member-card')
        ->assertOk()
        ->assertJsonPath('data.member_number', $membership->member_number)
        ->assertJsonPath('data.member_type', 'Gewoon lid')
        ->assertJsonPath('data.has_voting_rights', true)
        ->assertJsonPath('data.code.algorithm', 'TOTP_SHA1')
        ->assertJsonPath('data.wallets.google', false)
        ->json('data');

    // What the app computes from that is accepted by the scanner.
    $code = Totp::code(hex2bin($card['code']['secret']), time(), $card['code']['period'], $card['code']['digits']);
    $scanned = str_replace('{totp}', $code, $card['code']['pattern']);

    expect(app(MemberCardService::class)->check($scanned)['result'])->toBe('valid');
});

it('has no card without an active membership', function () {
    $membership = Membership::create(['user_id' => cardUser()->id, 'status' => MembershipStatus::PENDING]);
    $this->actingAs($membership->user);

    $this->getJson('/api/v1/user/member-card')->assertNotFound()->assertJsonPath('errors', 'NO_MEMBER_CARD');
});

it('keeps the card secret out of the audit log and serialization', function () {
    $membership = activeMember();
    app(MemberCardService::class)->secretFor($membership);

    expect($membership->fresh()->toArray())->not->toHaveKey('card_secret');
    expect(Activity::where('subject_type', $membership->getMorphClass())->get()->pluck('properties')->toJson())
        ->not->toContain('card_secret');
});

it('checks codes: valid, expired, unknown, inactive, and repeated', function () {
    $cards = app(MemberCardService::class);
    $membership = activeMember();
    $now = 1_800_000_000;

    expect($cards->check($cards->payload($membership, $now), $now))
        ->result->toBe('valid')
        ->repeat->toBeFalse()
        ->and($cards->check($cards->payload($membership, $now), $now)['repeat'])->toBeTrue()
        // A minute of clock drift is fine, a screenshot from five minutes ago isn't.
        ->and($cards->check($cards->payload($membership, $now - 60), $now)['result'])->toBe('valid')
        ->and($cards->check($cards->payload($membership, $now - 300), $now)['result'])->toBe('expired')
        ->and($cards->check('HAVEN1:999:12345678', $now)['result'])->toBe('invalid')
        ->and($cards->check('https://example.com', $now)['result'])->toBe('invalid');

    $membership->update(['status' => MembershipStatus::SUSPENDED]);

    expect($cards->check($cards->payload($membership, $now + 30), $now + 30))
        ->result->toBe('inactive')
        ->member->name->toBe($membership->user->name);
});

it('stops old codes after a reset', function () {
    $cards = app(MemberCardService::class);
    $membership = activeMember();
    $old = $cards->payload($membership);
    $this->actingAs($membership->user);

    $this->postJson('/api/v1/user/member-card/reset')->assertOk();

    expect($cards->check($old)['result'])->toBe('expired')
        ->and($cards->check($cards->payload($membership->fresh()))['result'])->toBe('valid');
});

it('lets only card checkers check cards over the API', function () {
    $cards = app(MemberCardService::class);
    $membership = activeMember();

    $this->actingAs(cardUser())
        ->postJson('/api/v1/member-card/check', ['code' => $cards->payload($membership)])
        ->assertForbidden();

    $this->actingAs(cardChecker())
        ->postJson('/api/v1/member-card/check', ['code' => $cards->payload($membership)])
        ->assertOk()
        ->assertJsonPath('data.result', 'valid')
        ->assertJsonPath('data.member.name', $membership->user->name)
        ->assertJsonMissingPath('data.member.birth_date');
});

it('tells the app who may scan cards', function () {
    $this->actingAs(cardUser())->getJson('/api/v1/user')->assertJsonPath('data.can_check_member_cards', false);
    $this->actingAs(cardChecker())->getJson('/api/v1/user')->assertJsonPath('data.can_check_member_cards', true);
});

it('checks a card on the admin scanner page', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $membership = activeMember();
    $this->actingAs(cardChecker());

    Livewire::test(CheckMemberCard::class)
        ->set('code', app(MemberCardService::class)->payload($membership))
        ->call('check')
        ->assertSet('result.result', 'valid')
        ->assertSet('code', '')
        ->assertSee('Valid member')
        ->assertSee($membership->user->name);
});

describe('Google Wallet', function () {
    beforeEach(function () {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing/google-wallet.json');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode(['client_email' => 'wallet@haven.iam.gserviceaccount.com', 'private_key' => $pem]));
        $this->publicKey = openssl_pkey_get_details($key)['key'];

        config([
            'wallet.google.issuer_id' => '3388000000012345678',
            'wallet.google.service_account' => $path,
            'wallet.google.origins' => ['https://havencommunity.nl'],
        ]);
    });

    it('builds a pass with a rotating barcode from the card secret', function () {
        $membership = activeMember();
        $object = app(GoogleWalletService::class)->genericObject($membership);

        expect($object)
            ->id->toBe("3388000000012345678.haven-member-{$membership->id}")
            ->state->toBe('ACTIVE')
            ->and($object['rotatingBarcode']['valuePattern'])->toBe("HAVEN1:{$membership->member_number}:{totp_value_0}")
            ->and($object['rotatingBarcode']['totpDetails']['parameters'][0]['key'])
            ->toBe(bin2hex(app(MemberCardService::class)->secretFor($membership)));
    });

    it('writes the pass to Google and links to it without the secret', function () {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'token']),
            'walletobjects.googleapis.com/*/genericClass' => Http::response([], 409),
            'walletobjects.googleapis.com/*' => Http::response([]),
        ]);
        $membership = activeMember();
        $this->actingAs($membership->user);

        $url = $this->postJson('/api/v1/user/member-card/google-wallet')->assertOk()->json('data.url');

        [$header, $claims, $signature] = explode('.', Str::after($url, 'https://pay.google.com/gp/v/save/'));
        $decode = fn ($part) => base64_decode(strtr($part, '-_', '+/'));
        $payload = json_decode($decode($claims), true);

        expect(openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256))->toBe(1)
            ->and($payload['payload']['genericObjects'][0])->toBe(['id' => "3388000000012345678.haven-member-{$membership->id}", 'classId' => '3388000000012345678.haven-member'])
            ->and($decode($claims))->not->toContain('totp')
            ->and($membership->fresh()->google_wallet_issued_at)->not->toBeNull();

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), 'genericClass/'));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/genericObject'));
    });

    it('expires an issued pass when the membership ends', function () {
        Queue::fake();
        $membership = activeMember();
        $membership->forceFill(['google_wallet_issued_at' => now()])->save();

        $membership->update(['status' => MembershipStatus::ENDED]);
        Queue::assertPushed(SyncGoogleWalletPass::class);

        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'token']), '*' => Http::response([])]);
        app(GoogleWalletService::class)->sync($membership->fresh());

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['state'] === 'EXPIRED');
    });

    it('leaves members who never added the pass alone', function () {
        Queue::fake();
        activeMember()->update(['status' => MembershipStatus::ENDED]);

        Queue::assertNotPushed(SyncGoogleWalletPass::class);
    });
});
