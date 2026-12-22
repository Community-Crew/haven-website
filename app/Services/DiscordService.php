<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Access to Haven's Discord server for residents and members only.
 *
 * Someone links their Discord account in the app (OAuth, scopes `identify`
 * and `guilds.join`); the callback stores their Discord id and the Haven
 * bot adds them to the server with the role(s) they qualify for - Bewoner
 * while they live here, Lid while their membership is active. Everything
 * in the server except a welcome channel is limited to those roles, so
 * Discord itself does the gatekeeping. app:sync-discord-roles runs hourly
 * and takes a role away once they no longer qualify (or gives it back);
 * nobody is kicked.
 *
 * Only the two roles configured here are ever touched - roles handed out
 * by hand in Discord stay as they are.
 */
class DiscordService
{
    public const API = 'https://discord.com/api/v10';

    public const AUTHORIZE_URL = 'https://discord.com/oauth2/authorize';

    public const STATE_TTL_MINUTES = 15;

    public const LINKED = 'linked';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    public const TAKEN = 'taken';

    public const NOT_ELIGIBLE = 'not_eligible';

    public const FAILED = 'failed';

    /**
     * Where the native app picks the outcome up: its in-app browser closes
     * on this scheme (see the frontend's keycloak.ts deep-link listener).
     */
    public const APP_RETURN_URL = 'havenportal://discord';

    public function __construct(protected MemberCardService $memberCards) {}

    public function enabled(): bool
    {
        return filled(config('services.discord.client_id'))
            && filled(config('services.discord.client_secret'))
            && filled(config('services.discord.bot_token'))
            && filled(config('services.discord.guild_id'));
    }

    /**
     * The managed role ids this user should have right now.
     *
     * @return list<string>
     */
    public function desiredRoles(User $user): array
    {
        $roles = [];

        if ($user->isCurrentResident() && filled($id = config('services.discord.resident_role_id'))) {
            $roles[] = (string) $id;
        }

        if ($this->memberCards->activeMembership($user) && filled($id = config('services.discord.member_role_id'))) {
            $roles[] = (string) $id;
        }

        return $roles;
    }

    public function eligible(User $user): bool
    {
        return $this->desiredRoles($user) !== [];
    }

