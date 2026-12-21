<?php

use App\Filament\Resources\AgendaExports\Pages\EditAgendaExport;
use App\Filament\Resources\AgendaExports\RelationManagers\RunsRelationManager;
use App\Mail\AgendaExportMail;
use App\Models\Agenda;
use App\Models\AgendaExport;
use App\Models\AgendaExportRun;
use App\Models\AgendaItem;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AgendaExport\AgendaExportService;
use App\Services\AgendaExport\PosterLayout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    // Wednesday 6 January 2027.
    Carbon::setTestNow(Carbon::parse('2027-01-06 10:00'));
    Storage::fake('local');

    $this->public = Agenda::create(['name' => 'Events', 'description' => 'Events', 'public' => true]);
    $this->private = Agenda::create(['name' => 'Maintenance', 'description' => 'Maintenance', 'public' => false]);
    $this->meteor = Organisation::create(['name' => 'Meteor', 'is_commission' => false]);
    $this->crew = Organisation::create(['name' => 'Crew', 'is_commission' => true]);
    $this->organiser = User::factory()->create(['email' => Str::random(8).'@example.com', 'keycloak_id' => 'kc-'.Str::random(8)]);
});

afterEach(fn () => Carbon::setTestNow());

function exportItem(string $title, string $start, Agenda $agenda, Organisation $organisation): AgendaItem
{
    return AgendaItem::create([
        'title' => $title,
        'description' => '<p>x</p>',
        'start_date' => $start,
        'end_date' => Carbon::parse($start)->addHours(2)->format('Y-m-d H:i:s'),
        'agenda_id' => $agenda->id,
        'organisation_id' => $organisation->id,
        'user_id' => test()->organiser->id,
    ]);
}

it('picks the next week or month', function () {
    $week = new AgendaExport(['period' => AgendaExport::WEEK]);
    $month = new AgendaExport(['period' => AgendaExport::MONTH]);

    expect(array_map(fn ($date) => $date->format('Y-m-d H:i'), $week->nextPeriod()))->toBe(['2027-01-11 00:00', '2027-01-17 23:59'])
        ->and(array_map(fn ($date) => $date->format('Y-m-d H:i'), $month->nextPeriod()))->toBe(['2027-02-01 00:00', '2027-02-28 23:59']);
});

it('makes the poster, the image and the WhatsApp text with only the chosen activities', function () {
    exportItem('Quiz night 🧠', '2027-01-12 20:00', $this->public, $this->meteor);
    exportItem('Board games', '2027-01-14 19:00', $this->public, $this->crew);
    exportItem('Boiler check', '2027-01-13 09:00', $this->private, $this->crew);
    exportItem('Last week', '2027-01-05 20:00', $this->public, $this->meteor);
    $export = AgendaExport::create(['name' => 'Haven week', 'period' => AgendaExport::WEEK, 'locale' => 'nl']);

    $run = app(AgendaExportService::class)->generate($export, Carbon::parse('2027-01-11'));

    expect($run->item_count)->toBe(2)
        ->and($run->text)->toContain('*Haven agenda · Week 2 · 11 januari – 17 januari*')
        ->and($run->text)->toContain("*Dinsdag*\n• 20:00–22:00 Quiz night 🧠 (Meteor)")
        ->and($run->text)->toContain('Board games (Crew)')
        ->and($run->text)->not->toContain('Boiler check')
        ->and($run->text)->not->toContain('Last week');

    Storage::disk('local')->assertExists([$run->pdf_path, $run->image_path]);
    expect(Storage::disk('local')->get($run->pdf_path))->toStartWith('%PDF')
        ->and(array_slice(getimagesizefromstring(Storage::disk('local')->get($run->image_path)), 0, 2))->toBe([1080, 1350]);
});

it('can be limited to agendas and organisations', function () {
    exportItem('Quiz night', '2027-01-12 20:00', $this->public, $this->meteor);
    exportItem('Board games', '2027-01-14 19:00', $this->public, $this->crew);
    exportItem('Boiler check', '2027-01-13 09:00', $this->private, $this->meteor);
    $export = AgendaExport::create([
        'name' => 'Meteor', 'period' => AgendaExport::WEEK, 'locale' => 'en',
        'agenda_ids' => [$this->public->id, $this->private->id], 'organisation_ids' => [$this->meteor->id],
    ]);

    $run = app(AgendaExportService::class)->generate($export, Carbon::parse('2027-01-11'));

    expect($run->item_count)->toBe(2)
        ->and($run->text)->toContain('*Tuesday*')
        ->and($run->text)->toContain('Boiler check')
        ->and($run->text)->not->toContain('Board games');
});

