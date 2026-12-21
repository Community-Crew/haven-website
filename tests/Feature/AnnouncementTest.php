<?php

use App\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\Agenda;
use App\Models\AgendaExport;
use App\Models\Announcement;
use App\Models\User;
use App\Services\AgendaExport\AgendaExportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    // Wednesday 6 January 2027.
    Carbon::setTestNow(Carbon::parse('2027-01-06 10:00'));
    Storage::fake('local');
    $this->withoutMiddleware([ValidateKeycloakToken::class]);
    $this->user = User::factory()->create(['email' => Str::random(8).'@example.com', 'keycloak_id' => 'kc-'.Str::random(8), 'locale' => 'en', 'privacy_policy_accepted_at' => now()]);
});

afterEach(fn () => Carbon::setTestNow());

it('shows the announcements running today in the app, in the user\'s language', function () {
    Announcement::create(['title' => 'Lift Pollux buiten gebruik', 'title_en' => 'Pollux lift out of order', 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-06']);
    Announcement::create(['title' => 'Nieuwjaarsborrel', 'body' => 'Vrijdag in de Hangout', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-08']);
    Announcement::create(['title' => 'Alleen in de export', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-08', 'in_app' => false]);
    Announcement::create(['title' => 'Voorbij', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-05']);
    Announcement::create(['title' => 'Straks', 'starts_on' => '2027-01-07', 'ends_on' => '2027-01-08']);

    $data = $this->actingAs($this->user)->getJson('/api/v1/announcements')->assertOk()->json('data');

    expect(array_column($data, 'title'))->toBe(['Nieuwjaarsborrel', 'Pollux lift out of order'])
        ->and($data[0]['body'])->toBe('Vrijdag in de Hangout')
        ->and($data[0])->toHaveKeys(['id', 'version', 'starts_on', 'ends_on']);
});

it('puts the announcements of the period at the top of an export', function () {
    $agenda = Agenda::create(['name' => 'Events', 'description' => 'x', 'public' => true]);
    Announcement::create(['title' => 'Nieuwjaarsborrel', 'body' => 'Vrijdag in de Hangout', 'title_en' => 'New Year drinks', 'starts_on' => '2027-01-08', 'ends_on' => '2027-01-08']);
    Announcement::create(['title' => 'Alleen in de app', 'starts_on' => '2027-01-04', 'ends_on' => '2027-01-10', 'in_exports' => false]);
    Announcement::create(['title' => 'Vorige week', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-03']);
    $service = app(AgendaExportService::class);

    $dutch = AgendaExport::create(['name' => 'Haven week', 'period' => AgendaExport::WEEK, 'locale' => 'nl', 'agenda_ids' => [$agenda->id]]);
    $english = AgendaExport::create(['name' => 'Haven week en', 'period' => AgendaExport::WEEK, 'locale' => 'en', 'agenda_ids' => [$agenda->id]]);
    $without = AgendaExport::create(['name' => 'Meteor', 'period' => AgendaExport::WEEK, 'locale' => 'nl', 'agenda_ids' => [$agenda->id], 'include_announcements' => false]);

    $run = $service->generate($dutch, Carbon::parse('2027-01-04'));

    expect($run->text)->toContain("📣 *Nieuwjaarsborrel*\nVrijdag in de Hangout")
        ->and($run->text)->not->toContain('Alleen in de app')
        ->and($run->text)->not->toContain('Vorige week')
        ->and(Storage::disk('local')->exists($run->pdf_path))->toBeTrue()
        ->and(Storage::disk('local')->exists($run->image_path))->toBeTrue()
        // The English title, the Dutch text where there's no English one.
        ->and($service->generate($english, Carbon::parse('2027-01-04'))->text)->toContain("📣 *New Year drinks*\nVrijdag in de Hangout")
        ->and($service->generate($without, Carbon::parse('2027-01-04'))->text)->not->toContain('📣');
});

it('is made in the admin by whoever may', function () {
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $this->user->givePermissionTo(Permission::findOrCreate('Create:Announcement', 'web'), Permission::findOrCreate('ViewAny:Announcement', 'web'));
    $this->actingAs($this->user);

    Livewire::test(CreateAnnouncement::class)
        ->fillForm(['title' => 'Kerstborrel', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-09'])
        ->call('create')
        ->assertHasFormErrors(['ends_on'])
        ->fillForm(['ends_on' => '2027-01-12'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Announcement::sole()->only(['title', 'in_app', 'in_exports']))->toBe(['title' => 'Kerstborrel', 'in_app' => true, 'in_exports' => true]);
});

it('keeps the admin closed to whoever may not', function () {
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $this->actingAs($this->user);

    Livewire::test(CreateAnnouncement::class)->assertForbidden();
});
