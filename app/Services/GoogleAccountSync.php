<?php

namespace App\Services;

use App\Jobs\SyncGoogleAccount;
use App\Models\BoardPositionAssignment;
use App\Models\User;
use App\Services\Keycloak\KeycloakAdminService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A Workspace account for everyone actively holding a commission position
 * (NDA signed where the position needs one) - the same people who get the
 * position's role. Haven only makes the identity; the org unit decides the
 * licence. Losing the last position suspends the account (never deletes:
 * whatever they did in the shared drives stays with the drive either way).
 *
 * Accounts an admin linked by hand (google_account_managed false) are only
 * used, never created, suspended or moved.
 */
class GoogleAccountSync
{
    public function __construct(
        private GoogleWorkspaceService $google,
        private KeycloakAdminService $keycloak,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('google_workspace.accounts.enabled') && CommissionDriveSync::enabled();
    }

    public static function queue(User $user): void
    {
        if (self::enabled()) {
            SyncGoogleAccount::dispatch($user->id)->afterCommit();
        }
    }

    /**
     * The address that goes into the drive groups.
     */
    public static function driveAddress(User $user): string
    {
        return Str::lower(self::enabled() && filled($user->google_email) ? $user->google_email : $user->email);
    }

    public function needsAccount(User $user): bool
    {
        if ($user->anonymized_at !== null) {
            return false;
        }

        return BoardPositionAssignment::query()
            ->where('user_id', $user->id)
            ->whereNull('ended_at')
            ->whereHas('boardPosition.organisation', fn ($query) => $query->where('is_commission', true))
            ->with('boardPosition')
            ->get()
            ->contains(fn (BoardPositionAssignment $assignment): bool => $assignment->boardPosition->ndaSatisfiedFor($user));
    }

    /**
     * @return string|null what changed, if anything
     */
    public function sync(User $user): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $needed = $this->needsAccount($user);

        if (blank($user->google_email)) {
            return $needed ? $this->create($user) : null;
        }

        if (! $user->google_account_managed) {
            return null;
        }

        $account = $this->google->findUser($user->google_email);

        if ($account === null) {
            // Deleted in Google by hand: start afresh if still needed.
            $user->forceFill(['google_email' => null, 'google_account_managed' => false])->saveQuietly();

            return $needed ? $this->create($user) : null;
        }

        $orgUnit = config('google_workspace.accounts.org_unit');
        $suspendedOrgUnit = config('google_workspace.accounts.suspended_org_unit') ?: null;

        if ($needed && (($account['suspended'] ?? false) || ($account['orgUnitPath'] ?? null) !== $orgUnit)) {
            $this->google->updateUser($user->google_email, ['suspended' => false, 'orgUnitPath' => $orgUnit]);

            return "{$user->google_email}: reactivated";
        }

        if (! $needed && ! ($account['suspended'] ?? false)) {
            $this->google->updateUser($user->google_email, array_filter([
                'suspended' => true,
                'orgUnitPath' => $suspendedOrgUnit,
            ], fn ($value) => $value !== null));

            return "{$user->google_email}: suspended";
        }

        return null;
    }

    private function create(User $user): string
    {
        $email = $this->freeAddressFor($user);
        [$given, $family] = $this->splitName($user->name);

        $this->google->createUser($email, $given, $family, config('google_workspace.accounts.org_unit'));
        $user->forceFill(['google_email' => $email, 'google_account_managed' => true])->saveQuietly();

        $this->pushToKeycloak($user);

        return "{$email}: created for {$user->name}";
    }

    /**
     * Tells Keycloak which Google account this person signs in to - the
     * SAML NameID mapper reads it. Best effort: the account exists either
     * way, and the nightly sync tries again.
     */
    public function pushToKeycloak(User $user): void
    {
        if (blank($user->keycloak_id)) {
            return;
        }

        try {
            $this->keycloak->setUserAttribute($user->keycloak_id, config('google_workspace.accounts.keycloak_attribute'), $user->google_email);
        } catch (Throwable $e) {
            Log::warning('Could not write the Google address to Keycloak', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * voornaam.achternaam@domain, numbered if taken in Google or by
     * another Haven user.
     */
    public function freeAddressFor(User $user): string
    {
        $base = Str::slug(Str::ascii($user->name), '.') ?: 'lid';
        $domain = config('google_workspace.accounts.domain');

        for ($n = 1; $n <= 20; $n++) {
            $email = ($n === 1 ? $base : $base.$n).'@'.$domain;

            $takenInHaven = User::query()->where('google_email', $email)->whereKeyNot($user->id)->exists();

            if (! $takenInHaven && $this->google->findUser($email) === null && $this->google->findGroup($email) === null) {
                return $email;
            }
        }

        throw new RuntimeException("No free Google address for {$user->name}.");
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2);

        // Google wants both; a single name is used for both rather than
        // inventing one.
        return [$parts[0] ?: 'Lid', $parts[1] ?? ($parts[0] ?: 'Haven')];
    }
}
