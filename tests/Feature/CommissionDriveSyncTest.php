<?php

use App\Enums\DriveRole;
use App\Filament\Resources\Commissions\Pages\ViewCommission;
use App\Jobs\SyncCommissionDriveAccess;
use App\Jobs\SyncGoogleAccount;
use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\BoardPositionSignature;
use App\Models\Organisation;
use App\Models\User;
use App\Services\CommissionDriveSync;
use App\Services\GoogleAccountSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * A small stand-in for Google: groups with members, one shared drive with
 * permissions. Every request is recorded so tests can check what was (not)
 * changed.
 */
function fakeGoogleWorkspace(array $existingGroups = []): ArrayObject
{
    $state = new ArrayObject([
        'groups' => $existingGroups, // email => list of member emails
        'permissions' => [],         // id => [group, role]
        'drives' => [],
        'users' => [],               // email => [suspended, orgUnitPath, name]
        'keycloak' => [],            // keycloak id => attributes
    ]);

    Http::fake(function (Request $request) use ($state) {
        $url = $request->url();
        $method = $request->method();
        $path = parse_url($url, PHP_URL_PATH);

        if (str_contains($url, 'oauth2.googleapis.com/token') || str_contains($url, '/protocol/openid-connect/token')) {
            return Http::response(['access_token' => 'fake-token']);
        }

        if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/drives')) {
            if ($method === 'POST') {
                $id = 'drive-'.count($state['drives']);
                $state['drives'][] = $id;

                return Http::response(['id' => $id]);
            }

            return Http::response([]);
        }

        if (preg_match('#/drive/v3/files/[^/]+/permissions(?:/([^/?]+))?#', $path, $m)) {
            $id = $m[1] ?? null;

            if ($method === 'POST') {
                $id = 'perm-'.count($state['permissions']);
                $state['permissions'][$id] = [$request['emailAddress'], $request['role']];

                return Http::response(['id' => $id]);
            }

            if (! isset($state['permissions'][$id])) {
                return Http::response([], 404);
            }

            if ($method === 'PATCH') {
                $state['permissions'][$id] = [$state['permissions'][$id][0], $request['role']];
            } else {
                unset($state['permissions'][$id]);
            }

            return Http::response([]);
        }

        if (preg_match('#/admin/directory/v1/users(?:/([^/]+))?$#', $path, $m)) {
            $email = isset($m[1]) ? rawurldecode($m[1]) : null;

            if ($email === null && $method === 'POST') {
                $state['users'][$request['primaryEmail']] = ['suspended' => false, 'orgUnitPath' => $request['orgUnitPath'], 'name' => $request['name']];

                return Http::response(['primaryEmail' => $request['primaryEmail']]);
            }

            if (! isset($state['users'][$email])) {
                return Http::response([], 404);
            }

            if ($method === 'PUT') {
                $state['users'][$email] = [...$state['users'][$email], ...$request->data()];
            }

            return Http::response(['primaryEmail' => $email, ...$state['users'][$email]]);
        }

        if (preg_match('#/admin/realms/[^/]+/users/([^/]+)$#', $path, $m)) {
            if ($method === 'PUT') {
                $state['keycloak'][$m[1]] = (array) $request['attributes'];
            }

            return Http::response(['id' => $m[1], 'attributes' => ['locale' => ['nl']]]);
        }

        if (str_starts_with($url, 'https://www.googleapis.com/groups/v1/')) {
            return Http::response([]);
        }

        if (preg_match('#/admin/directory/v1/groups(?:/([^/]+))?(?:/members(?:/([^/]+))?)?$#', $path, $m)) {
            $group = isset($m[1]) ? rawurldecode($m[1]) : null;
            $member = isset($m[2]) ? rawurldecode($m[2]) : null;
            $isMembers = str_contains($path, '/members');

            if ($group === null && $method === 'POST') {
                $state['groups'][$request['email']] = [];

                return Http::response(['email' => $request['email']]);
            }

            if (! array_key_exists($group, $state['groups'])) {
                return Http::response([], 404);
            }

            if (! $isMembers) {
                return Http::response(['name' => $group]);
            }

            if ($method === 'GET') {
                return Http::response(['members' => array_map(fn ($email) => ['email' => $email, 'role' => 'MEMBER', 'type' => 'USER'], $state['groups'][$group])]);
            }

            if ($method === 'POST') {
                $state['groups'][$group] = [...$state['groups'][$group], strtolower($request['email'])];

                return Http::response([]);
            }

            if ($method === 'DELETE') {
                $state['groups'][$group] = array_values(array_diff($state['groups'][$group], [$member]));

                return Http::response([]);
            }
        }

        // Keycloak etc.: not what these tests are about.
        return Http::response(['unexpected' => $url], str_contains($url, 'googleapis.com') ? 500 : 404);
    });

    return $state;
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    $path = storage_path('framework/testing/google-workspace-'.uniqid().'.json');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, json_encode(['client_email' => 'haven@example.iam.gserviceaccount.com', 'private_key' => $pem]));

    config([
        'google_workspace.service_account' => $path,
        'google_workspace.admin' => 'admin@havencommunity.nl',
        'google_workspace.group_domain' => 'havencommunity.nl',
        'google_workspace.group_prefix' => 'drive-',
    ]);
    Cache::forget('google-workspace-token-groups');
    Cache::forget('google-workspace-token-users');
    Cache::forget('keycloak_admin_token');

    $this->google = fakeGoogleWorkspace();

    // Seeds Voorzitter (content manager) and Lid (contributor).
    $this->commission = Organisation::create(['name' => 'Tuincommissie', 'is_commission' => true]);
    $this->commission->forceFill(['google_drive_id' => 'drive-garden'])->saveQuietly();
    $this->chair = $this->commission->boardPositions()->where('name', 'Voorzitter')->sole();
    $this->member = $this->commission->boardPositions()->where('name', 'Lid')->sole();

    $this->person = User::factory()->create(['email' => 'Sam.Tuin@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
});

