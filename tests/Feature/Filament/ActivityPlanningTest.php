<?php

use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Resources\AgendaItems\Pages\ActivityCalendar;
use App\Filament\Resources\AgendaItems\Pages\CreateAgendaItem;
use App\Filament\Resources\AgendaItems\Pages\EditAgendaItem;
use App\Filament\Resources\AgendaItems\Pages\ListAgendaItems;
use App\Models\Agenda;
use App\Models\AgendaItem;
use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    // Wednesday 4 November 2026: the week runs Mon 2 - Sun 8 November.
    Carbon::setTestNow(Carbon::parse('2026-11-04 15:00'));
    // Board positions provision Keycloak groups.
    Http::fake();
    filament()->setCurrentPanel(filament()->getPanel('admin'));

    $this->meteor = Organisation::create(['name' => 'Meteor', 'is_commission' => false]);
    $this->haven = Organisation::create(['name' => 'Activiteitencommissie', 'is_commission' => true]);
    // Café Meteor's own agenda; Activiteiten is Haven's.
    $this->cafe = Agenda::create(['name' => 'Café', 'description' => 'Café Meteor', 'organisation_id' => $this->meteor->id]);
    $this->activities = Agenda::create(['name' => 'Activiteiten', 'description' => 'Activiteiten']);
});

afterEach(fn () => Carbon::setTestNow());

function planner(array $permissions, bool $all = false): User
{
    $id = Str::random(8);
    $user = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}"]);

    foreach ([...$permissions, ...($all ? [AgendaItem::MANAGE_ALL_PERMISSION] : [])] as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

/**
 * Someone on café Meteor's board: may plan, but only Meteor's activities.
 */
function meteorBoardMember(): User
{
    $user = planner(['ViewAny:AgendaItem', 'View:AgendaItem', 'Create:AgendaItem', 'Update:AgendaItem', 'Delete:AgendaItem']);
    $position = BoardPosition::create(['name' => 'Voorzitter', 'organisation_id' => test()->meteor->id, 'sort_order' => 0]);
    BoardPositionAssignment::create(['user_id' => $user->id, 'board_position_id' => $position->id]);

    return $user;
}

function plannedActivity(Organisation $organisation, string $start, array $attributes = []): AgendaItem
{
    $id = Str::random(6);
    $organiser = User::factory()->create(['email' => "org-{$id}@example.com", 'keycloak_id' => "kc-org-{$id}"]);

    return AgendaItem::create([
        'title' => 'Activity '.$id,
        'description' => '<p>Something</p>',
        'start_date' => $start,
        'end_date' => Carbon::parse($start)->addHours(3)->format('Y-m-d H:i:s'),
        'user_id' => $organiser->id,
        'organisation_id' => $organisation->id,
        'agenda_id' => test()->activities->id,
        ...$attributes,
    ]);
}

/**
 * @return list<int>
 */
function calendarItemIds(array $week): array
{
    return collect($week['columns'])->flatMap(fn ($column) => collect($column['blocks'])->pluck('item.id'))->unique()->values()->all();
}

it('keeps an external committee to its own activities', function () {
    $ours = plannedActivity($this->meteor, '2026-11-05 20:00');
    $theirs = plannedActivity($this->haven, '2026-11-06 20:00');
    $this->actingAs(meteorBoardMember());

    $calendar = Livewire::test(ActivityCalendar::class)->assertSuccessful();
    expect(calendarItemIds($calendar->instance()->getWeek()))->toBe([$ours->id]);

    Livewire::test(ListAgendaItems::class)
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$theirs]);

    $this->get(AgendaItemResource::getUrl('edit', ['record' => $ours]))->assertSuccessful();
    $this->get(AgendaItemResource::getUrl('edit', ['record' => $theirs]))->assertNotFound();
});

it('shows a full planner everything', function () {
    $meteor = plannedActivity($this->meteor, '2026-11-05 20:00');
    $haven = plannedActivity($this->haven, '2026-11-06 20:00');
    $this->actingAs(planner(['ViewAny:AgendaItem', 'View:AgendaItem', 'Update:AgendaItem'], all: true));

    expect(calendarItemIds(Livewire::test(ActivityCalendar::class)->instance()->getWeek()))
        ->toEqualCanonicalizing([$meteor->id, $haven->id]);
    $this->get(AgendaItemResource::getUrl('edit', ['record' => $haven]))->assertSuccessful();
});

