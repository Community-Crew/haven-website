<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DiscordService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Brings the Bewoner/Lid roles of everyone with a linked Discord account in
 * line with their status: taken away after moving out or a membership
 * ending, given back when they qualify again. Sends no mail and only
 * touches the two managed roles, so a first run on old data is harmless.
 */
class SyncDiscordRoles extends Command
{
    protected $signature = 'app:sync-discord-roles';

    protected $description = 'Give or take Discord roles so they match who is a resident or member';

    public function handle(DiscordService $discord): int
    {
        if (! $discord->enabled()) {
            $this->info('Discord is not configured, nothing to do.');

            return self::SUCCESS;
        }

        $added = $removed = $failed = 0;

        User::query()->whereNotNull('discord_id')->lazyById()->each(function (User $user) use ($discord, &$added, &$removed, &$failed) {
            try {
                $changes = $discord->syncRoles($user);
                $added += count($changes['added']);
                $removed += count($changes['removed']);
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Could not sync Discord roles of user #{$user->id}: {$e->getMessage()}");
            }
        });

        $this->info("Gave {$added} and took {$removed} Discord role(s).");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
