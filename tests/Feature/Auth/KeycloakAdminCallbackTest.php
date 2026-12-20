<?php

use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

beforeEach(function () {
    $driver = Mockery::mock();
    $driver->shouldReceive('user')->andThrow(new InvalidStateException);
    Socialite::shouldReceive('driver')->with('keycloak')->andReturn($driver);
});

it('starts the Keycloak login over when the callback fails', function () {
    $this->get(route('filament.admin.oauth.keycloak.callback'))
        ->assertRedirect(route('filament.admin.oauth.keycloak.redirect'));
});

it('stops with a 401 instead of looping when it fails again', function () {
    $this->get(route('filament.admin.oauth.keycloak.callback'))->assertRedirect();

    $this->get(route('filament.admin.oauth.keycloak.callback'))->assertUnauthorized();

    // And the next attempt starts fresh.
    $this->get(route('filament.admin.oauth.keycloak.callback'))
        ->assertRedirect(route('filament.admin.oauth.keycloak.redirect'));
});