    /**
     * Where to send the user to authorize. The state ties Discord's
     * callback back to them, since it arrives without a Haven token.
     * $fromApp: started in the native app, so send them back into it.
     */
    public function authorizeUrl(User $user, bool $fromApp = false): string
    {
        $state = Str::random(40);
        Cache::put($this->stateKey($state), ['user_id' => $user->id, 'app' => $fromApp], now()->addMinutes(self::STATE_TTL_MINUTES));

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => config('services.discord.client_id'),
            'scope' => 'identify guilds.join',
            'state' => $state,
            'redirect_uri' => $this->redirectUri(),
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function redirectUri(): string
    {
        return route('api.discord.callback');
    }

    /**
     * Where to send the browser after the callback: into the native app if
     * the link was started there, else the profile page on the web.
     */
    public function returnUrl(string $outcome, bool $fromApp): string
    {
        $base = $fromApp
            ? self::APP_RETURN_URL
            : rtrim((string) config('services.frontend_url'), '/').'/dashboard/profile';

        return $base.'?discord='.$outcome;
    }

    /**
     * Finishes the OAuth flow and returns the URL to send the browser to,
     * carrying the outcome (one of the constants) for the app to show.
     */
    public function finishLink(?string $state, ?string $code, ?string $error): string
    {
        $pending = $state ? Cache::pull($this->stateKey($state)) : null;

        return $this->returnUrl($this->handleCallback($pending, $code, $error), (bool) ($pending['app'] ?? false));
    }

    /**
     * Stores the Discord account and lets it into the server.
     *
     * @param  array{user_id: int, app: bool}|null  $pending
     */
    protected function handleCallback(?array $pending, ?string $code, ?string $error): string
    {
        $user = $pending ? User::find($pending['user_id']) : null;

        if (! $user) {
            return self::EXPIRED;
        }

        if ($error || ! $code) {
            return self::DENIED;
        }

        if (! $this->eligible($user)) {
            return self::NOT_ELIGIBLE;
        }

        try {
            $accessToken = Http::asForm()
                ->post(self::API.'/oauth2/token', [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $this->redirectUri(),
                    'client_id' => config('services.discord.client_id'),
                    'client_secret' => config('services.discord.client_secret'),
                ])
                ->throw()
                ->json('access_token');

            $account = Http::withToken($accessToken)->get(self::API.'/users/@me')->throw()->json();
        } catch (Throwable $e) {
            Log::warning('Discord OAuth exchange failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return self::FAILED;
        }

        $discordId = (string) $account['id'];

        if (User::where('discord_id', $discordId)->whereKeyNot($user->id)->exists()) {
            $this->revoke($accessToken);

            return self::TAKEN;
        }

        // Switching to another Discord account: the old one loses access.
        if ($user->discord_id && $user->discord_id !== $discordId) {
            $this->removeRoles($user->discord_id);
        }

        $user->forceFill([
            'discord_id' => $discordId,
            'discord_username' => $account['username'] ?? null,
            'discord_linked_at' => now(),
        ])->save();

        try {
            $roles = $this->desiredRoles($user);
            $response = $this->bot()->put($this->memberUrl($discordId), [
                'access_token' => $accessToken,
                'roles' => $roles,
            ])->throw();

            // 204: already in the server, where Discord ignores `roles`.
            if ($response->status() === 204) {
                $this->syncRoles($user);
            }
        } catch (Throwable $e) {
            Log::warning('Discord: adding member to the server failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return self::FAILED;
        } finally {
            $this->revoke($accessToken);
        }

        return self::LINKED;
    }

    /**
     * Gives and takes the managed roles so they match desiredRoles().
     * Does nothing for someone who isn't (or is no longer) in the server.
     *
     * @return array{added: list<string>, removed: list<string>}
     */
    public function syncRoles(User $user): array
    {
        $changes = ['added' => [], 'removed' => []];

        if (! $user->discord_id || ! $this->enabled()) {
            return $changes;
        }

        $response = $this->bot()->get($this->memberUrl($user->discord_id));

        if ($response->status() === 404) {
            return $changes;
        }

        $current = array_map('strval', $response->throw()->json('roles') ?? []);
        $desired = $this->desiredRoles($user);

        foreach (array_diff($desired, $current) as $role) {
            $this->bot()->put($this->memberUrl($user->discord_id)."/roles/{$role}")->throw();
            $changes['added'][] = $role;
        }

        foreach (array_diff(array_intersect($this->managedRoles(), $current), $desired) as $role) {
            $this->bot()->delete($this->memberUrl($user->discord_id)."/roles/{$role}")->throw();
            $changes['removed'][] = $role;
        }

        return $changes;
    }

    /**
     * Best-effort: takes the managed roles off a Discord account, e.g. when
     * it's unlinked or its Haven account is anonymized.
     */
    public function removeRoles(?string $discordId): void
    {
        if (! $discordId || ! $this->enabled()) {
            return;
        }

        foreach ($this->managedRoles() as $role) {
            try {
                $response = $this->bot()->delete($this->memberUrl($discordId)."/roles/{$role}");

                if ($response->status() !== 404) {
                    $response->throw();
                }
            } catch (Throwable $e) {
                Log::warning('Discord: removing a role failed', ['discord_id' => $discordId, 'role' => $role, 'error' => $e->getMessage()]);
            }
        }
    }

    public function unlink(User $user): void
    {
        $this->removeRoles($user->discord_id);

        $user->forceFill([
            'discord_id' => null,
            'discord_username' => null,
            'discord_linked_at' => null,
        ])->save();
    }

    /**
     * @return list<string>
     */
    protected function managedRoles(): array
    {
        return array_values(array_map('strval', array_filter([
            config('services.discord.resident_role_id'),
            config('services.discord.member_role_id'),
        ], 'filled')));
    }

    /**
     * Bot-authenticated client. On a rate limit, waits as long as Discord
     * asks (capped) and tries again.
     */
    protected function bot(): PendingRequest
    {
        return Http::withToken((string) config('services.discord.bot_token'), 'Bot')
            ->acceptJson()
            ->retry(
                3,
                fn (int $attempt, Throwable $e) => $e instanceof RequestException
                    ? (int) min(10_000, 1000 * (float) ($e->response->json('retry_after') ?? 1))
                    : 0,
                fn (Throwable $e) => $e instanceof RequestException && $e->response->status() === 429,
                throw: false,
            );
    }

    protected function memberUrl(string $discordId): string
    {
        return self::API.'/guilds/'.config('services.discord.guild_id').'/members/'.$discordId;
    }

    /**
     * Their token is only needed once, to join the server - revoking it
     * means it can't be misused if it ever leaked.
     */
    protected function revoke(string $accessToken): void
    {
        try {
            Http::asForm()->post(self::API.'/oauth2/token/revoke', [
                'token' => $accessToken,
                'token_type_hint' => 'access_token',
                'client_id' => config('services.discord.client_id'),
                'client_secret' => config('services.discord.client_secret'),
            ]);
        } catch (Throwable) {
            // Expires on its own within a week.
        }
    }

    protected function stateKey(string $state): string
    {
        return 'discord-oauth-state:'.$state;
    }
}
