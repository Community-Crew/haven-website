<?php

use App\Enums\MembershipStatus;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\DiscordService;
use App\Services\ResidentOffboardingService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

const DISCORD_GUILD = '900';
const DISCORD_RESIDENT_ROLE = '901';
const DISCORD_MEMBER_ROLE = '902';
const DISCORD_OTHER_ROLE = '999';

beforeEach(function () {
    Mail::fake();
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);

    config([
        'services.frontend_url' => 'https://app.example',
        'services.discord.client_id' => 'client',
        'services.discord.client_secret' => 'secret',
        'services.discord.bot_token' => 'bot-token',
        'services.discord.guild_id' => DISCORD_GUILD,
        'services.discord.resident_role_id' => DISCORD_RESIDENT_ROLE,
        'services.discord.member_role_id' => DISCORD_MEMBER_ROLE,
    ]);

    MemberType::create(['name' => 'Gewoon lid', 'has_voting_rights' => true]);
});

function discordUser(array $attributes = []): User
{
    $id = Str::random(8);

    return User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now(), ...$attributes]);
}

function makeDiscordMember(User $user): void
{
    Membership::create([
        'user_id' => $user->id,
        'member_type_id' => MemberType::where('name', 'Gewoon lid')->value('id'),
        'status' => MembershipStatus::ACTIVE,
        'has_voting_rights' => true,
        'joined_at' => '2026-09-01',
    ]);
}

/**
 * Fakes Discord: the OAuth exchange, /users/@me as account 555, and a
 * server member with the given roles (null: not in the server).
 *
 * @param  list<string>|null  $memberRoles
 */
function fakeDiscord(?array $memberRoles = null, int $joinStatus = 201): void
{
    $member = 'discord.com/api/v10/guilds/'.DISCORD_GUILD.'/members/555';

    Http::fake([
        'discord.com/api/v10/oauth2/token/revoke' => Http::response([], 200),
        'discord.com/api/v10/oauth2/token' => Http::response(['access_token' => 'user-token']),
        'discord.com/api/v10/users/@me' => Http::response(['id' => '555', 'username' => 'janklaas']),
        $member.'/roles/*' => Http::response(null, 204),
        $member => fn (Request $request) => match ($request->method()) {
            'PUT' => Http::response($joinStatus === 201 ? ['roles' => []] : null, $joinStatus),
            default => $memberRoles === null
                ? Http::response(['code' => 10007, 'message' => 'Unknown Member'], 404)
                : Http::response(['roles' => $memberRoles]),
        },
    ]);
}

function startDiscordLink(): string
{
    $url = test()->postJson('/api/v1/user/discord')->assertOk()->json('data.url');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    return $query['state'];
}

it('gives residents an authorization url with the right scopes', function () {
    $this->actingAs(discordUser());

    $url = $this->postJson('/api/v1/user/discord')->assertOk()->json('data.url');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://discord.com/oauth2/authorize?')
        ->and($query['scope'])->toBe('identify guilds.join')
        ->and($query['redirect_uri'])->toBe(route('api.discord.callback'))
        ->and($query['state'])->toHaveLength(40);
});

it('is unavailable while Discord is not set up', function () {
    config(['services.discord.bot_token' => null]);
    $this->actingAs(discordUser());

    $this->postJson('/api/v1/user/discord')->assertStatus(503)->assertJsonPath('errors', 'DISCORD_UNAVAILABLE');
});

it('refuses former residents who are not members', function () {
    $this->actingAs(discordUser(['moved_out_at' => now()]));

    $this->postJson('/api/v1/user/discord')->assertForbidden()->assertJsonPath('errors', 'DISCORD_NOT_ELIGIBLE');
});

it('lets a member who moved out in with only the member role', function () {
    $user = discordUser(['moved_out_at' => now()]);
    makeDiscordMember($user);

    expect(app(DiscordService::class)->desiredRoles($user))->toBe([DISCORD_MEMBER_ROLE]);
});

it('links the account and adds a resident member to the server with both roles', function () {
    fakeDiscord();
    $user = discordUser();
    makeDiscordMember($user);
    $this->actingAs($user);
    $state = startDiscordLink();

    $this->get('/api/discord/callback?code=abc&state='.$state)
        ->assertRedirect('https://app.example/dashboard/profile?discord=linked');

    expect($user->fresh())
        ->discord_id->toBe('555')
        ->discord_username->toBe('janklaas')
        ->discord_linked_at->not->toBeNull();

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->url() === DiscordService::API.'/guilds/'.DISCORD_GUILD.'/members/555'
        && $request->header('Authorization') === ['Bot bot-token']
        && $request['access_token'] === 'user-token'
        && $request['roles'] === [DISCORD_RESIDENT_ROLE, DISCORD_MEMBER_ROLE]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth2/token/revoke'));

    $this->actingAs($user->fresh())->getJson('/api/v1/user')
        ->assertJsonPath('data.discord.linked', true)
        ->assertJsonPath('data.discord.username', 'janklaas');
});

