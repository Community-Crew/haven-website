<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The few Google Workspace calls commission drives need: groups and their
 * members (Admin SDK Directory + Groups Settings) and shared drives and
 * their permissions (Drive API). Plain REST with a service account acting
 * as a Workspace admin (domain-wide delegation), like GoogleWalletService.
 */
class GoogleWorkspaceService
{
    private const DIRECTORY = 'https://admin.googleapis.com/admin/directory/v1';

    private const GROUP_SETTINGS = 'https://www.googleapis.com/groups/v1/groups';

    private const DRIVE = 'https://www.googleapis.com/drive/v3';

    private const SCOPES = [
        'https://www.googleapis.com/auth/admin.directory.group',
        'https://www.googleapis.com/auth/apps.groups.settings',
        'https://www.googleapis.com/auth/drive',
    ];

    // Only asked for when accounts are on: a token request for a scope the
    // delegation doesn't allow fails as a whole.
    private const USER_SCOPE = 'https://www.googleapis.com/auth/admin.directory.user';

    public function isConfigured(): bool
    {
        return filled(config('google_workspace.admin'))
            && is_readable((string) config('google_workspace.service_account'));
    }

    public function createSharedDrive(string $name): string
    {
        $id = $this->client()
            ->post(self::DRIVE.'/drives?requestId='.Str::uuid(), ['name' => $name])
            ->throw()
            ->json('id');

        // Members usually use their own (non-Workspace) address. Whether
        // that's allowed at all is the Workspace's sharing setting; this
        // only lifts the drive's own restriction where the admin may.
        $this->client()->patch(self::DRIVE."/drives/{$id}", [
            'restrictions' => ['domainUsersOnly' => false],
        ]);

        return $id;
    }

    /**
     * @return array{name: string}|null
     */
    public function findGroup(string $email): ?array
    {
        $response = $this->client()->get(self::DIRECTORY.'/groups/'.rawurlencode($email));

        if ($response->status() === 404) {
            return null;
        }

        return $response->throw()->json();
    }

    /**
     * A group for drive access: people outside the domain may be members,
     * only Haven adds them, and only managers see who's in it.
     */
    public function createGroup(string $email, string $name, string $description): void
    {
        $this->client()->post(self::DIRECTORY.'/groups', [
            'email' => $email,
            'name' => $name,
            'description' => $description,
        ])->throw();

        $this->client()->patch(self::GROUP_SETTINGS.'/'.rawurlencode($email).'?alt=json', [
            'allowExternalMembers' => 'true',
            'whoCanJoin' => 'INVITED_CAN_JOIN',
            'whoCanViewMembership' => 'ALL_MANAGERS_CAN_VIEW',
            'whoCanViewGroup' => 'ALL_MEMBERS_CAN_VIEW',
            'whoCanPostMessage' => 'ALL_MEMBERS_CAN_POST',
        ])->throw();
    }

    /**
     * Plain members only (lowercased emails) - owners and managers someone
     * added by hand in Google are left alone.
     *
     * @return list<string>
     */
    public function groupMembers(string $email): array
    {
        $members = [];
        $pageToken = null;

        do {
            $page = $this->client()
                ->get(self::DIRECTORY.'/groups/'.rawurlencode($email).'/members', array_filter([
                    'roles' => 'MEMBER',
                    'maxResults' => 200,
                    'pageToken' => $pageToken,
                ]))
                ->throw();

            foreach ($page->json('members', []) as $member) {
                if (($member['type'] ?? 'USER') === 'USER' && isset($member['email'])) {
                    $members[] = Str::lower($member['email']);
                }
            }

            $pageToken = $page->json('nextPageToken');
        } while ($pageToken);

        return $members;
    }

    public function addGroupMember(string $group, string $email): void
    {
        $response = $this->client()->post(self::DIRECTORY.'/groups/'.rawurlencode($group).'/members', [
            'email' => $email,
            'role' => 'MEMBER',
        ]);

        // Already a member.
        if ($response->status() !== 409) {
            $response->throw();
        }
    }

