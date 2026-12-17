<?php

use App\Filament\Resources\Users\Pages\PhoneNumbers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

function phoneAdmin(array $permissions = ['ViewAny:User', 'View:User', 'Update:User']): User
{
    $admin = User::factory()->create(['email' => 'phone-admin-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);

    foreach ($permissions as $permission) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }

    filament()->setCurrentPanel(filament()->getPanel('admin'));
    test()->actingAs($admin);

    return $admin;
}

function phoneResident(?string $phone, array $attributes = []): User
{
    return User::factory()->create([
        'email' => 'phone-res-'.uniqid().'@example.com',
        'keycloak_id' => 'kc-'.uniqid(),
        'phone' => $phone,
        ...$attributes,
    ]);
}

it('keeps a hash of the number in step with the number', function () {
    $user = phoneResident('+31612345678');

    expect($user->fresh()->phone_hash)->toBe(User::hashPhone('+31612345678'));

    $user->update(['phone' => '+31687654321']);
    expect($user->fresh()->phone_hash)->toBe(User::hashPhone('+31687654321'));

    $user->update(['phone' => null]);
    expect($user->fresh()->phone_hash)->toBeNull();
});

it('finds accounts that share a number', function () {
    $a = phoneResident('+31612345678');
    $b = phoneResident('+31612345678');
    $c = phoneResident('+31687654321');

    expect(User::query()->withSharedPhone()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

it('lists numbers with their status, filters shared ones and looks up by number', function () {
    phoneAdmin();
    $verified = phoneResident('+31612345678', ['phone_verified_at' => now()]);
    $shared = phoneResident('+31612345678');
    $missing = phoneResident(null);
    $other = phoneResident('+31687654321');

    Livewire::test(PhoneNumbers::class)
        ->assertCanSeeTableRecords([$verified, $shared, $missing, $other])
        ->filterTable('shared', true)
        ->assertCanSeeTableRecords([$verified, $shared])
        ->assertCanNotSeeTableRecords([$missing, $other])
        ->resetTableFilters()
        ->filterTable('status', 'missing')
        ->assertCanSeeTableRecords([$missing])
        ->assertCanNotSeeTableRecords([$verified, $other])
        ->resetTableFilters()
        ->searchTable('06 87654321')
        ->assertCanSeeTableRecords([$other])
        ->assertCanNotSeeTableRecords([$verified, $shared]);

    expect(PhoneNumbers::status($verified))->toBe('Verified')
        ->and(PhoneNumbers::status($missing))->toBe('No number')
        ->and(PhoneNumbers::status(phoneResident('+31611111111')))->toBe('Looks made up');
});

it('lets an admin verify, reset and remove a number, and logs it without the number', function () {
    phoneAdmin();
    $user = phoneResident('+31687654321');

    Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->callAction('markPhoneVerified');
    expect($user->fresh()->phone_verified_at)->not->toBeNull();

    Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->callAction('resetPhoneVerification');
    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and($user->fresh()->phone)->toBe('+31687654321');

    Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->callAction('removePhone');
    expect($user->fresh()->phone)->toBeNull()
        ->and($user->fresh()->phone_hash)->toBeNull();

    $log = Activity::query()->where('subject_type', User::class)->where('subject_id', $user->id)->pluck('description');
    expect($log)->toContain('Phone number verified by an admin', 'Phone verification reset by an admin', 'Phone number removed by an admin');

    $properties = Activity::query()->where('subject_id', $user->id)->get()->pluck('properties')->toJson();
    expect($properties)->not->toContain('687654321');
});

it('hides the phone actions from admins who may not edit users', function () {
    phoneAdmin(['ViewAny:User', 'View:User']);
    $user = phoneResident('+31687654321');

    Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->assertActionHidden('markPhoneVerified')
        ->assertActionHidden('removePhone');
});
