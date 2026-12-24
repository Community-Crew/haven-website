<?php

namespace Database\Seeders;

use App\Enums\AgendaItemType;
use App\Enums\AttendanceCapacity;
use App\Enums\BallotMethod;
use App\Enums\MembershipStatus;
use App\Enums\VoteChoice;
use App\Models\GeneralMeeting;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\GeneralMeetingVotingService;
use App\Services\MemberCardService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * A general meeting to click through locally, with every case at the door:
 *
 *   sail artisan db:seed --class=GeneralMeetingDemoSeeder
 *
 * Re-running replaces the earlier demo. No photos or minutes: the local
 * disk is a real bucket, so upload those by hand if you want to see them.
 * Never runs in production.
 */
class GeneralMeetingDemoSeeder extends Seeder
{
    private const EMAIL_PREFIX = 'alv-demo-';

    private const TITLE_PREFIX = 'Demo ALV';

    public function run(MemberCardService $passes): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The general meeting demo only runs locally.');
        }

        GeneralMeeting::query()->where('title', 'like', self::TITLE_PREFIX.'%')->get()->each->delete();
        $old = User::query()->where('email', 'like', self::EMAIL_PREFIX.'%')->pluck('id');
        Membership::query()->whereIn('user_id', $old)->delete();
        User::query()->whereKey($old)->get()->each->delete();

        $regular = MemberType::firstOrCreate(['name' => 'Gewoon lid'], ['has_voting_rights' => true]);

        $people = [
            'anna' => ['Anna Jansen', MembershipStatus::ACTIVE, true],
            'bram' => ['Bram de Boer', MembershipStatus::ACTIVE, true],
            'chloe' => ['Chloé Visser', MembershipStatus::ACTIVE, true],
            'daan' => ['Daan Mulder', MembershipStatus::ACTIVE, true],
            'eva' => ['Eva Smit', MembershipStatus::ACTIVE, true],
            'femke' => ['Femke Bakker', MembershipStatus::ACTIVE, true],
            'gijs' => ['Gijs Peters', MembershipStatus::ACTIVE, true],
            'hanna' => ['Hanna de Vries', MembershipStatus::ACTIVE, false],
            'ivo' => ['Ivo Meijer', MembershipStatus::SUSPENDED, true],
            'jelle' => ['Jelle Bos', MembershipStatus::SUSPENDED, true],
            'kim' => ['Kim Dekker', null, false],
        ];

        $users = [];

        foreach ($people as $key => [$name, $status, $votes]) {
            $users[$key] = User::create([
                'name' => $name,
                'email' => self::EMAIL_PREFIX."{$key}@example.test",
                'keycloak_id' => "demo-alv-{$key}",
                'activated_at' => now(),
            ]);

            if ($status) {
                // Active first, so they get a member number, then suspended.
                $membership = Membership::create([
                    'user_id' => $users[$key]->id,
                    'member_type_id' => $regular->id,
                    'status' => MembershipStatus::ACTIVE,
                    'has_voting_rights' => $votes,
                    'joined_at' => '2026-09-01',
                ]);

                if ($status !== MembershipStatus::ACTIVE) {
                    $membership->updateQuietly(['status' => $status]);
                }
            }

            $passes->secretFor($users[$key]);
        }

        $meeting = GeneralMeeting::create([
            'title' => self::TITLE_PREFIX.' december',
            'starts_at' => now()->subMinutes(30)->startOfMinute(),
            'location' => 'Gemeenschapsruimte',
            'advance_voting_open' => true,
            'advance_voting_email' => 'alv@example.test',
            // Voting in the app (art. 15.5), with the conditions in the invitation.
            'electronic_voting_open' => true,
            'electronic_voting_conditions' => GeneralMeeting::DEFAULT_ELECTRONIC_CONDITIONS."\n\n".GeneralMeeting::DEFAULT_REMOTE_CONDITIONS,
            'remote_attendance_open' => true,
            'electronic_stream_url' => 'https://meet.example.test/demo-alv',
        ]);

        // Ivo's appeal is on the agenda; Jelle's isn't, so he's turned away.
        $meeting->appeals()->attach($users['ivo']);

        // Bram votes for Eva and Femke: two proxies, the most allowed.
        $meeting->proxies()->create(['grantor_id' => $users['eva']->id, 'proxy_id' => $users['bram']->id]);
        $meeting->proxies()->create(['grantor_id' => $users['femke']->id, 'proxy_id' => $users['bram']->id]);

        // The agenda, published: one of each kind of item.
        $meeting->update(['agenda_published_at' => now()->subDays(8)]);
        $meeting->agendaItems()->create(['position' => 1, 'title' => 'Opening en mededelingen', 'type' => AgendaItemType::INFO]);
        $minutes = $meeting->agendaItems()->create(['position' => 2, 'title' => 'Notulen vorige ALV vaststellen', 'type' => AgendaItemType::PROPOSAL]);
        $budget = $meeting->agendaItems()->create(['position' => 3, 'title' => 'Begroting 2027', 'type' => AgendaItemType::PROPOSAL, 'description' => 'Het bestuur stelt de begroting voor 2027 voor.']);
        $meeting->agendaItems()->create(['position' => 4, 'title' => 'Statutenwijziging: aantal bestuursleden', 'type' => AgendaItemType::STATUTE_AMENDMENT, 'description' => 'Voorbeeld van een statutenwijziging: 2/3 van de stemmen, met 2/3 van de leden aanwezig of vertegenwoordigd.']);
        $election = $meeting->agendaItems()->create(['position' => 5, 'title' => 'Verkiezing penningmeester', 'type' => AgendaItemType::ELECTION]);
        $meeting->agendaItems()->create(['position' => 6, 'title' => 'Rondvraag en sluiting', 'type' => AgendaItemType::INFO]);

        foreach (['daan' => 'Daan Mulder', 'hanna' => 'Hanna de Vries', 'outsider' => 'Kandidaat van buiten'] as $key => $name) {
            $election->candidates()->create(['user_id' => isset($users[$key]) ? $users[$key]->id : null, 'name' => $name, 'position' => $election->candidates()->count()]);
        }

        // Gijs mailed his votes three days ago: on the budget and the election.
        $mailed = $meeting->advanceVotes()->create(['user_id' => $users['gijs']->id, 'received_at' => now()->subDays(3)]);
        $mailed->choices()->create(['agenda_item_id' => $budget->id, 'choice' => VoteChoice::FOR]);
        $mailed->choices()->create(['agenda_item_id' => $election->id, 'candidate_id' => $election->candidates()->where('name', 'Daan Mulder')->value('id')]);

        // The minutes were already adopted, by acclamation.
        app(GeneralMeetingVotingService::class)->record(
            app(GeneralMeetingVotingService::class)->open($minutes, BallotMethod::ACCLAMATION),
            [],
        );

        // Anna is in already; Chloé came and went.
        $meeting->attendances()->create([
            'user_id' => $users['anna']->id,
            'capacity' => AttendanceCapacity::MEMBER,
            'arrived_at' => now()->subMinutes(25),
            'member_number' => $passes->activeMembership($users['anna'])->member_number,
            'has_voting_rights' => true,
        ]);
        $meeting->attendances()->create([
            'user_id' => $users['chloe']->id,
            'capacity' => AttendanceCapacity::MEMBER,
            'arrived_at' => now()->subMinutes(28),
            'left_at' => now()->subMinutes(10),
            'member_number' => $passes->activeMembership($users['chloe'])->member_number,
            'has_voting_rights' => true,
        ]);
        $meeting->attendances()->create([
            'guest_name' => 'Notaris (demo)',
            'capacity' => AttendanceCapacity::GUEST,
            'arrived_at' => now()->subMinutes(20),
        ]);

        // An earlier meeting, all closed, for the list in the app.
        $june = GeneralMeeting::create([
            'title' => self::TITLE_PREFIX.' juni',
            'starts_at' => '2026-06-15 19:30',
            'location' => 'Gemeenschapsruimte',
        ]);

        foreach (['anna', 'bram', 'daan'] as $key) {
            $june->attendances()->create([
                'user_id' => $users[$key]->id,
                'capacity' => AttendanceCapacity::MEMBER,
                'arrived_at' => '2026-06-15 19:25',
                'left_at' => '2026-06-15 21:40',
                'member_number' => $passes->activeMembership($users[$key])->member_number,
                'has_voting_rights' => true,
            ]);
        }

        $this->command?->info("Demo ALV #{$meeting->id} is live. What each pass should do at the door:");
        $this->command?->table(['Who', 'User id', 'Expect'], [
            ['Anna Jansen', $users['anna']->id, 'Already in: a scan checks her out'],
            ['Bram de Boer', $users['bram']->id, 'In, votes for Eva and Femke (3 votes)'],
            ['Chloé Visser', $users['chloe']->id, 'Left earlier: comes back in'],
            ['Daan Mulder', $users['daan']->id, 'In, one vote'],
            ['Eva Smit', $users['eva']->id, 'Gave a proxy: if she comes, Bram\'s proxy for her stops counting'],
            ['Gijs Peters', $users['gijs']->id, 'Voted by mail: warning, his mailed votes stand'],
            ['Hanna de Vries', $users['hanna']->id, 'In, no voting rights'],
            ['Ivo Meijer', $users['ivo']->id, 'Suspended, in for his appeal, no vote'],
            ['Jelle Bos', $users['jelle']->id, 'Suspended: no access'],
            ['Kim Dekker', $users['kim']->id, 'Not a member: not recorded'],
        ]);
        $this->command?->line('Fresh pass codes (valid about 2 minutes), to paste into the scanner:');
        $this->command?->line("  sail artisan tinker --execute 'foreach (App\\Models\\User::where(\"email\", \"like\", \"".self::EMAIL_PREFIX."%\")->orderBy(\"id\")->get() as \$u) echo str_pad(\$u->name, 16).app(App\\Services\\MemberCardService::class)->payload(\$u).PHP_EOL;'");
    }
}
