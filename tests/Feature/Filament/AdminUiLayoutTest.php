<?php

use App\Enums\ReservationStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Support\AdminUi;
use App\Filament\Widgets\Compact\KeyFigures;
use App\Filament\Widgets\Compact\NeedsAttention;
use App\Filament\Widgets\Compact\RecentActivity;
use App\Filament\Widgets\Compact\UpcomingBookings;
use App\Filament\Widgets\PendingActionsOverview;
use App\Models\GeneralMeeting;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function adminUiUser(array $permissions = [], bool $superAdmin = false): User
{
    $user = User::factory()->create([
        'name' => 'Femke Jansen',
        'email' => 'admin-ui-'.uniqid().'@example.com',
        'keycloak_id' => 'kc-'.uniqid(),
    ]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }

    if ($superAdmin) {
        $user->assignRole(Role::firstOrCreate(['name' => config('filament-shield.super_admin.name'), 'guard_name' => 'web']));
    }

    filament()->setCurrentPanel(filament()->getPanel('admin'));
    test()->actingAs($user);

    return $user;
}

function adminUiBase(): string
{
    return 'http://'.config('services.admin_domain');
}

it('defaults to the classic layout', function () {
    $user = adminUiUser(superAdmin: true);

    expect($user->fresh()->admin_ui)->toBe(AdminUi::CLASSIC)
        ->and(AdminUi::isCompact())->toBeFalse();

    $this->get(adminUiBase().'/')
        ->assertOk()
        ->assertDontSee('admin-compact.css', false)
        ->assertSee('Switch to compact layout');
});

it('toggles the layout from the user menu and back', function () {
    $user = adminUiUser(superAdmin: true);

    $this->from(adminUiBase().'/reservations')
        ->post(adminUiBase().'/ui-layout')
        ->assertRedirect(adminUiBase().'/reservations');

    expect($user->fresh()->admin_ui)->toBe(AdminUi::COMPACT);

    $this->post(adminUiBase().'/ui-layout');

    expect($user->fresh()->admin_ui)->toBe(AdminUi::CLASSIC);

    // A display preference, not something for the audit log.
    expect(Activity::query()->where('subject_type', User::class)->where('subject_id', $user->id)->where('event', 'updated')->exists())->toBeFalse();
});

it('only lets signed-in admins toggle', function () {
    auth()->logout();

    $this->post(adminUiBase().'/ui-layout')->assertRedirect();

    expect(User::query()->where('admin_ui', AdminUi::COMPACT)->exists())->toBeFalse();
});

it('renders the compact dashboard with its stylesheet and widgets', function () {
    // The Admin role gets every permission synced on deploy, not via a gate.
    $user = adminUiUser(['ViewAny:Reservation', 'ViewAny:AgendaItem', 'ViewAny:Activity'], superAdmin: true);
    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    $this->get(adminUiBase().'/')
        ->assertOk()
        ->assertSee('admin-compact.css', false)
        ->assertSee('Switch to classic layout')
        ->assertSee(', Femke')
        ->assertSee('Needs attention')
        ->assertSee('Coming up in the rooms')
        ->assertSee('Upcoming activities')
        ->assertSee('Recent activity')
        ->assertDontSee('Sent All Time');
});

it('keeps the classic dashboard widgets out of the compact one and vice versa', function () {
    $user = adminUiUser(superAdmin: true);

    expect((new Dashboard)->getWidgets())
        ->toContain(PendingActionsOverview::class)
        ->not->toContain(NeedsAttention::class);

    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    expect((new Dashboard)->getWidgets())->toBe(Dashboard::COMPACT_WIDGETS);
});

it('shows compact widgets only for what the admin may see', function () {
    $user = adminUiUser(['ViewAny:Reservation', 'View:Reservation']);
    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    expect(UpcomingBookings::canView())->toBeTrue()
        ->and(KeyFigures::canView())->toBeTrue()
        ->and(RecentActivity::canView())->toBeFalse();

    $room = Room::create(['name' => 'Keuken', 'slug' => 'keuken-admin-ui', 'description' => 'A room', 'location' => 'Ground floor', 'status' => 'available']);
    Reservation::create([
        'name' => 'Pending one', 'start_at' => now()->addDay(), 'end_at' => now()->addDay()->addHour(),
        'status' => ReservationStatus::PENDING, 'user_id' => $user->id, 'room_id' => $room->id,
    ]);

    $items = (new NeedsAttention)->getItems();

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->toBe('Reservations awaiting approval')
        ->and($items[0]['count'])->toBe(1);

    Livewire::test(UpcomingBookings::class)->assertSee('Pending one')->assertSee('Keuken');
});

it('never applies the compact layout outside the admin panel', function () {
    $user = adminUiUser(superAdmin: true);
    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    filament()->setCurrentPanel(filament()->getPanel('vestide'));

    expect(AdminUi::isCompact())->toBeFalse();
});

it('groups the compact sidebar into workspaces and keeps the classic menu otherwise', function () {
    $user = adminUiUser(['ViewAny:User', 'View:User', 'ViewAny:Reservation', 'View:Reservation']);

    $this->get(adminUiBase().'/users')
        ->assertOk()
        ->assertSee('Members &amp; users', false)
        ->assertDontSee('haven-workspace-tabs', false);

    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    $this->get(adminUiBase().'/users')
        ->assertOk()
        ->assertSee('haven-workspace-tabs', false)
        ->assertSee('Phone numbers')
        ->assertSeeInOrder(['People', 'Rooms'])
        // Nothing in them this admin may open.
        ->assertDontSee('NDA signatures')
        ->assertDontSee('Activity log');
});

it('marks the right workspace tab, with exact routes beating wildcards', function () {
    $user = adminUiUser(['ViewAny:Reservation', 'View:Reservation']);
    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    $this->get(adminUiBase().'/reservations')
        ->assertOk()
        ->assertSee('aria-current="page"', false)
        ->assertSeeInOrder(['haven-workspace-tab is-active', 'Agenda'], false);

    $this->get(adminUiBase().'/reservations/list')
        ->assertOk()
        ->assertSeeInOrder(['haven-workspace-tab is-active', 'Reservations'], false);
});

it('puts general meetings in the board workspace', function () {
    $meeting = GeneralMeeting::create(['title' => 'ALV december', 'starts_at' => now()]);
    // A second tab, or the bar isn't shown at all.
    $user = adminUiUser(['ViewAny:GeneralMeeting', 'View:GeneralMeeting', 'ViewAny:BoardPosition']);
    $user->forceFill(['admin_ui' => AdminUi::COMPACT])->save();

    $this->get(adminUiBase().'/general-meetings')
        ->assertOk()
        ->assertSeeInOrder(['Board', 'haven-workspace-tab is-active', 'ALV', 'Positions'], false);

    $this->get(adminUiBase()."/general-meetings/{$meeting->id}")
        ->assertOk()
        ->assertSeeInOrder(['haven-workspace-tab is-active', 'ALV'], false);
});

it('switches the admin language from the user menu and back', function () {
    $user = adminUiUser(superAdmin: true);

    $this->get(adminUiBase().'/')->assertOk()->assertSee('Naar Nederlands');

    $this->from(adminUiBase().'/reservations')
        ->post(adminUiBase().'/language')
        ->assertRedirect(adminUiBase().'/reservations');

    expect($user->fresh()->admin_locale)->toBe('nl');

    $this->actingAs($user->fresh())->get(adminUiBase().'/')->assertSee('Switch to English');
});
