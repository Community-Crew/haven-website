<?php

use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function keycloakLogin(array $amr = [], array $userinfo = []): void
{
    $payload = rtrim(strtr(base64_encode(json_encode(['sub' => 'kc-1', 'amr' => $amr])), '+/', '-_'), '=');

    $user = (new SocialiteUser)
        ->setRaw(['groups' => [], ...$userinfo])
        ->map(['id' => 'kc-1', 'name' => 'Test Admin', 'email' => 'admin@example.test'])
        ->setToken("header.{$payload}.signature");

    $driver = Mockery::mock();
    $driver->shouldReceive('user')->andReturn($user);
    Socialite::shouldReceive('driver')->with('keycloak')->andReturn($driver);
}

beforeEach(fn () => config(['services.keycloak.require_2fa' => true, 'services.keycloak.second_factor_amr' => ['otp']]));

it('lets a login with a code in', function () {
    keycloakLogin(['pwd', 'otp']);

    $this->get(route('filament.admin.oauth.keycloak.callback'))->assertRedirect('/');

    $this->assertAuthenticated();
});

it('reads amr from userinfo too', function () {
    keycloakLogin([], ['amr' => ['pwd', 'otp']]);

    $this->get(route('filament.admin.oauth.keycloak.callback'))->assertRedirect('/');

    $this->assertAuthenticated();
});

it('sends a password-only login back to Keycloak once, then refuses it', function () {
    keycloakLogin(['pwd']);

    $this->get(route('filament.admin.oauth.keycloak.callback'))
        ->assertRedirect(route('filament.admin.oauth.keycloak.redirect'));
    $this->assertGuest();

    $this->get(route('filament.admin.oauth.keycloak.callback'))->assertForbidden();
    $this->assertGuest();
});

it('asks Keycloak for a fresh login on the retry', function () {
    $driver = Mockery::mock();
    $driver->shouldReceive('with')->once()->with(['prompt' => 'login'])->andReturnSelf();
    $driver->shouldReceive('redirect')->andReturn(redirect('https://auth.example.test'));
    Socialite::shouldReceive('driver')->with('keycloak')->andReturn($driver);

    $this->withSession(['keycloak_2fa_reauth' => true])
        ->get(route('filament.admin.oauth.keycloak.redirect'))
        ->assertRedirect('https://auth.example.test');
});

it('does not check anything while the switch is off', function () {
    config(['services.keycloak.require_2fa' => false]);
    keycloakLogin(['pwd']);

    $this->get(route('filament.admin.oauth.keycloak.callback'))->assertRedirect('/');

    $this->assertAuthenticated();
});