afterEach(function () {
    @unlink(config('google_workspace.service_account'));
});

function syncDrive(BoardPosition $position, bool $dryRun = false): array
{
    return app(CommissionDriveSync::class)->syncPosition($position->fresh('organisation'), $dryRun);
}

it('gives new commissions drive roles for their default positions', function () {
    expect($this->chair->drive_role)->toBe(DriveRole::ContentManager)
        ->and($this->member->drive_role)->toBe(DriveRole::Contributor);
});

it('queues a sync when someone gets or loses a position', function () {
    Queue::fake();

    $assignment = BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);
    Queue::assertPushed(SyncCommissionDriveAccess::class, fn ($job) => $job->positionId === $this->chair->id);

    Queue::fake();
    $assignment->update(['ended_at' => now()]);
    Queue::assertPushed(SyncCommissionDriveAccess::class);
});

it('queues nothing for a commission without a drive, or when Google is not set up', function () {
    Queue::fake();
    $this->commission->forceFill(['google_drive_id' => null])->saveQuietly();
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);

    $this->commission->forceFill(['google_drive_id' => 'drive-garden'])->saveQuietly();
    config(['google_workspace.admin' => null]);
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->member->id]);

    Queue::assertNotPushed(SyncCommissionDriveAccess::class);
});

it('makes a group per position, gives it its role on the drive and puts the holders in it', function () {
    Queue::fake();
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);

    syncDrive($this->chair);

    $group = 'drive-tuincommissie-voorzitter@havencommunity.nl';
    expect($this->google['groups'][$group])->toBe(['sam.tuin@example.com'])
        ->and(array_values($this->google['permissions']))->toBe([[$group, 'fileOrganizer']])
        ->and($this->chair->fresh()->google_group_email)->toBe($group);

    // Running it again changes nothing.
    expect(syncDrive($this->chair))->toBe([]);
});

