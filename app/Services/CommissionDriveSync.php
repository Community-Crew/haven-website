<?php

namespace App\Services;

use App\Jobs\SyncCommissionDriveAccess;
use App\Models\BoardPosition;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Keeps a commission's shared drive in step with who holds its positions.
 * Each position with a drive role has its own Google group, and that group
 * has the role on the drive - so the groups are what change day to day,
 * and every sync is a full comparison (idempotent: running it twice, or
 * after a change made by hand in Google, ends in the same place).
 *
 * In the group: everyone actively holding the position whose NDA (if the
 * position needs one) is signed - the same people who get its role.
 */
class CommissionDriveSync
{
    public function __construct(private GoogleWorkspaceService $google) {}

    public static function enabled(): bool
    {
        return app(GoogleWorkspaceService::class)->isConfigured();
    }

    /**
     * Queues a sync of $position if its commission has a drive. Called on
     * every change that can affect who's in its group.
     */
    public static function queue(BoardPosition $position): void
    {
        if (self::enabled() && filled($position->organisation?->google_drive_id)) {
            SyncCommissionDriveAccess::dispatch($position->id)->afterCommit();
        }
    }

    public static function queueForUser(User $user): void
    {
        BoardPosition::query()
            ->whereHas('assignments', fn ($query) => $query->where('user_id', $user->id))
            ->with('organisation')
            ->get()
            ->each(fn (BoardPosition $position) => self::queue($position));
    }

    public static function queueForCommission(Organisation $commission): void
    {
        $commission->boardPositions()->with('organisation')->get()->each(fn (BoardPosition $position) => self::queue($position));
    }

    /**
     * @return list<string> what changed (or would, with $dryRun)
     */
    public function syncCommission(Organisation $commission, bool $dryRun = false): array
    {
        return $commission->boardPositions()
            ->with('organisation')
            ->orderBy('sort_order')
            ->get()
            ->flatMap(fn (BoardPosition $position): array => $this->syncPosition($position, $dryRun))
            ->values()
            ->all();
    }

    /**
     * @return list<string> what changed (or would, with $dryRun)
     */
    public function syncPosition(BoardPosition $position, bool $dryRun = false): array
    {
        $driveId = $position->organisation?->google_drive_id;

        if (blank($driveId)) {
            return [];
        }

        $label = $position->organisation->name.' / '.$position->name;
        $changes = [];

        // No drive role (any more): the group no longer gets anything.
        if ($position->drive_role === null) {
            if ($position->google_drive_permission_id) {
                $changes[] = "{$label}: removed from the drive";

                if (! $dryRun) {
                    $this->google->removeDriveAccess($driveId, $position->google_drive_permission_id);
                    $position->forceFill(['google_drive_permission_id' => null])->saveQuietly();
                }
            }

            return $changes;
        }

        $group = $position->google_group_email;
        $groupIsNew = $group === null;

        if ($groupIsNew) {
            $group = $this->groupEmailFor($position);

            // Never take over a group Haven didn't make: syncing removes
            // everyone who doesn't hold the position.
            if ($this->google->findGroup($group) !== null) {
                throw new RuntimeException("The Google group {$group} already exists and wasn't made by Haven. Remove or rename it in Google first.");
            }

            $changes[] = "{$label}: created group {$group}";

            if (! $dryRun) {
                $this->google->createGroup($group, $label, "Access to the {$position->organisation->name} shared drive for its {$position->name}. Managed by Haven - changes made here are undone.");
                $position->forceFill(['google_group_email' => $group])->saveQuietly();
            }
        }

        $role = $position->drive_role->value;

        if (! $position->google_drive_permission_id || ($dryRun ? false : ! $this->google->updateDriveAccess($driveId, $position->google_drive_permission_id, $role))) {
            $changes[] = "{$label}: given {$position->drive_role->name} access to the drive";

            if (! $dryRun) {
                $position->forceFill(['google_drive_permission_id' => $this->google->grantDriveAccess($driveId, $group, $role)])->saveQuietly();
            }
        }

        $changes = [...$changes, ...$this->ensureAccounts($position, $dryRun)];
        $wanted = $this->wantedMembers($position);
        $current = $groupIsNew ? [] : $this->google->groupMembers($group);

        foreach (array_diff($wanted, $current) as $email) {
            $changes[] = "{$label}: added {$email}";

            if (! $dryRun) {
                $this->google->addGroupMember($group, $email);
            }
        }

        foreach (array_diff($current, $wanted) as $email) {
            $changes[] = "{$label}: removed {$email}";

            if (! $dryRun) {
                $this->google->removeGroupMember($group, $email);
            }
        }

        return $changes;
    }

    /**
     * @return list<string>
     */
    public function wantedMembers(BoardPosition $position): array
    {
        return $this->wantedUsers($position)
            ->map(fn (User $user): string => GoogleAccountSync::driveAddress($user))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, User>
     */
    private function wantedUsers(BoardPosition $position): Collection
    {
        return $position->assignments()
            ->whereNull('ended_at')
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter(fn (?User $user): bool => $user !== null
                && $user->anonymized_at === null
                && filled($user->email)
                && $position->ndaSatisfiedFor($user))
            ->values();
    }

    /**
     * Holders still without a Workspace account get one first, so the
     * group holds their account rather than their personal address.
     *
     * @return list<string>
     */
    private function ensureAccounts(BoardPosition $position, bool $dryRun): array
    {
        if (! GoogleAccountSync::enabled()) {
            return [];
        }

        $changes = [];

        foreach ($this->wantedUsers($position)->filter(fn (User $user): bool => blank($user->google_email)) as $user) {
            if ($dryRun) {
                $changes[] = "account for {$user->name} would be created";

                continue;
            }

            if ($change = app(GoogleAccountSync::class)->sync($user)) {
                $changes[] = $change;
            }
        }

        return $changes;
    }

    public function groupEmailFor(BoardPosition $position): string
    {
        $local = config('google_workspace.group_prefix')
            .Str::slug($position->organisation->slug ?? $position->organisation->name)
            .'-'.Str::slug($position->name);

        return Str::limit($local, 64, '').'@'.config('google_workspace.group_domain');
    }
}
