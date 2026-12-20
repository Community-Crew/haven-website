<?php

use App\Filament\Resources\Commissions\Pages\ViewCommission;
use App\Filament\Resources\Commissions\RelationManagers\BoardPositionAssignmentsRelationManager;
use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\Organisation;
use App\Models\User;
use App\Services\CommissionInviteService;
use App\Services\Keycloak\KeycloakAdminService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    filament()->setCurrentPanel(filament()->getPanel('admin'));

    // Shared by the board position observer (group provisioning), which
    // these tests don't care about.
    $this->keycloak = $this->mock(KeycloakAdminService::class)->shouldIgnoreMissing();

    $this->meteor = Organisation::create(['name' => 'Meteor', 'is_commission' => false]);
    $this->position = BoardPosition::create(['name' => 'Penningmeester', 'organisation_id' => $this->meteor->id, 'sort_order' => 0]);
});

function holdsPosition(User $user, BoardPosition $position): bool
{
    return BoardPositionAssignment::query()
        ->where('user_id', $user->id)
        ->where('board_position_id', $position->id)
        ->whereNull('ended_at')
        ->exists();
}

it('creates an account for someone new and emails them to set a password', function () {
    $this->keycloak->shouldReceive('findUserByEmail')->with('kim@example.com')->andReturnNull();
    $this->keycloak->shouldReceive('createUser')->once()->with('kim@example.com', 'Kim', 'Jansen')->andReturn('kc-kim');
    $this->keycloak->shouldReceive('sendActionsEmail')->once()->with('kc-kim', ['UPDATE_PASSWORD', 'VERIFY_EMAIL'], Mockery::type('string'));

    $result = app(CommissionInviteService::class)->invite($this->position, ' Kim@Example.com ', 'Kim', 'Jansen');

    $user = User::where('keycloak_id', 'kc-kim')->sole();
    expect($result['invited'])->toBeTrue()
        ->and($result['assigned'])->toBeTrue()
        ->and($user->name)->toBe('Kim Jansen')
        ->and($user->email)->toBe('kim@example.com')
        ->and($user->activated_at)->toBeNull()
        ->and(holdsPosition($user, $this->position))->toBeTrue();
});

it('gives a resident the position without a new account', function () {
    $resident = User::factory()->create(['email' => 'sanne@example.com', 'keycloak_id' => 'kc-sanne']);
    $this->keycloak->shouldNotReceive('createUser');
    $this->keycloak->shouldNotReceive('sendActionsEmail');

    $result = app(CommissionInviteService::class)->invite($this->position, 'SANNE@example.com', 'Sanne', 'de Vries');

    expect($result['user']->is($resident))->toBeTrue()
        ->and($result['invited'])->toBeFalse()
        ->and(holdsPosition($resident, $this->position))->toBeTrue();
});

it('links someone known to Keycloak but not yet to Haven', function () {
    $this->keycloak->shouldReceive('findUserByEmail')->andReturn(['id' => 'kc-known', 'email' => 'known@example.com']);
    $this->keycloak->shouldNotReceive('createUser');

    $result = app(CommissionInviteService::class)->invite($this->position, 'known@example.com', 'Known', 'Person');

    expect($result['invited'])->toBeFalse()
        ->and($result['user']->keycloak_id)->toBe('kc-known')
        ->and(holdsPosition($result['user'], $this->position))->toBeTrue();
});

it('does not assign the same position twice', function () {
    $resident = User::factory()->create(['email' => 'twice@example.com', 'keycloak_id' => 'kc-twice']);
    $service = app(CommissionInviteService::class);

    $service->invite($this->position, 'twice@example.com', 'T', 'Wice');
    $again = $service->invite($this->position, 'twice@example.com', 'T', 'Wice');

    expect($again['assigned'])->toBeFalse()
        ->and(BoardPositionAssignment::where('user_id', $resident->id)->count())->toBe(1);
});

it('invites from the commission page', function () {
    $id = Str::random(6);
    $admin = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}"]);
    foreach (['ViewAny:BoardPositionAssignment', 'Create:BoardPositionAssignment', 'View:Organisation'] as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->actingAs($admin);
    $this->keycloak->shouldReceive('findUserByEmail')->andReturnNull();
    $this->keycloak->shouldReceive('createUser')->andReturn('kc-lotte');

    Livewire::test(BoardPositionAssignmentsRelationManager::class, [
        'ownerRecord' => $this->meteor,
        'pageClass' => ViewCommission::class,
    ])
        ->assertTableActionVisible('invite')
        ->callTableAction('invite', data: [
            'email' => 'lotte@example.com',
            'first_name' => 'Lotte',
            'last_name' => 'Bakker',
            'board_position_id' => $this->position->id,
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Invitation sent to Lotte Bakker');

    expect(holdsPosition(User::where('keycloak_id', 'kc-lotte')->sole(), $this->position))->toBeTrue();
});