it('gives the roles itself when they were already in the server', function () {
    fakeDiscord(memberRoles: [DISCORD_OTHER_ROLE], joinStatus: 204);
    $this->actingAs(discordUser());
    $state = startDiscordLink();

    $this->get('/api/discord/callback?code=abc&state='.$state)
        ->assertRedirect('https://app.example/dashboard/profile?discord=linked');

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/members/555/roles/'.DISCORD_RESIDENT_ROLE));
});

it('sends the native app back into the app', function () {
    fakeDiscord();
    $this->actingAs(discordUser());
    $url = $this->postJson('/api/v1/user/discord', ['app' => true])->assertOk()->json('data.url');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    $this->get('/api/discord/callback?code=abc&state='.$query['state'])
        ->assertRedirect('havenportal://discord?discord=linked');
});

it('uses a state only once', function () {
    fakeDiscord();
    $this->actingAs(discordUser());
    $state = startDiscordLink();

    $this->get('/api/discord/callback?code=abc&state='.$state)->assertRedirect('https://app.example/dashboard/profile?discord=linked');
    $this->get('/api/discord/callback?code=abc&state='.$state)->assertRedirect('https://app.example/dashboard/profile?discord=expired');
    $this->get('/api/discord/callback?code=abc&state=made-up')->assertRedirect('https://app.example/dashboard/profile?discord=expired');
});

it('reports a cancelled authorization', function () {
    fakeDiscord();
    $this->actingAs($user = discordUser());
    $state = startDiscordLink();

    $this->get('/api/discord/callback?error=access_denied&state='.$state)
        ->assertRedirect('https://app.example/dashboard/profile?discord=denied');

    expect($user->fresh()->discord_id)->toBeNull();
});

it('refuses a Discord account already linked to someone else', function () {
    fakeDiscord();
    discordUser(['discord_id' => '555']);
    $this->actingAs($user = discordUser());
    $state = startDiscordLink();

    $this->get('/api/discord/callback?code=abc&state='.$state)
        ->assertRedirect('https://app.example/dashboard/profile?discord=taken');

    expect($user->fresh()->discord_id)->toBeNull();
    Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
});

it('takes the resident role after moving out but leaves other roles alone', function () {
    fakeDiscord(memberRoles: [DISCORD_RESIDENT_ROLE, DISCORD_OTHER_ROLE]);
    discordUser(['discord_id' => '555', 'moved_out_at' => now()]);

    $this->artisan('app:sync-discord-roles')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/members/555/roles/'.DISCORD_RESIDENT_ROLE));
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/roles/'.DISCORD_OTHER_ROLE));
});

it('gives a missing role back and leaves correct ones alone', function () {
    fakeDiscord(memberRoles: [DISCORD_RESIDENT_ROLE]);
    $user = discordUser(['discord_id' => '555']);
    makeDiscordMember($user);

    expect(app(DiscordService::class)->syncRoles($user))->toBe(['added' => [DISCORD_MEMBER_ROLE], 'removed' => []]);
});

it('skips someone who left the server', function () {
    fakeDiscord(memberRoles: null);
    $user = discordUser(['discord_id' => '555']);

    expect(app(DiscordService::class)->syncRoles($user))->toBe(['added' => [], 'removed' => []]);
});

it('does nothing in the sync while Discord is not set up', function () {
    Http::fake();
    config(['services.discord.bot_token' => null]);
    discordUser(['discord_id' => '555', 'moved_out_at' => now()]);

    $this->artisan('app:sync-discord-roles')->assertSuccessful();

    Http::assertNothingSent();
});

it('unlinks and takes the roles away', function () {
    fakeDiscord(memberRoles: [DISCORD_RESIDENT_ROLE]);
    $this->actingAs($user = discordUser(['discord_id' => '555', 'discord_username' => 'janklaas']));

    $this->deleteJson('/api/v1/user/discord')->assertOk()->assertJsonPath('data.discord.linked', false);

    expect($user->fresh()->discord_id)->toBeNull();
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/members/555/roles/'.DISCORD_RESIDENT_ROLE));
});

it('forgets the Discord account when anonymizing', function () {
    Http::fake([
        '*/protocol/openid-connect/token' => Http::response(['access_token' => 'fake-admin-token']),
        '*' => Http::response(null, 204),
    ]);
    $user = discordUser(['discord_id' => '555', 'discord_username' => 'janklaas', 'moved_out_at' => now()->subDays(40)]);

    app(ResidentOffboardingService::class)->anonymize($user);

    expect($user->fresh())->discord_id->toBeNull()->discord_username->toBeNull();
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/members/555/roles/'.DISCORD_RESIDENT_ROLE));
});