it('takes people out when their position ends or their NDA is unsigned', function () {
    Queue::fake();
    $this->chair->update(['requires_nda' => true]);
    $signature = BoardPositionSignature::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id, 'signed_at' => now()]);
    $assignment = BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);
    syncDrive($this->chair);
    $group = $this->chair->fresh()->google_group_email;
    expect($this->google['groups'][$group])->toBe(['sam.tuin@example.com']);

    $signature->update(['signed_at' => null]);
    syncDrive($this->chair);
    expect($this->google['groups'][$group])->toBe([]);

    $signature->update(['signed_at' => now()]);
    syncDrive($this->chair);
    $assignment->update(['ended_at' => now()]);
    syncDrive($this->chair);
    expect($this->google['groups'][$group])->toBe([]);
});

it('follows a changed email address', function () {
    Queue::fake();
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);
    syncDrive($this->chair);

    $this->person->update(['email' => 'sam@example.org']);
    Queue::assertPushed(SyncCommissionDriveAccess::class, fn ($job) => $job->positionId === $this->chair->id);

    syncDrive($this->chair);
    expect($this->google['groups'][$this->chair->fresh()->google_group_email])->toBe(['sam@example.org']);
});

it('changes or removes the group\'s access when the drive role changes', function () {
    Queue::fake();
    syncDrive($this->chair);
    $permission = $this->chair->fresh()->google_drive_permission_id;

    $this->chair->update(['drive_role' => DriveRole::Viewer]);
    syncDrive($this->chair);
    expect($this->google['permissions'][$permission][1])->toBe('reader');

    $this->chair->update(['drive_role' => null]);
    syncDrive($this->chair);
    expect($this->google['permissions'])->not->toHaveKey($permission)
        ->and($this->chair->fresh()->google_drive_permission_id)->toBeNull();
});

it('never takes over a group that Haven did not make', function () {
    $this->google['groups']['drive-tuincommissie-voorzitter@havencommunity.nl'] = ['someone@example.com'];

    expect(fn () => syncDrive($this->chair))->toThrow(RuntimeException::class, 'already exists');
    expect($this->google['groups']['drive-tuincommissie-voorzitter@havencommunity.nl'])->toBe(['someone@example.com']);
});

it('leaves members added in Google alone only if they hold the position', function () {
    Queue::fake();
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);
    syncDrive($this->chair);
    $group = $this->chair->fresh()->google_group_email;
    $this->google['groups'][$group] = [...$this->google['groups'][$group], 'stranger@example.com'];

    expect(syncDrive($this->chair))->toContain('Tuincommissie / Voorzitter: removed stranger@example.com');
    expect($this->google['groups'][$group])->toBe(['sam.tuin@example.com']);
});

it('only reports changes on a dry run', function () {
    Queue::fake();
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);

    Artisan::call('app:sync-commission-drives', ['--dry-run' => true]);

    expect(Artisan::output())->toContain('[dry run] Tuincommissie / Voorzitter: added sam.tuin@example.com')
        ->and($this->google['groups'])->toBe([])
        ->and($this->google['permissions'])->toBe([]);
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET' && str_contains($request->url(), 'googleapis.com') && ! str_contains($request->url(), 'oauth2'));
});

it('creates a shared drive from the commission page and gives access straight away', function () {
    Queue::fake();
    $admin = User::factory()->create(['email' => 'drive-admin-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
    foreach (['ViewAny:Organisation', 'View:Organisation', 'Update:Organisation'] as $permission) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $this->actingAs($admin);

    $this->commission->forceFill(['google_drive_id' => null])->saveQuietly();
    BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->member->id]);

    Livewire::test(ViewCommission::class, ['record' => $this->commission->getRouteKey()])
        ->callAction('createDrive')
        ->assertNotified('Shared drive created');

    expect($this->commission->fresh()->google_drive_id)->toBe('drive-0')
        ->and($this->google['groups']['drive-tuincommissie-lid@havencommunity.nl'])->toBe(['sam.tuin@example.com']);
});

