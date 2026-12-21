<?php

use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\User;

// ValidateKeycloakToken hits a real Keycloak JWKS endpoint, so it's excluded
// and actingAs() stands in for it - same as ReservationCheckTest.
beforeEach(function () {
    $this->withoutMiddleware([ValidateKeycloakToken::class]);

    $this->user = User::factory()->create([
        'email' => 'settings@example.com',
        'keycloak_id' => 'kc-settings',
    ]);

    $this->actingAs($this->user);
});

it('returns the defaults for a new user', function () {
    $this->getJson('/api/v1/user/settings')
        ->assertOk()
        ->assertExactJson(['data' => ['locale' => 'nl', 'theme' => 'system', 'preferences' => ['agenda_design' => 'new']]]);
});

it('updates only the settings that are sent', function () {
    $this->patchJson('/api/v1/user/settings', ['theme' => 'dark'])
        ->assertOk()
        ->assertExactJson(['data' => ['locale' => 'nl', 'theme' => 'dark', 'preferences' => ['agenda_design' => 'new']]]);

    $this->patchJson('/api/v1/user/settings', ['locale' => 'en'])
        ->assertOk()
        ->assertExactJson(['data' => ['locale' => 'en', 'theme' => 'dark', 'preferences' => ['agenda_design' => 'new']]]);

    expect($this->user->fresh())
        ->locale->toBe('en')
        ->theme->toBe('dark');
});

it('uses the chosen locale for mail', function () {
    $this->patchJson('/api/v1/user/settings', ['locale' => 'en'])->assertOk();

    expect($this->user->fresh()->preferredLocale())->toBe('en');
});

it('rejects unsupported values', function (array $payload, string $field) {
    $this->patchJson('/api/v1/user/settings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($this->user->fresh())
        ->locale->toBe('nl')
        ->theme->toBe('system');
})->with([
    'unknown locale' => [['locale' => 'de'], 'locale'],
    'unknown theme' => [['theme' => 'blue'], 'theme'],
    'non-string theme' => [['theme' => ['dark']], 'theme'],
    'unknown agenda design' => [['preferences' => ['agenda_design' => 'fancy']], 'preferences.agenda_design'],
    'unknown preference' => [['preferences' => ['nonsense' => true]], 'preferences'],
    'preferences not an object' => [['preferences' => 'new'], 'preferences'],
]);

it('saves a preference without touching the others', function () {
    $this->user->update(['preferences' => ['agenda_design' => 'new', 'retired_option' => 'x']]);

    $this->patchJson('/api/v1/user/settings', ['preferences' => ['agenda_design' => 'classic']])
        ->assertOk()
        ->assertJsonPath('data.preferences', ['agenda_design' => 'classic'])
        ->assertJsonPath('data.theme', 'system');

    // Options that no longer exist are dropped on the next save.
    expect($this->user->fresh()->preferences)->toBe(['agenda_design' => 'classic']);

    $this->patchJson('/api/v1/user/settings', ['theme' => 'dark'])
        ->assertJsonPath('data.preferences.agenda_design', 'classic');
});

it('keeps the classic agenda for whoever chose it', function () {
    $this->user->update(['preferences' => ['agenda_design' => 'classic']]);

    $this->getJson('/api/v1/user/settings')
        ->assertJsonPath('data.preferences.agenda_design', 'classic');
});

it('falls back to the default for a stored value that is no longer valid', function () {
    $this->user->update(['preferences' => ['agenda_design' => 'retired']]);

    $this->getJson('/api/v1/user/settings')
        ->assertJsonPath('data.preferences.agenda_design', 'new');
});

it('ignores fields that are not settings', function () {
    $this->patchJson('/api/v1/user/settings', ['theme' => 'light', 'email' => 'hijack@example.com', 'activated_at' => now()])
        ->assertOk();

    expect($this->user->fresh())
        ->theme->toBe('light')
        ->email->toBe('settings@example.com')
        ->activated_at->toBeNull();
});

it('works before the user is activated or has accepted the privacy policy', function () {
    expect($this->user->activated_at)->toBeNull()
        ->and($this->user->privacy_policy_accepted_at)->toBeNull();

    $this->patchJson('/api/v1/user/settings', ['locale' => 'en'])->assertOk();
});

it('includes the settings in the user profile', function () {
    $this->user->update(['theme' => 'dark']);

    $this->getJson('/api/v1/user')
        ->assertOk()
        ->assertJsonPath('data.settings', ['locale' => 'nl', 'theme' => 'dark', 'preferences' => ['agenda_design' => 'new']]);
});
