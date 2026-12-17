<?php

use App\Filament\Resources\BoardPositionAssignments\Pages\CreateBoardPositionAssignment;
use App\Filament\Resources\BoardPositionAssignments\Pages\EditBoardPositionAssignment;
use App\Filament\Resources\Commissions\Pages\ViewCommission;
use App\Filament\Resources\Commissions\RelationManagers\BoardPositionAssignmentsRelationManager as CommissionAssignments;
use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\BoardPositionSignature;
use App\Models\Organisation;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
 * Global (general board) positions have their role picked by hand, and
 * usually share one: Chair, Secretary and Treasurer all grant the board
 * role. Holding or ending one of them must not decide the role on its own.
 */

beforeEach(function () {
    Http::fake([
        '*/protocol/openid-connect/token' => Http::response(['access_token' => 'fake-admin-token']),
        '*' => Http::response(),
    ]);

    $this->member = User::factory()->create(['email' => 'shared-role-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
    $this->boardRole = Role::create(['name' => 'board-'.uniqid(), 'keycloak_group_id' => 'kc-group-'.uniqid()]);
    $this->chair = BoardPosition::create(['name' => 'Voorzitter', 'shield_role_id' => $this->boardRole->id]);
    $this->secretary = BoardPosition::create(['name' => 'Secretaris', 'shield_role_id' => $this->boardRole->id]);
});

it('keeps a shared board role while another position still grants it', function () {
    $chair = BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->chair->id]);
    $secretary = BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->secretary->id]);

    $chair->update(['ended_at' => now()]);
    expect($this->member->fresh()->hasRole($this->boardRole))->toBeTrue();

    // No Keycloak group removal for a role they keep.
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');

    $secretary->update(['ended_at' => now()]);
    expect($this->member->fresh()->hasRole($this->boardRole))->toBeFalse();
});

it('keeps a shared board role when one of the positions is deleted outright', function () {
    $chair = BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->chair->id]);
    BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->secretary->id]);

    $chair->delete();

    expect($this->member->fresh()->hasRole($this->boardRole))->toBeTrue();
});

it('does not let an unsigned NDA on a position they do not hold block a shared role', function () {
    $permission = Permission::firstOrCreate(['name' => 'View:BoardMinutes-'.uniqid(), 'guard_name' => 'web']);
    $this->boardRole->givePermissionTo($permission);

    // The treasurer needs an NDA; the chair doesn't. Same board role.
    BoardPosition::create(['name' => 'Penningmeester', 'shield_role_id' => $this->boardRole->id, 'requires_nda' => true]);

    BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->chair->id]);

    expect($this->member->fresh()->can($permission->name))->toBeTrue();
});

it('still blocks a shared role when every position they hold needs an unsigned NDA', function () {
    $permission = Permission::firstOrCreate(['name' => 'View:BoardMinutes-'.uniqid(), 'guard_name' => 'web']);
    $this->boardRole->givePermissionTo($permission);
    $treasurer = BoardPosition::create(['name' => 'Penningmeester', 'shield_role_id' => $this->boardRole->id, 'requires_nda' => true]);

    BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $treasurer->id]);
    // Given by hand, so the role is there - the NDA gate is what's tested.
    $this->member->assignRole($this->boardRole);

    expect($this->member->fresh()->can($permission->name))->toBeFalse();

    BoardPositionSignature::create(['user_id' => $this->member->id, 'board_position_id' => $treasurer->id, 'signed_at' => now()]);

    expect($this->member->fresh()->can($permission->name))->toBeTrue();
});

it('keeps the shared role when an NDA on one position is unmarked but another still grants it', function () {
    $treasurer = BoardPosition::create(['name' => 'Penningmeester', 'shield_role_id' => $this->boardRole->id, 'requires_nda' => true]);
    $signature = BoardPositionSignature::create(['user_id' => $this->member->id, 'board_position_id' => $treasurer->id, 'signed_at' => now()]);

    BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $treasurer->id]);
    BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->chair->id]);

    $signature->update(['signed_at' => null]);

    expect($this->member->fresh()->hasRole($this->boardRole))->toBeTrue();
});