it('dates the days in a month, where the weekday alone is not enough', function () {
    exportItem('Quiz night', '2027-02-09 20:00', $this->public, $this->meteor);
    $export = AgendaExport::create(['name' => 'Haven month', 'period' => AgendaExport::MONTH, 'locale' => 'nl']);

    $run = app(AgendaExportService::class)->generate($export, Carbon::parse('2027-02-01'));

    expect($run->text)->toContain('*Haven agenda · februari 2027*')
        ->and($run->text)->toContain('*Dinsdag 9 februari*');
});

it('replaces the files when made again', function () {
    $export = AgendaExport::create(['name' => 'Haven week', 'period' => AgendaExport::WEEK]);
    $service = app(AgendaExportService::class);

    $first = $service->generate($export, Carbon::parse('2027-01-11'));
    exportItem('Added later', '2027-01-12 20:00', $this->public, $this->meteor);
    $again = $service->generate($export, Carbon::parse('2027-01-13'));

    expect($again->id)->toBe($first->id)
        ->and($again->item_count)->toBe(1)
        ->and(AgendaExportRun::count())->toBe(1);

    $export->delete();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('makes and mails the next period once, also on a rerun', function () {
    Mail::fake();
    exportItem('Quiz night', '2027-01-12 20:00', $this->public, $this->meteor);
    AgendaExport::create(['name' => 'Haven week', 'period' => AgendaExport::WEEK, 'recipients' => ['crew@example.com', 'meteor@example.com']]);
    AgendaExport::create(['name' => 'Paused', 'period' => AgendaExport::WEEK, 'recipients' => ['paused@example.com'], 'is_active' => false]);
    AgendaExport::create(['name' => 'Haven month', 'period' => AgendaExport::MONTH, 'recipients' => ['month@example.com']]);

    $this->artisan('app:generate-agenda-exports week')->assertSuccessful();
    $this->artisan('app:generate-agenda-exports week')->assertSuccessful();

    Mail::assertSent(AgendaExportMail::class, 2);
    Mail::assertSent(AgendaExportMail::class, fn (AgendaExportMail $mail) => $mail->hasTo('crew@example.com')
        && count($mail->attachments()) === 2
        && $mail->run->period_start->toDateString() === '2027-01-11');
    Mail::assertNotSent(AgendaExportMail::class, fn (AgendaExportMail $mail) => $mail->hasTo('paused@example.com') || $mail->hasTo('month@example.com'));
    expect(AgendaExportRun::whereNotNull('mailed_at')->count())->toBe(1);
});

it('fits a week on one poster page and runs a very busy month on', function () {
    $day = fn (int $items) => ['label' => 'Monday', 'items' => array_fill(0, $items, ['time' => '13:00–15:00', 'title' => 'Board games', 'where' => 'Crew'])];

    $week = PosterLayout::for(array_fill(0, 7, $day(2)));
    $busy = PosterLayout::for(array_fill(0, 31, $day(3)));

    expect($week['compact'])->toBeFalse()
        ->and(count($week['columns']))->toBe(2)
        ->and($busy['compact'])->toBeTrue()
        ->and(count($busy['columns']))->toBe(1)
        ->and(count($busy['columns'][0]))->toBe(31);
});

it('lets the board download, copy and mail an export in admin', function () {
    Mail::fake();
    $admin = User::factory()->create(['email' => Str::random(8).'@example.com', 'keycloak_id' => 'kc-'.Str::random(8)]);
    foreach (['ViewAny:AgendaExport', 'View:AgendaExport', 'Update:AgendaExport'] as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->actingAs($admin);
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $export = AgendaExport::create(['name' => 'Haven week', 'period' => AgendaExport::WEEK, 'recipients' => ['crew@example.com']]);
    $run = app(AgendaExportService::class)->generate($export, Carbon::parse('2027-01-11'));

    Livewire::test(RunsRelationManager::class, ['ownerRecord' => $export, 'pageClass' => EditAgendaExport::class])
        ->assertCanSeeTableRecords([$run])
        ->callTableAction('pdf', $run)
        ->assertFileDownloaded('agenda-week-2027-01-11.pdf')
        ->callTableAction('image', $run)
        ->assertFileDownloaded('agenda-week-2027-01-11.png')
        ->callTableAction('mail', $run);

    Mail::assertSent(AgendaExportMail::class, 1);
});

it('keeps exports from whoever lacks the permission', function () {
    $this->actingAs(User::factory()->create(['email' => Str::random(8).'@example.com', 'keycloak_id' => 'kc-'.Str::random(8)]));

    $this->get('http://'.config('services.admin_domain').'/agenda-exports')->assertForbidden();
});