describe('Workspace accounts', function () {
    beforeEach(function () {
        Queue::fake();
        config([
            'google_workspace.accounts.enabled' => true,
            'google_workspace.accounts.domain' => 'bewoner.havencommunity.nl',
            'google_workspace.accounts.org_unit' => '/Commissies',
            'google_workspace.accounts.suspended_org_unit' => '/Commissies/Gestopt',
            'services.keycloak.base_url' => 'https://auth.example.test',
            'services.keycloak.realms' => 'haven',
        ]);
        $this->person->update(['name' => 'Sam de Tuin']);
    });

    it('makes an account in the commission org unit and puts that in the group, not their own address', function () {
        BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);

        syncDrive($this->chair);

        expect($this->person->fresh()->google_email)->toBe('sam.de.tuin@bewoner.havencommunity.nl')
            ->and($this->person->fresh()->google_account_managed)->toBeTrue()
            ->and($this->google['users']['sam.de.tuin@bewoner.havencommunity.nl']['orgUnitPath'])->toBe('/Commissies')
            ->and($this->google['users']['sam.de.tuin@bewoner.havencommunity.nl']['name'])->toBe(['givenName' => 'Sam', 'familyName' => 'de Tuin'])
            ->and($this->google['groups'][$this->chair->fresh()->google_group_email])->toBe(['sam.de.tuin@bewoner.havencommunity.nl']);
    });

    it('numbers the address when it is taken', function () {
        $this->google['users']['sam.de.tuin@bewoner.havencommunity.nl'] = ['suspended' => false, 'orgUnitPath' => '/', 'name' => []];

        expect(app(GoogleAccountSync::class)->freeAddressFor($this->person))->toBe('sam.de.tuin2@bewoner.havencommunity.nl');
    });

    it('suspends the account when the last commission position ends, and brings it back', function () {
        $assignment = BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);
        $accounts = app(GoogleAccountSync::class);
        $accounts->sync($this->person->fresh());
        $email = $this->person->fresh()->google_email;

        $assignment->update(['ended_at' => now()]);
        expect($accounts->sync($this->person->fresh()))->toBe("{$email}: suspended")
            ->and($this->google['users'][$email]['suspended'])->toBeTrue()
            ->and($this->google['users'][$email]['orgUnitPath'])->toBe('/Commissies/Gestopt');

        BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->member->id]);
        expect($accounts->sync($this->person->fresh()))->toBe("{$email}: reactivated")
            ->and($this->google['users'][$email]['suspended'])->toBeFalse()
            ->and($this->google['users'][$email]['orgUnitPath'])->toBe('/Commissies');
    });

    it('never suspends an account an admin linked by hand', function () {
        $this->google['users']['tim@havencommunity.nl'] = ['suspended' => false, 'orgUnitPath' => '/Bestuur', 'name' => []];
        $this->person->update(['google_email' => 'tim@havencommunity.nl']);

        expect(app(GoogleAccountSync::class)->sync($this->person->fresh()))->toBeNull()
            ->and($this->google['users']['tim@havencommunity.nl']['suspended'])->toBeFalse();
    });

    it('makes no account while a needed NDA is unsigned', function () {
        $this->chair->update(['requires_nda' => true]);
        BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);

        expect(app(GoogleAccountSync::class)->sync($this->person->fresh()))->toBeNull()
            ->and($this->google['users'])->toBe([]);
    });

    it('tells Keycloak which Google account they sign in to', function () {
        BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);
        app(GoogleAccountSync::class)->sync($this->person->fresh());

        expect($this->google['keycloak'][$this->person->keycloak_id])->toBe([
            'locale' => ['nl'],
            'google_email' => ['sam.de.tuin@bewoner.havencommunity.nl'],
        ]);
    });

    it('queues an account sync when someone gets a position', function () {
        BoardPositionAssignment::create(['user_id' => $this->person->id, 'board_position_id' => $this->chair->id]);

        Queue::assertPushed(SyncGoogleAccount::class, fn ($job) => $job->userId === $this->person->id);
    });
});