it('needs only a title and times, filling in the rest', function () {
    // Meteor's own agenda, even though its last activity went elsewhere.
    plannedActivity($this->meteor, '2026-10-01 20:00');
    $member = meteorBoardMember();
    $this->actingAs($member);

    Livewire::withQueryParams(['start' => '2026-11-06 20:30'])
        ->test(CreateAgendaItem::class)
        ->assertSet('data.start_date', '2026-11-06 20:30:00')
        ->assertSet('data.end_date', '2026-11-06 22:30:00')
        ->assertSet('data.organisation_id', $this->meteor->id)
        ->assertSet('data.agenda_id', $this->cafe->id)
        ->assertSet('data.user_id', $member->id)
        ->set('data.title', 'Open mic')
        ->call('create')
        ->assertHasNoFormErrors();

    $item = AgendaItem::where('title', 'Open mic')->sole();
    expect($item->organisation_id)->toBe($this->meteor->id)
        ->and(strip_tags($item->description))->toBe('')
        ->and($item->short_description)->toBe('Open mic')
        ->and($item->series_id)->toBeNull();
});

it('does not let an external committee plan for another organisation', function () {
    $this->actingAs(meteorBoardMember());

    Livewire::test(CreateAgendaItem::class)
        ->set('data.title', 'Sneaky')
        ->set('data.start_date', '2026-11-06 20:00:00')
        ->set('data.end_date', '2026-11-06 22:00:00')
        ->set('data.organisation_id', $this->haven->id)
        ->call('create')
        ->assertHasFormErrors(['organisation_id']);

    expect(AgendaItem::where('title', 'Sneaky')->exists())->toBeFalse();
});

it('creates a weekly series', function () {
    $this->actingAs(meteorBoardMember());

    Livewire::test(CreateAgendaItem::class)
        ->set('data.title', 'Café night')
        ->set('data.start_date', '2026-11-06 20:00:00')
        ->set('data.end_date', '2026-11-06 23:30:00')
        ->set('data.agenda_id', $this->cafe->id)
        ->set('data.repeat', true)
        ->set('data.repeat_every', 1)
        ->set('data.repeat_until', '2026-11-27')
        ->call('create')
        ->assertHasNoFormErrors();

    $series = AgendaItem::where('title', 'Café night')->orderBy('start_date')->get();

    expect($series->pluck('start_date')->all())->toBe(['2026-11-06 20:00:00', '2026-11-13 20:00:00', '2026-11-20 20:00:00', '2026-11-27 20:00:00'])
        ->and($series->pluck('end_date')->last())->toBe('2026-11-27 23:30:00')
        ->and($series->pluck('series_id')->unique())->toHaveCount(1)
        ->and($series->first()->series_id)->not->toBeNull()
        ->and($series->pluck('slug')->unique())->toHaveCount(4);
});

it('carries a change over to the following dates when asked', function () {
    $seriesId = (string) Str::uuid();
    $series = collect(['2026-11-06', '2026-11-13', '2026-11-20'])
        ->map(fn ($day) => plannedActivity($this->meteor, "{$day} 20:00", ['title' => 'Café night', 'series_id' => $seriesId]));
    $this->actingAs(meteorBoardMember());

    Livewire::test(EditAgendaItem::class, ['record' => $series[1]->slug])
        ->set('data.title', 'Quiz night')
        ->set('data.start_date', '2026-11-13 19:30:00')
        ->set('data.end_date', '2026-11-13 23:00:00')
        ->set('data.apply_to', 'following')
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $series->map->fresh();
    expect($fresh[0]->title)->toBe('Café night')
        ->and($fresh[0]->start_date)->toBe('2026-11-06 20:00:00')
        ->and($fresh[1]->title)->toBe('Quiz night')
        ->and($fresh[2]->title)->toBe('Quiz night')
        ->and($fresh[2]->start_date)->toBe('2026-11-20 19:30:00')
        ->and($fresh[2]->end_date)->toBe('2026-11-20 23:00:00');
});

it('changes only one date by default', function () {
    $seriesId = (string) Str::uuid();
    $series = collect(['2026-11-06', '2026-11-13'])
        ->map(fn ($day) => plannedActivity($this->meteor, "{$day} 20:00", ['title' => 'Café night', 'series_id' => $seriesId]));
    $this->actingAs(meteorBoardMember());

    Livewire::test(EditAgendaItem::class, ['record' => $series[0]->slug])
        ->set('data.title', 'Christmas café')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($series[1]->fresh()->title)->toBe('Café night');
});

