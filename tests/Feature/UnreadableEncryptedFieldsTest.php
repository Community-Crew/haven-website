<?php

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
 * 2026-12-22: one user's encrypted field held something the app key
 * couldn't decrypt, and the admin's View user page crashed for them.
 */

function brokenUser(string $attribute = 'phone'): User
{
    $user = User::factory()->create(['email' => 'broken-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid(), 'activated_at' => now()]);
    DB::table('users')->where('id', $user->id)->update([$attribute => 'not-encrypted']);

    return $user->fresh();
}

it('reads an undecryptable field as null and reports it once', function () {
    Exceptions::fake();
    $user = brokenUser();

    expect($user->phone)->toBeNull()
        ->and($user->phone)->toBeNull()
        ->and($user->hasUnreadable('phone'))->toBeTrue()
        ->and($user->hasUnreadable('birth_date'))->toBeFalse();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(DecryptException::class);
});

it('tells readable fields apart from unreadable ones', function () {
    $user = User::factory()->create(['email' => 'fine-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid(), 'phone' => '+31612345678']);

    expect($user->fresh()->hasUnreadable('phone'))->toBeFalse()
        ->and($user->fresh()->phone)->toBe('+31612345678');
});

it('can overwrite an undecryptable field', function () {
    Exceptions::fake();
    $user = brokenUser();

    $user->update(['phone' => '+31612345678']);

    expect($user->fresh()->phone)->toBe('+31612345678')
        ->and($user->fresh()->hasUnreadable('phone'))->toBeFalse();
});

it('still shows the user in the admin, marking the field', function () {
    Exceptions::fake();
    $admin = User::factory()->create(['email' => 'admin-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
    foreach (['ViewAny:User', 'View:User'] as $permission) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $this->actingAs($admin);

    $user = brokenUser();

    Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->assertOk()
        ->assertSee('Unreadable');
});

it('still serves the profile in the app', function () {
    Exceptions::fake();
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);
    $user = brokenUser('birth_date');

    $this->actingAs($user)->getJson('/api/v1/user')
        ->assertOk()
        ->assertJsonPath('data.birth_date', null);
});