describe('the assignment screens', function () {
    beforeEach(function () {
        $admin = User::factory()->create(['email' => 'board-admin-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $ability) {
            $admin->givePermissionTo(Permission::firstOrCreate(['name' => "{$ability}:BoardPositionAssignment", 'guard_name' => 'web']));
        }
        filament()->setCurrentPanel(filament()->getPanel('admin'));
        $this->actingAs($admin);
    });

    it('does not offer ending an assignment that does not exist yet', function () {
        Livewire::test(CreateBoardPositionAssignment::class)
            ->assertDontSee('End Assignment')
            ->fillForm(['user_id' => $this->member->id, 'board_position_id' => $this->chair->id])
            ->call('create')
            ->assertHasNoFormErrors();

        expect($this->member->fresh()->hasRole($this->boardRole))->toBeTrue();
    });

    it('ends and reinstates an assignment from its edit screen', function () {
        $assignment = BoardPositionAssignment::create(['user_id' => $this->member->id, 'board_position_id' => $this->chair->id]);

        $page = Livewire::test(EditBoardPositionAssignment::class, ['record' => $assignment->getRouteKey()])
            ->callAction(TestAction::make('end_assignment')->schemaComponent('assignmentActions', schema: 'form'));

        expect($assignment->fresh()->ended_at)->not->toBeNull()
            ->and($this->member->fresh()->hasRole($this->boardRole))->toBeFalse();

        $page->callAction(TestAction::make('reinstate')->schemaComponent('assignmentActions', schema: 'form'));

        expect($assignment->fresh()->ended_at)->toBeNull()
            ->and($this->member->fresh()->hasRole($this->boardRole))->toBeTrue();
    });
});

describe('assigning per commission', function () {
    beforeEach(function () {
        $admin = User::factory()->create(['email' => 'commission-admin-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
        foreach (['ViewAny:BoardPositionAssignment', 'View:BoardPositionAssignment', 'Create:BoardPositionAssignment', 'Update:BoardPositionAssignment', 'ViewAny:Organisation', 'View:Organisation'] as $permission) {
            $admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        filament()->setCurrentPanel(filament()->getPanel('admin'));
        $this->actingAs($admin);

        // A new commission gets its own Voorzitter and Lid automatically;
        // give those a known role so the grant can be checked.
        $this->garden = Organisation::create(['name' => 'Tuincommissie', 'is_commission' => true]);
        $this->party = Organisation::create(['name' => 'Feestcommissie', 'is_commission' => true]);
        $this->gardenChair = $this->garden->boardPositions()->where('name', 'Voorzitter')->sole();
        $this->gardenChair->update(['shield_role_id' => Role::create(['name' => 'garden-chair-'.uniqid(), 'keycloak_group_id' => 'g-'.uniqid()])->id]);
        $this->partyChair = $this->party->boardPositions()->where('name', 'Voorzitter')->sole();
    });

    it('tells same-named positions apart and narrows them by commission', function () {
        Livewire::test(CreateBoardPositionAssignment::class)
            ->assertFormFieldExists('commission')
            ->assertFormFieldExists('board_position_id', fn (Select $field): bool => collect($field->getOptions())->values()->intersect([
                'Voorzitter · Tuincommissie', 'Voorzitter · Feestcommissie', 'Voorzitter · General board',
            ])->count() === 3)
            ->fillForm(['commission' => $this->garden->id])
            ->assertFormFieldExists('board_position_id', fn (Select $field): bool => ! in_array('Voorzitter · Feestcommissie', $field->getOptions(), true)
                && in_array('Voorzitter · Tuincommissie', $field->getOptions(), true))
            ->fillForm(['user_id' => $this->member->id, 'board_position_id' => $this->gardenChair->id])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(BoardPositionAssignment::query()->where('user_id', $this->member->id)->sole()->board_position_id)->toBe($this->gardenChair->id);
    });

    it('assigns, ends and reinstates from the commission page', function () {
        $manager = Livewire::test(CommissionAssignments::class, [
            'ownerRecord' => $this->garden,
            'pageClass' => ViewCommission::class,
        ]);

        $manager->callAction(TestAction::make('assign')->table(), [
            'user_id' => $this->member->id,
            'board_position_id' => $this->gardenChair->id,
        ])->assertHasNoFormErrors();

        $assignment = BoardPositionAssignment::query()->where('user_id', $this->member->id)->sole();
        expect($this->member->fresh()->hasRole($this->gardenChair->shieldRole))->toBeTrue();

        $manager->assertCanSeeTableRecords([$assignment])
            ->callAction(TestAction::make('end')->table($assignment));
        expect($assignment->fresh()->ended_at)->not->toBeNull();

        $manager->filterTable('active', false)
            ->callAction(TestAction::make('reinstate')->table($assignment));
        expect($assignment->fresh()->ended_at)->toBeNull();
    });

    it('only offers this commission\'s positions on its page', function () {
        Livewire::test(CommissionAssignments::class, [
            'ownerRecord' => $this->garden,
            'pageClass' => ViewCommission::class,
        ])->callAction(TestAction::make('assign')->table(), [
            'user_id' => $this->member->id,
            'board_position_id' => $this->partyChair->id,
        ])->assertHasFormErrors(['board_position_id']);

        expect(BoardPositionAssignment::query()->where('user_id', $this->member->id)->exists())->toBeFalse();
    });
});