it('deletes a date and the ones after it', function () {
    $seriesId = (string) Str::uuid();
    $series = collect(['2026-11-06', '2026-11-13', '2026-11-20'])
        ->map(fn ($day) => plannedActivity($this->meteor, "{$day} 20:00", ['series_id' => $seriesId]));
    $this->actingAs(meteorBoardMember());

    Livewire::test(EditAgendaItem::class, ['record' => $series[1]->slug])
        ->callAction('deleteFollowing');

    expect($series[0]->fresh()->trashed())->toBeFalse()
        ->and($series[1]->fresh()->trashed())->toBeTrue()
        ->and($series[2]->fresh()->trashed())->toBeTrue();
});

it('duplicates an activity to another date without its sign-ups', function () {
    $item = plannedActivity($this->meteor, '2026-11-06 20:00', ['registration_enabled' => true, 'capacity' => 30]);
    $item->registrations()->create(['user_id' => $item->user_id, 'status' => 'registered', 'queued_at' => now()]);
    $this->actingAs(meteorBoardMember());

    Livewire::test(EditAgendaItem::class, ['record' => $item->slug])
        ->callAction('duplicate', ['start' => '2026-12-04 21:00:00']);

    $copy = AgendaItem::whereKeyNot($item->id)->where('title', $item->title)->sole();
    expect($copy->start_date)->toBe('2026-12-04 21:00:00')
        ->and($copy->end_date)->toBe('2026-12-05 00:00:00')
        ->and($copy->capacity)->toBe(30)
        ->and($copy->series_id)->toBeNull()
        ->and($copy->registrations()->count())->toBe(0);
});

it('lays the month out in whole weeks', function () {
    $item = plannedActivity($this->meteor, '2026-11-30 20:00');
    $this->actingAs(meteorBoardMember());

    $weeks = Livewire::test(ActivityCalendar::class)
        ->set('mode', 'month')
        ->assertSee('November 2026')
        ->instance()->getMonth();

    $days = collect($weeks)->flatten(1);
    expect($weeks)->each->toHaveCount(7)
        ->and($days->first()['key'])->toBe('2026-10-26')
        ->and($days->last()['key'])->toBe('2026-12-06')
        ->and(collect($days->firstWhere('key', '2026-11-30')['items'])->pluck('item.id')->all())->toBe([$item->id]);
});

it('gives roles that could already change activities access to all of them', function () {
    $role = Role::create(['name' => 'board-'.Str::random(4), 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('Update:AgendaItem', 'web'));
    $viewer = Role::create(['name' => 'viewer-'.Str::random(4), 'guard_name' => 'web']);
    $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:AgendaItem', 'web'));
    Permission::where('name', AgendaItem::MANAGE_ALL_PERMISSION)->delete();

    (require database_path('migrations/2026_12_20_110000_grant_manage_all_organisations_agenda_item.php'))->up();

    expect($role->fresh()->hasPermissionTo(AgendaItem::MANAGE_ALL_PERMISSION))->toBeTrue()
        ->and($viewer->fresh()->hasPermissionTo(AgendaItem::MANAGE_ALL_PERMISSION))->toBeFalse();
});

it('keeps an external committee to its own agendas', function () {
    $this->actingAs(meteorBoardMember());

    Livewire::withQueryParams(['agenda' => $this->activities->id])
        ->test(CreateAgendaItem::class)
        ->set('data.title', 'Elsewhere')
        ->set('data.start_date', '2026-11-06 20:00:00')
        ->set('data.end_date', '2026-11-06 22:00:00')
        ->set('data.agenda_id', $this->activities->id)
        ->call('create')
        ->assertHasFormErrors(['agenda_id']);

    expect(AgendaItem::where('title', 'Elsewhere')->exists())->toBeFalse()
        ->and(Agenda::usableBy(auth()->user())->pluck('id')->all())->toBe([$this->cafe->id]);
});

it('lets an external committee keep an older activity in another agenda', function () {
    $item = plannedActivity($this->meteor, '2026-11-06 20:00');
    $this->actingAs(meteorBoardMember());

    Livewire::test(EditAgendaItem::class, ['record' => $item->getRouteKey()])
        ->set('data.title', 'Renamed')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($item->fresh()->title)->toBe('Renamed');
});

it('lets a full planner use every agenda', function () {
    $this->actingAs(planner(['ViewAny:AgendaItem', 'Create:AgendaItem'], all: true));

    expect(Agenda::usableBy(auth()->user())->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->cafe->id, $this->activities->id])->sort()->values()->all());
});
