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
use Illuminate\Support\Facades\DB;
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

it('gives an active member their pass with what the app needs for the code', function () {
    $membership = activeMember();
    $this->actingAs($membership->user);

    $card = $this->getJson('/api/v1/user/member-card')
        ->assertOk()
        ->assertJsonPath('data.kind', 'member')
        ->assertJsonPath('data.is_resident', true)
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

it('gives a resident who is not a member a resident pass', function () {
    $membership = Membership::create(['user_id' => cardUser()->id, 'status' => MembershipStatus::PENDING]);
    $this->actingAs($membership->user);

    $card = $this->getJson('/api/v1/user/member-card')
        ->assertOk()
        ->assertJsonPath('data.kind', 'resident')
        ->assertJsonPath('data.is_member', false)
        ->assertJsonPath('data.has_voting_rights', false)
        ->json('data');

    $scanned = app(MemberCardService::class)->check(str_replace('{totp}', Totp::code(hex2bin($card['code']['secret']), time(), 30, 8), $card['code']['pattern']));

    expect($scanned)->result->toBe('valid')
        ->and($scanned['member']['kind'])->toBe('resident');
    $this->getJson('/api/v1/user')->assertJsonPath('data.pass_kind', 'resident');
});

it('gives a member who moved out (beneficiary) a member pass that says so', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $membership = activeMember(cardUser(['activated_at' => null, 'moved_out_at' => now()]));
    $this->actingAs($membership->user);

    $this->getJson('/api/v1/user/member-card')
        ->assertOk()
        ->assertJsonPath('data.kind', 'member')
        ->assertJsonPath('data.is_resident', false);

    $this->actingAs(cardChecker());
    Livewire::test(CheckMemberCard::class)
        ->set('code', app(MemberCardService::class)->payload($membership->user))
        ->call('check')
        ->assertSee('LID')
        ->assertSee('Woont niet in Haven');
});

it('has no pass for someone who moved out and is not a member', function () {
    $this->actingAs(cardUser(['moved_out_at' => now()]));

    $this->getJson('/api/v1/user/member-card')->assertNotFound()->assertJsonPath('errors', 'NO_MEMBER_CARD');
    $this->getJson('/api/v1/user')->assertJsonPath('data.pass_kind', null);
});

it('has no pass before activation', function () {
    $user = cardUser(['activated_at' => null]);

    expect(app(MemberCardService::class)->kind($user))->toBeNull();
    $this->actingAs($user)->getJson('/api/v1/user')->assertJsonPath('data.pass_kind', null);
});

it('keeps the pass secret out of the audit log and serialization', function () {
    $membership = activeMember();
    app(MemberCardService::class)->secretFor($membership->user);
    $membership->user->update(['name' => 'Someone else']);

    expect($membership->user->fresh()->toArray())->not->toHaveKey('pass_secret');
    expect(Activity::where('subject_type', $membership->user->getMorphClass())->get()->pluck('properties')->toJson())
        ->not->toContain('pass_secret');
});

it('still scans codes from cards made before the pass', function () {
    $cards = app(MemberCardService::class);
    $membership = activeMember();
    $now = 1_800_000_000;
    $code = Totp::code($cards->secretFor($membership->user), $now, 30, 8);

    expect($cards->check("HAVEN1:{$membership->member_number}:{$code}", $now)['result'])->toBe('valid');
});

it('moves card secrets from memberships to their users', function () {
    $migration = require database_path('migrations/2026_12_16_100000_move_pass_to_users.php');
    $migration->down();
    $membership = activeMember();
    $secret = encrypt(base64_encode('12345678901234567890'), false);
    DB::table('memberships')->where('id', $membership->id)->update(['card_secret' => $secret]);

    $migration->up();

    expect(DB::table('users')->where('id', $membership->user_id)->value('pass_secret'))->toBe($secret)
        ->and(app(MemberCardService::class)->secretFor($membership->user->fresh()))->toBe('12345678901234567890');
});

it('checks codes: valid, expired, unknown, inactive, and repeated', function () {
    $cards = app(MemberCardService::class);
    $membership = activeMember();
    $user = $membership->user;
    $now = 1_800_000_000;

    expect($cards->check($cards->payload($user, $now), $now))
        ->result->toBe('valid')
        ->repeat->toBeFalse()
        ->and($cards->check($cards->payload($user, $now), $now)['repeat'])->toBeTrue()
        // A minute of clock drift is fine, a screenshot from five minutes ago isn't.
        ->and($cards->check($cards->payload($user, $now - 60), $now)['result'])->toBe('valid')
        ->and($cards->check($cards->payload($user, $now - 300), $now)['result'])->toBe('expired')
        ->and($cards->check('HAVEN1:999:12345678', $now)['result'])->toBe('invalid')
        ->and($cards->check('HAVEN2:99999:12345678', $now)['result'])->toBe('invalid')
        ->and($cards->check('https://example.com', $now)['result'])->toBe('invalid');

    // A suspended member who lives here is still a resident.
    $membership->update(['status' => MembershipStatus::SUSPENDED]);

    expect($cards->check($cards->payload($user, $now + 30), $now + 30))
        ->result->toBe('valid')
        ->member->kind->toBe('resident');

    $user->update(['moved_out_at' => now()]);

    expect($cards->check($cards->payload($user, $now + 60), $now + 60))
        ->result->toBe('inactive')
        ->member->name->toBe($user->name);
});

it('stops old codes after a reset', function () {
    $cards = app(MemberCardService::class);
    $user = activeMember()->user;
    $old = $cards->payload($user);
    $this->actingAs($user);

    $this->postJson('/api/v1/user/member-card/reset')->assertOk();

    expect($cards->check($old)['result'])->toBe('expired')
        ->and($cards->check($cards->payload($user->fresh()))['result'])->toBe('valid');
});

it('lets only card checkers check cards over the API', function () {
    $cards = app(MemberCardService::class);
    $membership = activeMember();

    $this->actingAs(cardUser())
        ->postJson('/api/v1/member-card/check', ['code' => $cards->payload($membership->user)])
        ->assertForbidden();

    $this->actingAs(cardChecker())
        ->postJson('/api/v1/member-card/check', ['code' => $cards->payload($membership->user)])
        ->assertOk()
        ->assertJsonPath('data.result', 'valid')
        ->assertJsonPath('data.member.name', $membership->user->name)
        ->assertJsonPath('data.member.kind', 'member')
        ->assertJsonMissingPath('data.member.birth_date');
});

it('tells the app who may scan cards', function () {
    $this->actingAs(cardUser())->getJson('/api/v1/user')->assertJsonPath('data.can_check_member_cards', false);
    $this->actingAs(cardChecker())->getJson('/api/v1/user')->assertJsonPath('data.can_check_member_cards', true);
});

it('shows LID or BEWONER on the admin scanner page', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $membership = activeMember();
    $resident = cardUser();
    $this->actingAs(cardChecker());

    Livewire::test(CheckMemberCard::class)
        ->set('code', app(MemberCardService::class)->payload($membership->user))
        ->call('check')
        ->assertSet('result.result', 'valid')
        ->assertSet('code', '')
        ->assertSee('LID')
        ->assertDontSee('Woont niet in Haven')
        ->assertSee($membership->user->name)
        ->set('code', app(MemberCardService::class)->payload($resident))
        ->call('check')
        ->assertSee('BEWONER')
        ->assertSee($resident->name);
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

    it('builds a pass with a rotating barcode from the pass secret', function () {
        $user = activeMember()->user;
        $object = app(GoogleWalletService::class)->genericObject($user);

        expect($object)
            ->id->toBe("3388000000012345678.haven-member-user-{$user->id}")
            ->state->toBe('ACTIVE')
            ->and($object['header']['defaultValue']['value'])->toBe('LID')
            ->and($object['hexBackgroundColor'])->toBe('#091d4b')
            ->and($object['rotatingBarcode']['valuePattern'])->toBe("HAVEN2:{$user->id}:{totp_value_0}")
            ->and($object['rotatingBarcode']['totpDetails']['parameters'][0]['key'])
            ->toBe(bin2hex(app(MemberCardService::class)->secretFor($user)));
    });

    it('makes a resident pass look different', function () {
        $object = app(GoogleWalletService::class)->genericObject(cardUser());

        expect($object['header']['defaultValue']['value'])->toBe('BEWONER')
            ->and($object['hexBackgroundColor'])->toBe('#ffbf38')
            ->and($object['rotatingBarcode']['alternateText'])->toBe('Bewoner');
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
            ->and($payload['payload']['genericObjects'][0])->toBe(['id' => "3388000000012345678.haven-member-user-{$membership->user_id}", 'classId' => '3388000000012345678.haven-member'])
            ->and($decode($claims))->not->toContain('totp')
            ->and($membership->user->fresh()->google_wallet_issued_at)->not->toBeNull();

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), 'genericClass/'));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/genericObject'));
    });

    it('turns LID into BEWONER when the membership of a resident ends', function () {
        Queue::fake();
        $membership = activeMember();
        $membership->user->forceFill(['google_wallet_issued_at' => now()])->saveQuietly();

        $membership->update(['status' => MembershipStatus::ENDED]);
        Queue::assertPushed(SyncGoogleWalletPass::class);

        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'token']), '*' => Http::response([])]);
        app(GoogleWalletService::class)->sync($membership->user->fresh());

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['state'] === 'ACTIVE' && $request['header']['defaultValue']['value'] === 'BEWONER');
    });

    it('expires an issued pass when a resident moves out', function () {
        Queue::fake();
        $user = cardUser(['google_wallet_issued_at' => now()]);

        $user->update(['moved_out_at' => now()]);
        Queue::assertPushed(SyncGoogleWalletPass::class);

        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'token']), '*' => Http::response([])]);
        app(GoogleWalletService::class)->sync($user->fresh());

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['state'] === 'EXPIRED');
    });

    it('leaves members who never added the pass alone', function () {
        Queue::fake();
        activeMember()->update(['status' => MembershipStatus::ENDED]);

        Queue::assertNotPushed(SyncGoogleWalletPass::class);
    });
});