    public function removeGroupMember(string $group, string $email): void
    {
        $this->ignoreMissing(
            $this->client()->delete(self::DIRECTORY.'/groups/'.rawurlencode($group).'/members/'.rawurlencode($email))
        );
    }

    /**
     * Gives the group $role on the shared drive; returns the permission id.
     */
    public function grantDriveAccess(string $driveId, string $group, string $role): string
    {
        return $this->client()
            ->post(self::DRIVE."/files/{$driveId}/permissions?supportsAllDrives=true&sendNotificationEmail=false", [
                'type' => 'group',
                'emailAddress' => $group,
                'role' => $role,
            ])
            ->throw()
            ->json('id');
    }

    /**
     * False if the permission is gone (removed by hand in Google).
     */
    public function updateDriveAccess(string $driveId, string $permissionId, string $role): bool
    {
        $response = $this->client()->patch(self::DRIVE."/files/{$driveId}/permissions/{$permissionId}?supportsAllDrives=true", [
            'role' => $role,
        ]);

        if ($response->status() === 404) {
            return false;
        }

        $response->throw();

        return true;
    }

    public function removeDriveAccess(string $driveId, string $permissionId): void
    {
        $this->ignoreMissing(
            $this->client()->delete(self::DRIVE."/files/{$driveId}/permissions/{$permissionId}?supportsAllDrives=true")
        );
    }

    /**
     * @return array{primaryEmail: string, suspended: bool, orgUnitPath: string}|null
     */
    public function findUser(string $email): ?array
    {
        $response = $this->client()->get(self::DIRECTORY.'/users/'.rawurlencode($email));

        if ($response->status() === 404) {
            return null;
        }

        return $response->throw()->json();
    }

    /**
     * A new account with a random password nobody learns: they sign in
     * through Haven (SSO), never with it.
     */
    public function createUser(string $email, string $givenName, string $familyName, string $orgUnit): void
    {
        $this->client()->post(self::DIRECTORY.'/users', [
            'primaryEmail' => $email,
            'name' => ['givenName' => $givenName, 'familyName' => $familyName],
            'password' => Str::password(40),
            'changePasswordAtNextLogin' => false,
            'orgUnitPath' => $orgUnit,
        ])->throw();
    }

    /**
     * @param  array<string, mixed>  $changes  e.g. suspended, orgUnitPath, name
     */
    public function updateUser(string $email, array $changes): void
    {
        $this->client()->put(self::DIRECTORY.'/users/'.rawurlencode($email), $changes)->throw();
    }

    private function ignoreMissing(Response $response): void
    {
        if ($response->status() !== 404) {
            $response->throw();
        }
    }

    private function client(): PendingRequest
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(15);
    }

    /**
     * OAuth token for the service account acting as the admin (JWT bearer
     * grant with `sub`), cached a bit short of its hour.
     */
    private function accessToken(): string
    {
        return Cache::remember('google-workspace-token-'.(config('google_workspace.accounts.enabled') ? 'users' : 'groups'), now()->addMinutes(50), function () {
            $credentials = $this->credentials();

            return Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->signJwt([
                    'iss' => $credentials['client_email'],
                    'sub' => config('google_workspace.admin'),
                    'scope' => implode(' ', [...self::SCOPES, ...(config('google_workspace.accounts.enabled') ? [self::USER_SCOPE] : [])]),
                    'aud' => 'https://oauth2.googleapis.com/token',
                    'iat' => time(),
                    'exp' => time() + 3600,
                ]),
            ])->throw()->json('access_token');
        });
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signJwt(array $claims): string
    {
        $encode = fn (string $data) => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $input = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode(json_encode($claims, JSON_UNESCAPED_SLASHES));

        if (! openssl_sign($input, $signature, $this->credentials()['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the Google Workspace JWT.');
        }

        return $input.'.'.$encode($signature);
    }

    /**
     * @return array{client_email: string, private_key: string}
     */
    private function credentials(): array
    {
        $credentials = json_decode((string) file_get_contents((string) config('google_workspace.service_account')), true);

        if (! isset($credentials['client_email'], $credentials['private_key'])) {
            throw new RuntimeException('The Google Workspace service account key is missing or invalid.');
        }

        return $credentials;
    }
}
